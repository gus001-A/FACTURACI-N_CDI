<?php

namespace App\Http\Controllers;

use App\Mail\CfdiEmitidoMail;
use App\Models\CfdiEmitido;
use App\Models\Cliente;
use App\Models\Empresa;
use App\Models\MovimientoBancario;
use App\Models\NotaVenta;
use App\Models\SysLog;
use App\Support\CatalogosSat;
use App\Support\LectorCfdi;
use App\Support\Sat;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelFecha;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * Registro de CFDI emitidos (permiso «consultar»): se cargan los XML timbrados que emitió la empresa (sueltos o el ZIP de la descarga del SAT),
 * se consultan y filtran, se descargan en lote (XML, PDF o ambos), se envían por correo al cliente y se registra su cancelación.
 * El cobro de las facturas PPD sale de los complementos de pago emitidos y de los depósitos del banco con la factura anotada.
 */
class CfdiEmitidoController extends Controller
{
    private const MAX_LOTE = 300;

    public function index(Request $request): Response
    {
        $empresa = $this->empresa($request);
        $periodos = CfdiEmitido::where('empresa_id', $empresa->id)->pluck('fecha')->map(fn ($f) => $f->format('Y-m'))->unique()->sortDesc()->values();
        $buscar = trim((string) $request->query('buscar', ''));
        $periodo = $request->query('periodo');
        $periodo = $periodo === 'todos' || preg_match('/^\d{4}-\d{2}$/', (string) $periodo) ? $periodo : ($periodos->first() ?? now()->format('Y-m'));

        $cfdis = $this->consulta($empresa, $buscar !== '' ? 'todos' : $periodo)
            ->when($buscar !== '', fn ($q) => $this->busqueda($q, $buscar))
            ->with('cliente:id,correo,correo_alterno', 'creador:id,name', 'editor:id,name')->orderByDesc('fecha')->orderByDesc('id')->limit(5000)->get();
        $pagos = $this->pagosPorUuid($empresa);
        $banco = $this->cobrosBanco($empresa);

        return Inertia::render('Emitidos/Index', [
            'empresa' => ['id' => $empresa->id, 'nombre_corto' => $empresa->nombre_corto, 'rfc' => $empresa->rfc],
            'periodo' => $periodo,
            'buscar' => $buscar,
            'periodos' => $periodos->push(now()->format('Y-m'))->unique()->sortDesc()->values(),
            'cfdis' => $cfdis->map(fn (CfdiEmitido $c) => $this->fila($c, $pagos, $banco)),
            'motivos' => collect(CfdiEmitido::MOTIVOS)->map(fn ($t, $k) => ['value' => $k, 'label' => "{$k} · {$t}"])->values(),
            'puedeEliminar' => $request->user()->esSuper() || $request->user()->esAdmin(),
        ]);
    }

    // ===== Carga acumulativa de XML =====

    public function previsualizar(Request $request): array
    {
        $empresa = $this->empresa($request);
        $request->validate([
            'archivos' => ['required', 'array', 'min:1', 'max:200'],
            'archivos.*' => ['file', 'max:51200', 'mimes:xml,zip,txt'],
        ], ['archivos.required' => 'Selecciona los XML o el ZIP.', 'archivos.*.mimes' => 'Solo se aceptan archivos .xml o .zip.', 'archivos.*.max' => 'Cada archivo debe pesar máximo 50 MB.']);

        $leidos = LectorCfdi::extraer($request->file('archivos'), 1000);
        if (! $leidos) {
            throw ValidationException::withMessages(['archivos' => 'No se encontraron XML en lo que seleccionaste.']);
        }
        // Un XML emitido por otra de las empresas del usuario se registra en esa
        $mias = $this->mias($request)->keyBy(fn ($e) => mb_strtoupper($e->rfc));
        $token = (string) Str::uuid();
        $this->limpiarTemporales();
        $filas = [];
        $vistos = [];
        foreach ($leidos as $i => $l) {
            $f = ['n' => $i, 'archivo' => $l['nombre'], 'situacion' => 'error', 'mensaje' => $l['error'], 'empresa_id' => null, 'empresa' => null];
            if ($l['xml'] !== null) {
                try {
                    $d = LectorCfdi::leer($l['xml']);
                    $f = [...$f, ...collect($d)->only(['uuid', 'tipo', 'serie', 'folio', 'fecha', 'receptor_rfc', 'receptor_nombre', 'metodo_pago', 'moneda', 'total'])->all()];
                    $destino = $mias[$d['emisor_rfc']] ?? null;
                    if (isset($vistos[$d['uuid']])) {
                        [$f['situacion'], $f['mensaje']] = ['duplicado', "Repetido en la carga ({$vistos[$d['uuid']]})"];
                    } elseif (! $destino && isset($mias[$d['receptor_rfc']])) {
                        [$f['situacion'], $f['mensaje']] = ['omitido', "Lo recibió {$mias[$d['receptor_rfc']]->nombre_corto}: es un CFDI recibido; cárgalo en «CFDI recibidos»"];
                    } elseif (! $destino) {
                        [$f['situacion'], $f['mensaje']] = ['omitido', "El emisor ({$d['emisor_rfc']}) no es ninguna de tus empresas"];
                    } elseif (($previo = CfdiEmitido::withTrashed()->where('empresa_id', $destino->id)->where('uuid', $d['uuid'])->first()) && ! $previo->trashed()) {
                        [$f['situacion'], $f['mensaje'], $f['empresa_id']] = ['duplicado', "Ya está registrado en {$destino->nombre_corto}; se conserva sin cambios", (int) $destino->id];
                    } else {
                        $f['situacion'] = 'nuevo';
                        $f['mensaje'] = collect([$previo ? 'Se había quitado: vuelve con su estado anterior' : null,
                            (int) $destino->id === (int) $empresa->id ? null : "Se registrará en {$destino->nombre_corto} (es su RFC)"])->filter()->implode(' · ') ?: null;
                        $f['empresa_id'] = (int) $destino->id;
                        $f['empresa'] = $destino->nombre_corto;
                        Storage::disk('local')->put("emitidos/tmp/{$token}/{$i}.xml", $l['xml']);
                    }
                    $vistos[$d['uuid']] ??= $l['nombre'];
                } catch (RuntimeException $e) {
                    $f['mensaje'] = $e->getMessage();
                }
            }
            $filas[] = $f;
        }
        $c = collect($filas);
        Cache::put("emitidos:{$request->user()->id}:{$token}", ['filas' => $c->where('situacion', 'nuevo')->values()->all(),
            'duplicados' => $c->where('situacion', 'duplicado')->whereNotNull('empresa_id')->countBy('empresa_id')->all(),
            'archivos' => collect($request->file('archivos'))->map->getClientOriginalName()->implode(', ')], now()->addMinutes(30));

        return [
            'token' => $token,
            'resumen' => ['leidos' => $c->count(), 'nuevos' => $c->where('situacion', 'nuevo')->count(), 'duplicados' => $c->where('situacion', 'duplicado')->count(),
                'omitidos' => $c->where('situacion', 'omitido')->count(), 'errores' => $c->where('situacion', 'error')->count(),
                'total' => round($c->where('situacion', 'nuevo')->where('tipo', 'I')->sum('total') - $c->where('situacion', 'nuevo')->where('tipo', 'E')->sum('total'), 2)],
            'filas' => $filas,
        ];
    }

    public function importar(Request $request): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $token = (string) $request->validate(['token' => ['required', 'string', 'uuid']])['token'];
        $carga = Cache::pull("emitidos:{$request->user()->id}:{$token}");
        if (! $carga) {
            throw ValidationException::withMessages(['token' => 'La vista previa expiró. Vuelve a seleccionar los archivos.']);
        }
        $disco = Storage::disk('local');
        $permitidas = $this->mias($request)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $usuario = $request->user()->id;

        $porEmpresa = [];
        DB::transaction(function () use ($carga, $token, $disco, $permitidas, $usuario, &$porEmpresa) {
            $nuevaCarga = fn (int $id) => ['carga' => DB::table('cargas_emitidos')->insertGetId(['empresa_id' => $id, 'user_id' => $usuario,
                'archivos' => mb_substr($carga['archivos'], 0, 255), 'created_at' => now()]), 'nuevos' => 0, 'restaurados' => 0, 'duplicados' => 0, 'periodos' => []];
            foreach ($carga['duplicados'] ?? [] as $id => $n) {
                if (in_array((int) $id, $permitidas, true)) {
                    $porEmpresa[(int) $id] = [...$nuevaCarga((int) $id), 'duplicados' => $n];
                }
            }
            foreach ($carga['filas'] as $f) {
                $id = (int) $f['empresa_id'];
                $tmp = "emitidos/tmp/{$token}/{$f['n']}.xml";
                if (! in_array($id, $permitidas, true) || ! $disco->exists($tmp)) {
                    continue;
                }
                $xml = $disco->get($tmp);
                $porEmpresa[$id] ??= $nuevaCarga($id);
                $porEmpresa[$id] = $this->registrar($id, $xml, $porEmpresa[$id], $usuario);
            }
            foreach ($porEmpresa as $r) {
                krsort($r['periodos']);
                DB::table('cargas_emitidos')->where('id', $r['carga'])->update(['leidos' => $r['nuevos'] + $r['restaurados'] + $r['duplicados'], 'nuevos' => $r['nuevos'],
                    'restaurados' => $r['restaurados'], 'duplicados' => $r['duplicados'], 'periodos' => implode(',', array_keys($r['periodos'])) ?: null]);
            }
        });
        $disco->deleteDirectory("emitidos/tmp/{$token}");

        $nombres = Empresa::whereIn('id', array_keys($porEmpresa))->pluck('nombre_corto', 'id');
        foreach ($porEmpresa as $id => $r) {
            SysLog::registrar('emitidos', Empresa::find($id), 'Carga de CFDI emitidos',
                "{$nombres[$id]} · {$r['nuevos']} nuevo(s), {$r['restaurados']} restaurado(s), {$r['duplicados']} ya registrado(s) · {$carga['archivos']}");
        }
        $agregados = collect($porEmpresa)->sum(fn ($r) => $r['nuevos'] + $r['restaurados']);
        $texto = collect($porEmpresa)->filter(fn ($r) => $r['nuevos'] + $r['restaurados'])->map(fn ($r, $id) => "{$nombres[$id]}: ".($r['nuevos'] + $r['restaurados']))->implode(' · ');
        $mia = $porEmpresa[(int) $empresa->id] ?? null;
        $periodo = $mia && $mia['periodos'] ? array_key_first($mia['periodos']) : $request->input('periodo');

        return redirect('/emitidos'.($periodo ? "?periodo={$periodo}" : ''))
            ->with('success', $agregados ? "Se agregaron {$agregados} CFDI — {$texto}. Los ya registrados se conservaron sin cambios." : 'No había CFDI nuevos: todos ya estaban registrados.')
            ->with('carga_emitidos', $mia['carga'] ?? null);
    }

    /**
     * Registra un XML emitido en la empresa (o lo restaura si se había quitado). También lo usan los datos de prueba.
     *
     * @param  array{carga: int, nuevos: int, restaurados: int, duplicados: int, periodos: array}  $r
     */
    public function registrar(int $empresaId, string $xml, array $r, ?int $usuario): array
    {
        $d = LectorCfdi::leer($xml);
        $previo = CfdiEmitido::withTrashed()->where('empresa_id', $empresaId)->where('uuid', $d['uuid'])->first();
        if ($previo && ! $previo->trashed()) {
            $r['duplicados']++;

            return $r;
        }
        $ruta = "emitidos/{$empresaId}/".substr($d['fecha'], 0, 4)."/{$d['uuid']}.xml";
        Storage::disk('local')->put($ruta, $xml);
        $cliente = in_array($d['receptor_rfc'], [Sat::RFC_PUBLICO, Sat::RFC_EXTRANJERO], true) ? null : Cliente::where('rfc', $d['receptor_rfc'])->value('id');
        $datos = [...$d, 'cliente_id' => $cliente, 'carga_emitido_id' => $r['carga'], 'archivo' => $ruta, 'updated_by' => $usuario];
        if ($previo) {
            $previo->restore();
            $previo->update($datos);
            SysLog::registrar('emitidos', $previo, 'CFDI emitido restaurado', "{$previo->serieFolio()} · se volvió a cargar su XML", $usuario);
            $r['restaurados']++;
        } else {
            CfdiEmitido::create([...$datos, 'empresa_id' => $empresaId, 'created_by' => $usuario]);
            $r['nuevos']++;
        }
        $r['periodos'][substr($d['fecha'], 0, 7)] = true;

        return $r;
    }

    public function deshacer(Request $request, int $carga): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $this->soloAdmin($request, 'deshacen cargas');
        $registro = DB::table('cargas_emitidos')->where('id', $carga)->where('empresa_id', $empresa->id)->first();
        abort_unless($registro, 404);
        if ($registro->deshecha_at) {
            return back()->with('error', 'Esa carga ya se había deshecho.');
        }
        $cfdis = CfdiEmitido::where('carga_emitido_id', $carga);
        $tocados = (clone $cfdis)->where(fn ($q) => $q->where('estado', '!=', 'vigente')->orWhereNotNull('observaciones')->orWhereNotNull('enviado_at'))->count();
        if ($tocados) {
            return back()->with('error', "No se puede deshacer: {$tocados} CFDI de esta carga ya se enviaron, tienen observaciones o cancelación registrada. Quítalos uno por uno si de verdad sobran.");
        }
        $n = 0;
        DB::transaction(function () use ($cfdis, $request, $carga, &$n) {
            foreach ($cfdis->get() as $c) {
                $c->update(['updated_by' => $request->user()->id]);
                $c->delete();
                $n++;
            }
            DB::table('cargas_emitidos')->where('id', $carga)->update(['deshecha_por' => $request->user()->id, 'deshecha_at' => now()]);
        });
        SysLog::registrar('emitidos', $empresa, 'Carga de CFDI emitidos deshecha', "{$registro->archivos}: se quitaron {$n} CFDI");

        return back()->with('success', "Se deshizo la carga: se quitaron {$n} CFDI. Si vuelves a cargar esos XML se registrarán de nuevo.");
    }

    public function cargas(Request $request): array
    {
        $empresa = $this->empresa($request);
        $vigentes = CfdiEmitido::where('empresa_id', $empresa->id)->whereNotNull('carga_emitido_id')->selectRaw('carga_emitido_id, count(*) as n')
            ->groupBy('carga_emitido_id')->pluck('n', 'carga_emitido_id');

        return ['cargas' => DB::table('cargas_emitidos as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')->leftJoin('users as d', 'd.id', '=', 'c.deshecha_por')
            ->where('c.empresa_id', $empresa->id)->orderByDesc('c.id')->limit(100)
            ->get(['c.id', 'c.archivos', 'c.leidos', 'c.nuevos', 'c.restaurados', 'c.duplicados', 'c.periodos', 'u.name as usuario', 'c.created_at as fecha', 'c.deshecha_at', 'd.name as deshecha_por'])
            ->map(fn ($c) => [...(array) $c, 'vigentes' => (int) ($vigentes[$c->id] ?? 0), 'periodos' => $c->periodos ? explode(',', $c->periodos) : []])];
    }

    // ===== Consulta de un CFDI =====

    public function show(Request $request, CfdiEmitido $emitido): array
    {
        $empresa = $this->acceso($request, $emitido);
        $pagos = $this->pagosPorUuid($empresa);
        $banco = $this->cobrosBanco($empresa);
        $complementos = $this->complementosDe($empresa, $emitido->uuid);
        $uuidsRel = collect($emitido->relacionados ?? [])->pluck('uuid');
        $relacionados = CfdiEmitido::where('empresa_id', $empresa->id)->whereIn('uuid', $uuidsRel)->get()->keyBy('uuid');
        // CFDI que relacionan a este (p. ej. el que lo sustituye o una nota de crédito)
        $loRelacionan = CfdiEmitido::where('empresa_id', $empresa->id)->where('relacionados', 'like', '%'.$emitido->uuid.'%')->get()
            ->map(fn ($c) => ['id' => $c->id, 'folio' => $c->serieFolio(), 'tipo_txt' => LectorCfdi::TIPOS[$c->tipo] ?? $c->tipo,
                'tipo_relacion' => collect($c->relacionados)->firstWhere('uuid', $emitido->uuid)['tipo_relacion'] ?? null, 'estado' => $c->estado]);
        $emitido->loadMissing('cliente', 'cancelador:id,name');

        return [
            ...$this->fila($emitido, $pagos, $banco),
            'version' => $emitido->version, 'fecha_timbrado' => $emitido->fecha_timbrado?->format('Y-m-d H:i:s'),
            'emisor_nombre' => $emitido->emisor_nombre, 'emisor_rfc' => $emitido->emisor_rfc,
            'emisor_regimen' => $emitido->emisor_regimen ? $emitido->emisor_regimen.' · '.(Sat::REGIMENES[$emitido->emisor_regimen][0] ?? '') : null,
            'uso_txt' => $emitido->uso_cfdi ? $emitido->uso_cfdi.' · '.(Sat::USOS_CFDI[$emitido->uso_cfdi][0] ?? '') : null,
            'forma_txt' => $emitido->forma_pago ? $emitido->forma_pago.' · '.(Sat::FORMAS_PAGO[$emitido->forma_pago] ?? '') : null,
            'tipo_cambio' => $emitido->tipo_cambio,
            'subtotal' => $emitido->subtotal, 'descuento' => $emitido->descuento, 'iva_16' => $emitido->iva_16, 'iva_8' => $emitido->iva_8, 'base_iva_0' => $emitido->base_iva_0,
            'base_exenta' => $emitido->base_exenta, 'ieps' => $emitido->ieps, 'ret_isr' => $emitido->ret_isr, 'ret_iva' => $emitido->ret_iva,
            'conceptos' => $emitido->conceptos,
            'relacionados' => collect($emitido->relacionados ?? [])->map(fn ($r) => [...$r, 'id' => $relacionados[$r['uuid']]->id ?? null,
                'folio' => isset($relacionados[$r['uuid']]) ? $relacionados[$r['uuid']]->serieFolio() : null])->values(),
            'lo_relacionan' => $loRelacionan,
            'pagos_complemento' => $emitido->pagos ?? [],
            'complementos' => $complementos,
            'cliente' => $emitido->cliente ? ['id' => $emitido->cliente->id, 'nombre' => $emitido->cliente->razon_social, 'correo' => $emitido->cliente->correo,
                'correo_alterno' => $emitido->cliente->correo_alterno] : null,
            'cancelacion' => $emitido->estado === 'vigente' && ! $emitido->motivo_cancelacion ? null : [
                'motivo' => $emitido->motivo_cancelacion ? $emitido->motivo_cancelacion.' · '.(CfdiEmitido::MOTIVOS[$emitido->motivo_cancelacion] ?? '') : null,
                'sustitucion' => $emitido->folio_sustitucion, 'nota' => $emitido->cancelacion_nota, 'por' => $emitido->cancelador?->name,
                'solicitada' => $emitido->cancelacion_solicitada_at?->format('Y-m-d H:i:s'), 'cancelado' => $emitido->cancelado_at?->format('Y-m-d H:i:s'),
            ],
        ];
    }

    public function update(Request $request, CfdiEmitido $emitido): array
    {
        $this->acceso($request, $emitido);
        $d = $request->validate(['observaciones' => ['nullable', 'string', 'max:2000']]);
        $emitido->observaciones = trim((string) ($d['observaciones'] ?? '')) ?: null;
        if ($emitido->isDirty()) {
            $emitido->updated_by = $request->user()->id;
            $emitido->save();
            SysLog::registrar('emitidos', $emitido, 'Observaciones del CFDI emitido', "{$emitido->serieFolio()} · ".($emitido->observaciones ? mb_strimwidth($emitido->observaciones, 0, 120, '…') : 'se quitaron'));
        }
        $emitido->load('editor:id,name');

        return ['observaciones' => $emitido->observaciones, 'modificado' => $emitido->updated_at->format('Y-m-d H:i:s'), 'modificado_por' => $request->user()->name];
    }

    // ===== Cancelación (se registra la que se hizo en el portal del SAT o con el PAC) =====

    public function cancelar(Request $request, CfdiEmitido $emitido): RedirectResponse
    {
        $empresa = $this->acceso($request, $emitido);
        $this->soloAdmin($request, 'registran cancelaciones');
        $d = $request->validate([
            'motivo' => ['required', Rule::in(array_keys(CfdiEmitido::MOTIVOS))],
            'folio_sustitucion' => ['nullable', 'required_if:motivo,01', 'uuid'],
            'resultado' => ['required', Rule::in(['cancelado', 'en_proceso'])],
            'nota' => ['nullable', 'string', 'max:500'],
        ], ['folio_sustitucion.required_if' => 'Con el motivo 01 indica el UUID del CFDI que sustituye a este.', 'folio_sustitucion.uuid' => 'El folio de sustitución debe ser un UUID válido.',
            'resultado.required' => 'Indica cómo respondió el SAT.']);
        if ($emitido->estado !== 'vigente') {
            return back()->with('error', "El CFDI {$emitido->serieFolio()} ya tiene una cancelación registrada.");
        }
        if (! empty($d['folio_sustitucion']) && mb_strtoupper($d['folio_sustitucion']) === mb_strtoupper($emitido->uuid)) {
            throw ValidationException::withMessages(['folio_sustitucion' => 'El CFDI que sustituye debe ser otro, no el mismo.']);
        }
        // El SAT no deja cancelar una factura con complementos de pago vigentes: primero se cancelan los pagos
        $pagosVigentes = $this->complementosDe($empresa, $emitido->uuid)->where('estado', 'vigente');
        if ($pagosVigentes->isNotEmpty()) {
            throw ValidationException::withMessages(['motivo' => 'Tiene complementos de pago vigentes ('.$pagosVigentes->pluck('folio')->unique()->implode(', ').'): cancélalos primero.']);
        }
        $emitido->update([
            'estado' => $d['resultado'], 'motivo_cancelacion' => $d['motivo'], 'folio_sustitucion' => ! empty($d['folio_sustitucion']) ? mb_strtoupper($d['folio_sustitucion']) : null,
            'cancelacion_nota' => trim((string) ($d['nota'] ?? '')) ?: null, 'cancelacion_por' => $request->user()->id, 'cancelacion_solicitada_at' => now(),
            'cancelado_at' => $d['resultado'] === 'cancelado' ? now() : null, 'updated_by' => $request->user()->id,
        ]);
        if ($d['resultado'] === 'cancelado') {
            $this->liberarNotas($emitido);
        }
        SysLog::registrar('emitidos', $emitido, $d['resultado'] === 'cancelado' ? 'CFDI cancelado' : 'Cancelación solicitada',
            "{$emitido->serieFolio()} · motivo {$d['motivo']}".($emitido->folio_sustitucion ? " · sustituye {$emitido->folio_sustitucion}" : '').($d['resultado'] === 'en_proceso' ? ' · espera aceptación del receptor' : ''));

        return back()->with('success', $d['resultado'] === 'cancelado'
            ? "El CFDI {$emitido->serieFolio()} quedó como cancelado; ya no suma en los totales."
            : "La cancelación del CFDI {$emitido->serieFolio()} quedó en proceso hasta que el receptor la acepte o la rechace.");
    }

    /** Respuesta del receptor a una cancelación en proceso (o plazo vencido: se cancela). */
    public function resolverCancelacion(Request $request, CfdiEmitido $emitido): RedirectResponse
    {
        $this->acceso($request, $emitido);
        $this->soloAdmin($request, 'registran cancelaciones');
        $acepta = $request->validate(['resultado' => ['required', Rule::in(['aceptada', 'rechazada'])]])['resultado'] === 'aceptada';
        abort_unless($emitido->estado === 'en_proceso', 422, 'Este CFDI no tiene una cancelación en proceso.');
        $emitido->update($acepta
            ? ['estado' => 'cancelado', 'cancelado_at' => now(), 'updated_by' => $request->user()->id]
            : ['estado' => 'vigente', 'cancelacion_nota' => trim('Cancelación rechazada por el receptor. '.$emitido->cancelacion_nota), 'updated_by' => $request->user()->id]);
        if ($acepta) {
            $this->liberarNotas($emitido);
        }
        SysLog::registrar('emitidos', $emitido, $acepta ? 'Cancelación aceptada' : 'Cancelación rechazada', "{$emitido->serieFolio()} · ".($acepta ? 'queda cancelado' : 'sigue vigente'));

        return back()->with('success', $acepta ? "El CFDI {$emitido->serieFolio()} quedó cancelado." : "El receptor rechazó la cancelación: {$emitido->serieFolio()} sigue vigente.");
    }

    public function destroy(Request $request, CfdiEmitido $emitido): RedirectResponse
    {
        $this->acceso($request, $emitido);
        $this->soloAdmin($request, 'quitan CFDI del registro');
        $emitido->update(['updated_by' => $request->user()->id]);
        $emitido->delete();
        SysLog::registrar('emitidos', $emitido, 'CFDI emitido quitado del registro', "{$emitido->serieFolio()} · {$emitido->receptor_nombre} · {$emitido->uuid}");

        return back()->with('success', "Se quitó el CFDI {$emitido->serieFolio()} del registro. Si lo vuelves a cargar se registrará de nuevo.");
    }

    // ===== Archivos =====

    public function xml(Request $request, CfdiEmitido $emitido): StreamedResponse
    {
        $this->acceso($request, $emitido);
        abort_unless(Storage::disk('local')->exists($emitido->archivo), 404, 'No se encontró el XML.');

        return Storage::disk('local')->download($emitido->archivo, $this->nombreArchivo($emitido).'.xml', ['Content-Type' => 'application/xml']);
    }

    public function pdf(Request $request, CfdiEmitido $emitido): HttpResponse
    {
        $empresa = $this->acceso($request, $emitido);
        $pdf = $this->documentoPdf($emitido, $empresa);

        return $request->boolean('descargar') ? $pdf->download($this->nombreArchivo($emitido).'.pdf') : $pdf->stream($this->nombreArchivo($emitido).'.pdf');
    }

    /** ZIP con los XML, los PDF o ambos de los CFDI elegidos (o de todo un periodo). */
    public function descargar(Request $request): BinaryFileResponse|RedirectResponse
    {
        $empresa = $this->empresa($request);
        $d = $request->validate([
            'que' => ['required', Rule::in(['xml', 'pdf', 'ambos'])],
            'ids' => ['nullable', 'string', 'regex:/^\d+(,\d+)*$/'],
            'periodo' => ['nullable', 'regex:/^\d{4}-\d{2}$/'],
        ]);
        $q = CfdiEmitido::where('empresa_id', $empresa->id);
        if (! empty($d['ids'])) {
            $q->whereIn('id', explode(',', $d['ids']));
        } elseif (! empty($d['periodo'])) {
            $q = $this->consulta($empresa, $d['periodo']);
        } else {
            return back()->with('error', 'Selecciona los CFDI o un periodo.');
        }
        $cfdis = $q->orderBy('fecha')->get();
        if ($cfdis->isEmpty()) {
            return back()->with('error', 'No hay CFDI para descargar.');
        }
        $limite = $d['que'] === 'xml' ? 2000 : self::MAX_LOTE;
        if ($cfdis->count() > $limite) {
            return back()->with('error', "Son {$cfdis->count()} CFDI: descarga máximo {$limite} a la vez con PDF (o solo los XML).");
        }
        $ruta = storage_path('app/private/emitidos/zip-'.Str::uuid().'.zip');
        @mkdir(dirname($ruta), 0775, true);
        $zip = new ZipArchive;
        $zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $disco = Storage::disk('local');
        foreach ($cfdis as $c) {
            $carpeta = $c->fecha->format('Y-m').'/';
            $nombre = $this->nombreArchivo($c);
            if ($d['que'] !== 'pdf' && $disco->exists($c->archivo)) {
                $zip->addFromString($carpeta.$nombre.'.xml', $disco->get($c->archivo));
            }
            if ($d['que'] !== 'xml') {
                $zip->addFromString($carpeta.$nombre.'.pdf', $this->documentoPdf($c, $empresa)->output());
            }
        }
        $zip->close();
        $etiqueta = ['xml' => 'XML', 'pdf' => 'PDF', 'ambos' => 'XML y PDF'][$d['que']];
        SysLog::registrar('emitidos', $empresa, 'Descarga de CFDI emitidos', "{$cfdis->count()} CFDI · {$etiqueta}".(! empty($d['periodo']) && empty($d['ids']) ? " · periodo {$d['periodo']}" : ''));
        $titulo = ! empty($d['periodo']) && empty($d['ids']) ? $d['periodo'] : now()->format('Y-m-d H.i');

        return response()->download($ruta, "CFDI emitidos {$empresa->nombre_corto} {$titulo} ({$etiqueta}).zip")->deleteFileAfterSend();
    }

    /** Envía por correo el XML y el PDF de cada CFDI a su cliente (o a los correos que se indiquen si es uno solo). */
    public function enviar(Request $request): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $d = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
            'correos' => ['nullable', 'array', 'max:5'],
            'correos.*' => ['email:rfc', 'max:150'],
            'mensaje' => ['nullable', 'string', 'max:1000'],
        ], ['correos.*.email' => 'El correo :input no es válido.', 'ids.max' => 'Envía máximo 100 CFDI a la vez.']);
        $cfdis = CfdiEmitido::where('empresa_id', $empresa->id)->whereIn('id', $d['ids'])->with('cliente')->get();
        $enviados = 0;
        $sinCorreo = [];
        foreach ($cfdis as $c) {
            $para = count($cfdis) === 1 && ! empty($d['correos']) ? $d['correos'] : array_values(array_filter([$c->cliente?->correo, $c->cliente?->correo_alterno]));
            if (! $para) {
                $sinCorreo[] = $c->serieFolio();

                continue;
            }
            $xml = Storage::disk('local')->exists($c->archivo) ? Storage::disk('local')->get($c->archivo) : null;
            Mail::to($para)->send(new CfdiEmitidoMail($c, $empresa, $xml, $this->documentoPdf($c, $empresa)->output(), $this->nombreArchivo($c), $d['mensaje'] ?? null));
            $c->update(['enviado_at' => now(), 'enviado_a' => mb_substr(implode(', ', $para), 0, 255)]);
            SysLog::registrar('emitidos', $c, 'CFDI enviado por correo', "{$c->serieFolio()} · a ".implode(', ', $para));
            $enviados++;
        }
        $msg = $enviados ? "Se enviaron {$enviados} CFDI por correo." : 'No se envió ningún CFDI.';
        if ($sinCorreo) {
            $msg .= ' Sin correo del cliente: '.implode(', ', array_slice($sinCorreo, 0, 10)).(count($sinCorreo) > 10 ? '…' : '').'. Agrégalo en Clientes.';
        }

        return back()->with($enviados ? 'success' : 'error', $msg);
    }

    public function historial(Request $request, CfdiEmitido $emitido): array
    {
        $this->acceso($request, $emitido);

        return ['historial' => SysLog::with('usuario:id,name')->where('tabla', 'cfdi_emitidos')->where('registro_id', $emitido->id)->latest('id')->limit(80)->get()
            ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip])];
    }

    public function exportar(Request $request): StreamedResponse
    {
        $empresa = $this->empresa($request);
        $periodo = (string) $request->query('periodo', 'todos');
        $buscar = trim((string) $request->query('buscar', ''));
        $cfdis = $this->consulta($empresa, $buscar !== '' ? 'todos' : $periodo)->when($buscar !== '', fn ($q) => $this->busqueda($q, $buscar))->orderBy('fecha')->get();
        $pagos = $this->pagosPorUuid($empresa);
        $banco = $this->cobrosBanco($empresa);

        $libro = new Spreadsheet;
        $h = $libro->getActiveSheet()->setTitle('CFDI emitidos');
        $h->setCellValue('A1', "CFDI emitidos · {$empresa->razon_social} ({$empresa->rfc})");
        $h->setCellValue('A2', ($buscar !== '' ? "Búsqueda: {$buscar}" : 'Periodo: '.$periodo).' · generado el '.now()->format('d/m/Y H:i'));
        $h->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $enc = ['Fecha', 'Tipo', 'Serie-folio', 'UUID', 'RFC receptor', 'Cliente', 'Uso CFDI', 'Método', 'Forma', 'Moneda', 'Subtotal', 'Descuento', 'IVA 16 %', 'IVA 8 %', 'IEPS', 'Ret. ISR', 'Ret. IVA', 'Total', 'Estado', 'Cobro', 'Enviado', 'Observaciones'];
        $h->fromArray($enc, null, 'A4');
        $h->getStyle('A4:V4')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $h->getStyle('A4:V4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('6D5DFC');
        $r = 5;
        foreach ($cfdis as $c) {
            $s = $c->signo();
            $fila = $this->fila($c, $pagos, $banco);
            $h->fromArray([ExcelFecha::PHPToExcel($c->fecha), LectorCfdi::TIPOS[$c->tipo] ?? $c->tipo, $c->serieFolio(), $c->uuid, $c->receptor_rfc, $c->receptor_nombre, $c->uso_cfdi,
                $c->metodo_pago, $c->forma_pago, $c->moneda, $s * $c->subtotal, $s * $c->descuento, $s * $c->iva_16, $s * $c->iva_8, $s * $c->ieps, $s * $c->ret_isr, $s * $c->ret_iva,
                $s * $c->total, CfdiEmitido::ESTADOS[$c->estado] ?? $c->estado, $fila['cobro_estado'], $c->enviado_at?->format('d/m/Y H:i'), $c->observaciones], null, "A{$r}");
            $r++;
        }
        $h->getStyle("A5:A{$r}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $h->getStyle("K5:R{$r}")->getNumberFormat()->setFormatCode('#,##0.00');
        if ($r > 5) {
            $h->setCellValue("J{$r}", 'Totales');
            foreach (range('K', 'R') as $col) {
                $h->setCellValue("{$col}{$r}", "=SUM({$col}5:{$col}".($r - 1).')');
            }
            $h->getStyle("J{$r}:R{$r}")->getFont()->setBold(true);
            $h->setAutoFilter('A4:V'.($r - 1));
        }
        foreach (range('A', 'V') as $col) {
            $h->getColumnDimension($col)->setAutoSize(! in_array($col, ['D', 'F', 'V'], true));
        }
        $h->getColumnDimension('D')->setWidth(38);
        $h->getColumnDimension('F')->setWidth(40);
        $h->getColumnDimension('V')->setWidth(40);
        $h->freezePane('A5');
        $h->getCell('A3')->setValue('Los cancelados aparecen con importes en cero (no suman).');

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'), "CFDI emitidos {$empresa->nombre_corto} ".($buscar !== '' ? 'busqueda' : $periodo).'.xlsx',
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    // ===== Apoyo =====

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()->empresaDeTrabajo();
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'consultar'), 403, 'No tienes permiso para consultar CFDI en la empresa seleccionada.');

        return $empresa;
    }

    private function acceso(Request $request, CfdiEmitido $c): Empresa
    {
        $empresa = $c->empresa;
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'consultar'), 403, 'No tienes permiso para consultar CFDI de esa empresa.');

        return $empresa;
    }

    /** Al cancelarse, sus notas de venta vuelven a estar disponibles para facturarse. */
    private function liberarNotas(CfdiEmitido $c): void
    {
        $n = NotaVenta::where('cfdi_emitido_id', $c->id)->update(['cfdi_emitido_id' => null]);
        if ($n) {
            SysLog::registrar('emitidos', $c, 'Notas de venta liberadas', "{$c->serieFolio()} · {$n} nota(s) se pueden volver a facturar");
        }
    }

    private function soloAdmin(Request $request, string $que): void
    {
        abort_unless($request->user()->esSuper() || $request->user()->esAdmin(), 403, "Solo el administrador o el súper usuario {$que}.");
    }

    private function mias(Request $request): Collection
    {
        return $request->user()->empresasDisponibles()->filter(fn (Empresa $e) => $request->user()->puedeEn($e, 'consultar'));
    }

    private function consulta(Empresa $empresa, ?string $periodo): Builder
    {
        return CfdiEmitido::where('empresa_id', $empresa->id)->when($periodo && $periodo !== 'todos', function ($q) use ($periodo) {
            $inicio = Carbon::createFromFormat('Y-m-d', "{$periodo}-01")->startOfDay();
            $q->where('fecha', '>=', $inicio)->where('fecha', '<', $inicio->copy()->addMonth());
        });
    }

    /** Búsqueda en todos los periodos por UUID, folio (con o sin serie), RFC o nombre del cliente. */
    private function busqueda(Builder $q, string $t): Builder
    {
        $t = mb_strtoupper($t);
        $folio = preg_replace('/^([A-Z]+)-?(\d+)$/', '$1|$2', $t);

        return $q->where(function ($w) use ($t, $folio) {
            $w->where('uuid', 'like', "%{$t}%")->orWhere('folio', $t)->orWhere('receptor_rfc', 'like', "%{$t}%")->orWhere('receptor_nombre', 'like', "%{$t}%");
            if (str_contains($folio, '|')) {
                [$serie, $num] = explode('|', $folio);
                $w->orWhere(fn ($x) => $x->where('serie', $serie)->where('folio', $num));
            }
        });
    }

    /** Complementos de pago emitidos que abonan a un UUID. */
    private function complementosDe(Empresa $empresa, string $uuid): Collection
    {
        return CfdiEmitido::where('empresa_id', $empresa->id)->where('tipo', 'P')->where('pagos', 'like', '%'.$uuid.'%')->get()
            ->flatMap(fn ($p) => collect($p->pagos ?? [])->flatMap(fn ($pg) => collect($pg['documentos'])->filter(fn ($doc) => strcasecmp($doc['uuid'], $uuid) === 0)
                ->map(fn ($doc) => ['id' => $p->id, 'uuid' => $p->uuid, 'folio' => $p->serieFolio(), 'fecha' => $pg['fecha'], 'parcialidad' => $doc['parcialidad'],
                    'pagado' => $doc['pagado'], 'saldo' => $doc['saldo'], 'estado' => $p->estado])))
            ->values();
    }

    /** Importe cobrado por UUID según los complementos de pago vigentes. */
    private function pagosPorUuid(Empresa $empresa): array
    {
        $r = [];
        foreach (CfdiEmitido::where('empresa_id', $empresa->id)->where('tipo', 'P')->where('estado', '!=', 'cancelado')->get(['uuid', 'pagos']) as $p) {
            foreach ($p->pagos ?? [] as $pg) {
                foreach ($pg['documentos'] ?? [] as $d) {
                    $k = mb_strtoupper($d['uuid']);
                    $r[$k]['pagado'] = ($r[$k]['pagado'] ?? 0) + $d['pagado'];
                }
            }
        }

        return $r;
    }

    /** Depósitos del banco con la factura anotada en la conciliación (serie-folio o UUID). */
    private function cobrosBanco(Empresa $empresa): Collection
    {
        return MovimientoBancario::where('empresa_id', $empresa->id)->where('deposito', '>', 0)->whereNotNull('factura')->get(['fecha', 'deposito', 'factura'])
            ->groupBy(fn ($m) => self::clave($m->factura));
    }

    private function limpiarTemporales(): void
    {
        $disco = Storage::disk('local');
        foreach ($disco->directories('emitidos/tmp') as $dir) {
            $archivos = $disco->files($dir);
            if (! $archivos || $disco->lastModified($archivos[0]) < now()->subDay()->getTimestamp()) {
                $disco->deleteDirectory($dir);
            }
        }
        foreach ($disco->files('emitidos') as $f) {
            if (str_starts_with(basename($f), 'zip-') && $disco->lastModified($f) < now()->subHour()->getTimestamp()) {
                $disco->delete($f);
            }
        }
    }

    private static function clave(?string $t): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $t));
    }

    private function nombreArchivo(CfdiEmitido $c): string
    {
        return preg_replace('/[^A-Za-z0-9 _.-]/', '', "{$c->receptor_rfc}_{$c->serieFolio()}_{$c->uuid}");
    }

    /** Representación impresa con el logotipo de la empresa y, si aplica, el sello de cancelado. */
    public function documentoPdf(CfdiEmitido $c, Empresa $empresa): \Barryvdh\DomPDF\PDF
    {
        $disco = Storage::disk('public');
        $logo = $empresa->logo && $disco->exists($empresa->logo) ? 'data:'.$disco->mimeType($empresa->logo).';base64,'.base64_encode($disco->get($empresa->logo)) : null;
        $cancelacion = match ($c->estado) {
            'cancelado' => 'CFDI CANCELADO el '.($c->cancelado_at?->format('d/m/Y') ?? '').' · motivo '.$c->motivo_cancelacion.' · '.(CfdiEmitido::MOTIVOS[$c->motivo_cancelacion] ?? '')
                .($c->folio_sustitucion ? " · lo sustituye {$c->folio_sustitucion}" : ''),
            'en_proceso' => 'Cancelación en proceso desde el '.($c->cancelacion_solicitada_at?->format('d/m/Y') ?? '').': espera la aceptación del receptor.',
            default => null,
        };

        return Pdf::loadView('formatos.cfdi_recibido', [
            'c' => $c, 'empresa' => $empresa, 'tipos' => LectorCfdi::TIPOS, 'logo' => $logo,
            'aviso' => "CFDI emitido por {$empresa->razon_social}. El documento con validez fiscal es el XML timbrado.",
            'pie' => 'Representación impresa de un CFDI · Generada por SIFAC a partir del XML timbrado',
            'cancelacion' => $c->estado === 'cancelado' ? $cancelacion : null, 'prueba' => $c->prueba,
            'regimen' => $c->emisor_regimen ? $c->emisor_regimen.' · '.(Sat::REGIMENES[$c->emisor_regimen][0] ?? '') : '—',
            'uso' => $c->uso_cfdi ? $c->uso_cfdi.' · '.(Sat::USOS_CFDI[$c->uso_cfdi][0] ?? '') : '—',
            'forma' => $c->forma_pago ? $c->forma_pago.' · '.(Sat::FORMAS_PAGO[$c->forma_pago] ?? '') : '—',
            'metodo' => $c->metodo_pago ? $c->metodo_pago.' · '.(CatalogosSat::METODOS_PAGO[$c->metodo_pago] ?? '') : '—',
        ])->setPaper('letter');
    }

    private function fila(CfdiEmitido $c, array $pagos, Collection $banco): array
    {
        $pagado = $pagos[mb_strtoupper($c->uuid)]['pagado'] ?? 0;
        $claves = array_filter([$c->folio ? self::clave($c->serie.$c->folio) : null, self::clave(mb_substr($c->uuid, 0, 8)), self::clave($c->uuid)]);
        $movs = collect($claves)->flatMap(fn ($k) => $banco[$k] ?? [])->unique(fn ($m) => $m->fecha->format('Y-m-d').$m->deposito);
        $estado = match (true) {
            $c->estado === 'cancelado' || $c->tipo !== 'I' => 'No aplica',
            $c->metodo_pago !== 'PPD' => 'Pagada (PUE)',
            $pagado >= $c->total - 0.01 => 'Cobrada',
            $pagado > 0 => 'Cobro parcial',
            default => 'Por cobrar',
        };

        return [
            'id' => $c->id, 'uuid' => $c->uuid, 'tipo' => $c->tipo, 'tipo_txt' => LectorCfdi::TIPOS[$c->tipo] ?? $c->tipo, 'folio' => $c->serieFolio(), 'serie' => $c->serie,
            'fecha' => $c->fecha->format('Y-m-d H:i:s'), 'receptor_rfc' => $c->receptor_rfc, 'receptor_nombre' => $c->receptor_nombre ?: $c->receptor_rfc, 'cliente_id' => $c->cliente_id,
            'uso_cfdi' => $c->uso_cfdi, 'metodo_pago' => $c->metodo_pago, 'forma_pago' => $c->forma_pago, 'moneda' => $c->moneda === 'XXX' ? 'MXN' : $c->moneda,
            'tc' => in_array($c->moneda, ['MXN', 'XXX'], true) ? 1 : (float) ($c->tipo_cambio ?: 0),
            'subtotal' => $c->subtotal, 'iva' => round($c->iva_16 + $c->iva_8, 2), 'retenciones' => round($c->ret_isr + $c->ret_iva, 2), 'total' => $c->total, 'signo' => $c->signo(),
            'n_conceptos' => count($c->conceptos ?? []), 'concepto' => $c->conceptos[0]['descripcion'] ?? null,
            'estado' => $c->estado, 'estado_txt' => CfdiEmitido::ESTADOS[$c->estado] ?? $c->estado, 'prueba' => $c->prueba,
            'origen' => $c->origen ? (CfdiEmitido::ORIGENES[$c->origen] ?? $c->origen) : 'XML cargado',
            'cobro_estado' => $estado, 'pagado' => round($pagado, 2), 'saldo' => in_array($estado, ['Por cobrar', 'Cobro parcial'], true) ? round(max(0, $c->total - $pagado), 2) : 0,
            'banco' => $movs->isNotEmpty() ? ['monto' => round($movs->sum('deposito'), 2), 'fecha' => $movs->max('fecha')->format('Y-m-d'), 'n' => $movs->count()] : null,
            'pago_monto' => $c->tipo === 'P' ? round(collect($c->pagos ?? [])->sum('monto'), 2) : null,
            'correo' => $c->relationLoaded('cliente') ? ($c->cliente?->correo ?: $c->cliente?->correo_alterno) : null,
            'enviado_at' => $c->enviado_at?->format('Y-m-d H:i:s'), 'enviado_a' => $c->enviado_a,
            'observaciones' => $c->observaciones, 'carga_id' => $c->carga_emitido_id,
            'creado' => $c->created_at?->format('Y-m-d H:i:s'), 'creado_por' => $c->creador?->name,
            'modificado' => $c->updated_by && $c->updated_at?->ne($c->created_at) ? $c->updated_at?->format('Y-m-d H:i:s') : null, 'modificado_por' => $c->editor?->name,
        ];
    }
}
