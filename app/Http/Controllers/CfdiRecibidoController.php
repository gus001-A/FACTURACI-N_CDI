<?php

namespace App\Http\Controllers;

use App\Models\CfdiRecibido;
use App\Models\Empresa;
use App\Models\Marcador;
use App\Models\MovimientoBancario;
use App\Models\SysLog;
use App\Support\CatalogosSat;
use App\Support\LectorCfdi;
use App\Support\Sat;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CFDI recibidos de proveedores (permiso «consultar»): se cargan los XML timbrados (sueltos o en ZIP, como la descarga masiva del SAT),
 * se leen timbre, impuestos y conceptos, y se consultan por periodo. Los complementos de pago saldan las facturas PPD y los retiros del banco
 * con la factura anotada en la conciliación se muestran como pago.
 */
class CfdiRecibidoController extends Controller
{
    public function index(Request $request): Response
    {
        $empresa = $this->empresa($request);
        $periodos = CfdiRecibido::where('empresa_id', $empresa->id)->pluck('fecha')->map(fn ($f) => $f->format('Y-m'))->unique()->sortDesc()->values();
        $periodo = $request->query('periodo');
        $periodo = $periodo === 'todos' || preg_match('/^\d{4}-\d{2}$/', (string) $periodo) ? $periodo : ($periodos->first() ?? now()->format('Y-m'));

        $cfdis = $this->consulta($empresa, $periodo)->with('marcador:id,nombre,color', 'creador:id,name')->orderByDesc('fecha')->orderByDesc('id')->get();
        $pagos = $this->pagosPorUuid($empresa);
        $banco = $this->pagosBanco($empresa);

        return Inertia::render('Recibidos/Index', [
            'empresa' => ['id' => $empresa->id, 'nombre_corto' => $empresa->nombre_corto, 'rfc' => $empresa->rfc],
            'periodo' => $periodo,
            'periodos' => $periodos->push(now()->format('Y-m'))->unique()->sortDesc()->values(),
            'cfdis' => $cfdis->map(fn (CfdiRecibido $c) => $this->fila($c, $pagos, $banco)),
            'marcadores' => Marcador::orderBy('orden')->orderBy('nombre')->get(['id', 'nombre', 'color']),
            'puedeEliminar' => $request->user()->esSuper() || $request->user()->esAdmin(),
        ]);
    }

    /** Lee los XML y devuelve la vista previa; los válidos quedan 30 minutos en espera con un token. */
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
        // Empresas del usuario por RFC: un XML de otra de sus empresas se registra en esa
        $mias = $request->user()->empresasDisponibles()->filter(fn (Empresa $e) => $request->user()->puedeEn($e, 'consultar'))->keyBy(fn ($e) => mb_strtoupper($e->rfc));
        $token = (string) Str::uuid();
        $this->limpiarTemporales();
        $filas = [];
        $vistos = [];
        foreach ($leidos as $i => $l) {
            $f = ['n' => $i, 'archivo' => $l['nombre'], 'situacion' => 'error', 'mensaje' => $l['error'], 'empresa_id' => null, 'empresa' => null];
            if ($l['xml'] !== null) {
                try {
                    $d = LectorCfdi::leer($l['xml']);
                    $f = [...$f, ...collect($d)->only(['uuid', 'tipo', 'serie', 'folio', 'fecha', 'emisor_rfc', 'emisor_nombre', 'receptor_rfc', 'metodo_pago', 'moneda', 'total'])->all()];
                    $destino = $mias[$d['receptor_rfc']] ?? null;
                    if (isset($vistos[$d['uuid']])) {
                        [$f['situacion'], $f['mensaje']] = ['duplicado', "Repetido en la carga ({$vistos[$d['uuid']]})"];
                    } elseif (isset($mias[$d['emisor_rfc']]) && ! $destino) {
                        [$f['situacion'], $f['mensaje']] = ['omitido', "Lo emitió {$mias[$d['emisor_rfc']]->nombre_corto}: es un CFDI emitido, no recibido"];
                    } elseif (! $destino) {
                        [$f['situacion'], $f['mensaje']] = ['omitido', "El receptor ({$d['receptor_rfc']}) no es ninguna de tus empresas"];
                    } elseif (($previo = CfdiRecibido::withTrashed()->where('empresa_id', $destino->id)->where('uuid', $d['uuid'])->first()) && ! $previo->trashed()) {
                        [$f['situacion'], $f['mensaje'], $f['empresa_id']] = ['duplicado', "Ya está registrado en {$destino->nombre_corto}; se conserva sin cambios", (int) $destino->id];
                    } else {
                        $f['situacion'] = 'nuevo';
                        $f['mensaje'] = collect([$previo ? 'Se había quitado: vuelve con su clasificación anterior' : null,
                            (int) $destino->id === (int) $empresa->id ? null : "Se registrará en {$destino->nombre_corto} (es su RFC)"])->filter()->implode(' · ') ?: null;
                        $f['empresa_id'] = (int) $destino->id;
                        $f['empresa'] = $destino->nombre_corto;
                        Storage::disk('local')->put("recibidos/tmp/{$token}/{$i}.xml", $l['xml']);
                    }
                    $vistos[$d['uuid']] ??= $l['nombre'];
                } catch (RuntimeException $e) {
                    $f['mensaje'] = $e->getMessage();
                }
            }
            $filas[] = $f;
        }
        $c = collect($filas);
        Cache::put("recibidos:{$request->user()->id}:{$token}", ['filas' => $c->where('situacion', 'nuevo')->values()->all(),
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

    /**
     * Carga acumulativa: solo agrega los CFDI que no están registrados; los ya registrados conservan su marcador y observaciones.
     * Un CFDI que se había quitado vuelve con su clasificación anterior. Cada CFDI queda ligado a la carga que lo agregó.
     */
    public function importar(Request $request): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $token = (string) $request->validate(['token' => ['required', 'string', 'uuid']])['token'];
        $carga = Cache::pull("recibidos:{$request->user()->id}:{$token}");
        if (! $carga) {
            throw ValidationException::withMessages(['token' => 'La vista previa expiró. Vuelve a seleccionar los archivos.']);
        }
        $disco = Storage::disk('local');
        $permitidas = $request->user()->empresasDisponibles()->filter(fn (Empresa $e) => $request->user()->puedeEn($e, 'consultar'))->pluck('id')->map(fn ($id) => (int) $id)->all();
        $usuario = $request->user()->id;

        $porEmpresa = []; // empresa_id => [carga, nuevos, restaurados, duplicados, periodos]
        DB::transaction(function () use ($carga, $token, $disco, $permitidas, $usuario, &$porEmpresa) {
            $nuevaCarga = fn (int $id) => ['carga' => DB::table('cargas_recibidos')->insertGetId(['empresa_id' => $id, 'user_id' => $usuario,
                'archivos' => mb_substr($carga['archivos'], 0, 255), 'created_at' => now()]), 'nuevos' => 0, 'restaurados' => 0, 'duplicados' => 0, 'periodos' => []];
            // Los repetidos detectados en la vista previa también quedan en la bitácora de la carga
            foreach ($carga['duplicados'] ?? [] as $id => $n) {
                if (in_array((int) $id, $permitidas, true)) {
                    $porEmpresa[(int) $id] = [...$nuevaCarga((int) $id), 'duplicados' => $n];
                }
            }
            foreach ($carga['filas'] as $f) {
                $id = (int) $f['empresa_id'];
                $tmp = "recibidos/tmp/{$token}/{$f['n']}.xml";
                if (! in_array($id, $permitidas, true) || ! $disco->exists($tmp)) {
                    continue;
                }
                $xml = $disco->get($tmp);
                $d = LectorCfdi::leer($xml);
                $porEmpresa[$id] ??= $nuevaCarga($id);
                $r = &$porEmpresa[$id];
                $previo = CfdiRecibido::withTrashed()->where('empresa_id', $id)->where('uuid', $d['uuid'])->first();
                if ($previo && ! $previo->trashed()) {
                    $r['duplicados']++; // ya registrado: se conserva tal cual
                    unset($r);

                    continue;
                }
                $ruta = "recibidos/{$id}/".substr($d['fecha'], 0, 4)."/{$d['uuid']}.xml";
                $disco->put($ruta, $xml);
                if ($previo) {
                    $previo->restore();
                    $previo->update([...$d, 'carga_recibido_id' => $r['carga'], 'archivo' => $ruta, 'updated_by' => $usuario]);
                    SysLog::registrar('recibidos', $previo, 'CFDI recibido restaurado', "{$previo->serieFolio()} · se volvió a cargar su XML");
                    $r['restaurados']++;
                } else {
                    CfdiRecibido::create([...$d, 'empresa_id' => $id, 'carga_recibido_id' => $r['carga'], 'archivo' => $ruta, 'created_by' => $usuario, 'updated_by' => $usuario]);
                    $r['nuevos']++;
                }
                $r['periodos'][substr($d['fecha'], 0, 7)] = true;
                unset($r);
            }
            unset($r);
            foreach ($porEmpresa as $r) {
                krsort($r['periodos']);
                DB::table('cargas_recibidos')->where('id', $r['carga'])->update(['leidos' => $r['nuevos'] + $r['restaurados'] + $r['duplicados'], 'nuevos' => $r['nuevos'],
                    'restaurados' => $r['restaurados'], 'duplicados' => $r['duplicados'], 'periodos' => implode(',', array_keys($r['periodos'])) ?: null]);
            }
        });
        $disco->deleteDirectory("recibidos/tmp/{$token}");

        $nombres = Empresa::whereIn('id', array_keys($porEmpresa))->pluck('nombre_corto', 'id');
        foreach ($porEmpresa as $id => $r) {
            SysLog::registrar('recibidos', Empresa::find($id), 'Carga de CFDI recibidos',
                "{$nombres[$id]} · {$r['nuevos']} nuevo(s), {$r['restaurados']} restaurado(s), {$r['duplicados']} ya registrado(s) · {$carga['archivos']}");
        }
        $agregados = collect($porEmpresa)->sum(fn ($r) => $r['nuevos'] + $r['restaurados']);
        $texto = collect($porEmpresa)->filter(fn ($r) => $r['nuevos'] + $r['restaurados'])->map(fn ($r, $id) => "{$nombres[$id]}: ".($r['nuevos'] + $r['restaurados']))->implode(' · ');
        // Se abre el periodo más reciente con CFDI agregados en la empresa de trabajo
        $mia = $porEmpresa[(int) $empresa->id] ?? null;
        $periodo = $mia && $mia['periodos'] ? array_key_first($mia['periodos']) : $request->input('periodo');

        return redirect('/recibidos'.($periodo ? "?periodo={$periodo}" : ''))
            ->with('success', $agregados ? "Se agregaron {$agregados} CFDI — {$texto}. Los ya registrados se conservaron sin cambios." : 'No había CFDI nuevos: todos ya estaban registrados.')
            ->with('carga_recibidos', $mia['carga'] ?? null);
    }

    /** Deshace una carga: quita los CFDI que agregó, siempre que nadie los haya clasificado. */
    public function deshacer(Request $request, int $carga): RedirectResponse
    {
        $empresa = $this->empresa($request);
        abort_unless($request->user()->esSuper() || $request->user()->esAdmin(), 403, 'Solo el administrador o el súper usuario deshacen cargas.');
        $registro = DB::table('cargas_recibidos')->where('id', $carga)->where('empresa_id', $empresa->id)->first();
        abort_unless($registro, 404);
        if ($registro->deshecha_at) {
            return back()->with('error', 'Esa carga ya se había deshecho.');
        }
        $cfdis = CfdiRecibido::where('carga_recibido_id', $carga);
        $clasificados = (clone $cfdis)->where(fn ($q) => $q->whereNotNull('marcador_id')->orWhereNotNull('observaciones'))->count();
        if ($clasificados) {
            return back()->with('error', "No se puede deshacer: {$clasificados} CFDI de esta carga ya tienen marcador u observaciones. Quítalos uno por uno si de verdad sobran.");
        }
        $n = 0;
        DB::transaction(function () use ($cfdis, $request, $carga, &$n) {
            foreach ($cfdis->get() as $c) {
                $c->update(['updated_by' => $request->user()->id]);
                $c->delete();
                $n++;
            }
            DB::table('cargas_recibidos')->where('id', $carga)->update(['deshecha_por' => $request->user()->id, 'deshecha_at' => now()]);
        });
        SysLog::registrar('recibidos', $empresa, 'Carga de CFDI recibidos deshecha', "{$registro->archivos}: se quitaron {$n} CFDI");

        return back()->with('success', "Se deshizo la carga: se quitaron {$n} CFDI. Si vuelves a cargar esos XML se registrarán de nuevo.");
    }

    /** Detalle completo de un CFDI recibido. */
    public function show(Request $request, CfdiRecibido $recibido): array
    {
        $empresa = $this->acceso($request, $recibido);
        $pagos = $this->pagosPorUuid($empresa);
        $banco = $this->pagosBanco($empresa);
        // Complementos de pago que saldan este CFDI y CFDI que lo relacionan
        $complementos = CfdiRecibido::where('empresa_id', $empresa->id)->where('tipo', 'P')->get()
            ->flatMap(fn ($p) => collect($p->pagos ?? [])->flatMap(fn ($pg) => collect($pg['documentos'])->where('uuid', $recibido->uuid)
                ->map(fn ($doc) => ['id' => $p->id, 'uuid' => $p->uuid, 'folio' => $p->serieFolio(), 'fecha' => $pg['fecha'], 'parcialidad' => $doc['parcialidad'], 'pagado' => $doc['pagado'], 'saldo' => $doc['saldo']])))
            ->values();
        $uuidsRel = collect($recibido->relacionados ?? [])->pluck('uuid');
        $relacionados = CfdiRecibido::where('empresa_id', $empresa->id)->whereIn('uuid', $uuidsRel)->get()->keyBy('uuid');

        return [
            ...$this->fila($recibido, $pagos, $banco),
            'version' => $recibido->version, 'fecha_timbrado' => $recibido->fecha_timbrado?->format('Y-m-d H:i:s'),
            'emisor_regimen' => $recibido->emisor_regimen ? $recibido->emisor_regimen.' · '.(Sat::REGIMENES[$recibido->emisor_regimen][0] ?? '') : null,
            'receptor_nombre' => $recibido->receptor_nombre, 'receptor_rfc' => $recibido->receptor_rfc,
            'uso_txt' => $recibido->uso_cfdi ? $recibido->uso_cfdi.' · '.(Sat::USOS_CFDI[$recibido->uso_cfdi][0] ?? '') : null,
            'forma_txt' => $recibido->forma_pago ? $recibido->forma_pago.' · '.(Sat::FORMAS_PAGO[$recibido->forma_pago] ?? '') : null,
            'tipo_cambio' => $recibido->tipo_cambio,
            'subtotal' => $recibido->subtotal, 'descuento' => $recibido->descuento, 'iva_16' => $recibido->iva_16, 'iva_8' => $recibido->iva_8, 'base_iva_0' => $recibido->base_iva_0,
            'base_exenta' => $recibido->base_exenta, 'ieps' => $recibido->ieps, 'ret_isr' => $recibido->ret_isr, 'ret_iva' => $recibido->ret_iva,
            'conceptos' => $recibido->conceptos,
            'relacionados' => collect($recibido->relacionados ?? [])->map(fn ($r) => [...$r, 'id' => $relacionados[$r['uuid']]->id ?? null, 'folio' => isset($relacionados[$r['uuid']]) ? $relacionados[$r['uuid']]->serieFolio() : null])->values(),
            'pagos_complemento' => $recibido->pagos ?? [],
            'complementos' => $complementos,
        ];
    }

    /** Clasificación (marcador) y observaciones. */
    public function update(Request $request, CfdiRecibido $recibido): array
    {
        $this->acceso($request, $recibido);
        $d = $request->validate([
            'marcador_id' => ['sometimes', 'nullable', Rule::exists('marcadores', 'id')->whereNull('deleted_at')],
            'observaciones' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);
        if (array_key_exists('observaciones', $d)) {
            $d['observaciones'] = trim((string) $d['observaciones']) ?: null;
        }
        $recibido->fill($d);
        if ($recibido->isDirty()) {
            $cambios = collect($recibido->getDirty())->keys()->map(fn ($k) => $k === 'marcador_id' ? 'marcador: '.(Marcador::find($recibido->marcador_id)?->nombre ?? 'sin marcador') : 'observaciones')->implode(' · ');
            $recibido->updated_by = $request->user()->id;
            $recibido->save();
            SysLog::registrar('recibidos', $recibido, 'CFDI recibido clasificado', "{$recibido->serieFolio()} · {$cambios}");
        }
        $recibido->load('marcador:id,nombre,color', 'editor:id,name');

        return ['marcador' => $recibido->marcador?->only('id', 'nombre', 'color'), 'marcador_id' => $recibido->marcador_id, 'observaciones' => $recibido->observaciones,
            'modificado' => $recibido->updated_at->format('Y-m-d H:i:s'), 'modificado_por' => $request->user()->name];
    }

    public function destroy(Request $request, CfdiRecibido $recibido): RedirectResponse
    {
        $this->acceso($request, $recibido);
        abort_unless($request->user()->esSuper() || $request->user()->esAdmin(), 403, 'Solo el administrador o el súper usuario eliminan CFDI recibidos.');
        $recibido->update(['updated_by' => $request->user()->id]);
        $recibido->delete();
        SysLog::registrar('recibidos', $recibido, 'CFDI recibido eliminado', "{$recibido->serieFolio()} · {$recibido->emisor_nombre} · {$recibido->uuid}");

        return back()->with('success', "Se quitó el CFDI {$recibido->serieFolio()} de {$recibido->emisor_nombre}. Si lo vuelves a cargar se registrará de nuevo.");
    }

    public function xml(Request $request, CfdiRecibido $recibido): StreamedResponse
    {
        $this->acceso($request, $recibido);
        abort_unless(Storage::disk('local')->exists($recibido->archivo), 404, 'No se encontró el XML.');

        return Storage::disk('local')->download($recibido->archivo, "{$recibido->emisor_rfc}_{$recibido->serieFolio()}_{$recibido->uuid}.xml", ['Content-Type' => 'application/xml']);
    }

    /** Representación impresa (no sustituye al XML). */
    public function pdf(Request $request, CfdiRecibido $recibido): HttpResponse
    {
        $empresa = $this->acceso($request, $recibido);
        $pdf = Pdf::loadView('formatos.cfdi_recibido', [
            'c' => $recibido, 'empresa' => $empresa, 'tipos' => LectorCfdi::TIPOS,
            'regimen' => $recibido->emisor_regimen ? $recibido->emisor_regimen.' · '.(Sat::REGIMENES[$recibido->emisor_regimen][0] ?? '') : '—',
            'uso' => $recibido->uso_cfdi ? $recibido->uso_cfdi.' · '.(Sat::USOS_CFDI[$recibido->uso_cfdi][0] ?? '') : '—',
            'forma' => $recibido->forma_pago ? $recibido->forma_pago.' · '.(Sat::FORMAS_PAGO[$recibido->forma_pago] ?? '') : '—',
            'metodo' => $recibido->metodo_pago ? $recibido->metodo_pago.' · '.(CatalogosSat::METODOS_PAGO[$recibido->metodo_pago] ?? '') : '—',
        ])->setPaper('letter');
        $archivo = "{$recibido->emisor_rfc} {$recibido->serieFolio()}.pdf";

        return $request->boolean('descargar') ? $pdf->download($archivo) : $pdf->stream($archivo);
    }

    public function historial(Request $request, CfdiRecibido $recibido): array
    {
        $this->acceso($request, $recibido);

        return ['historial' => SysLog::with('usuario:id,name')->where('tabla', 'cfdi_recibidos')->where('registro_id', $recibido->id)->latest('id')->limit(80)->get()
            ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip])];
    }

    /** Bitácora de cargas de la empresa de trabajo. */
    public function cargas(Request $request): array
    {
        $empresa = $this->empresa($request);

        $vigentes = CfdiRecibido::where('empresa_id', $empresa->id)->whereNotNull('carga_recibido_id')->selectRaw('carga_recibido_id, count(*) as n')
            ->groupBy('carga_recibido_id')->pluck('n', 'carga_recibido_id');

        return ['cargas' => DB::table('cargas_recibidos as c')->leftJoin('users as u', 'u.id', '=', 'c.user_id')->leftJoin('users as d', 'd.id', '=', 'c.deshecha_por')
            ->where('c.empresa_id', $empresa->id)->orderByDesc('c.id')->limit(100)
            ->get(['c.id', 'c.archivos', 'c.leidos', 'c.nuevos', 'c.restaurados', 'c.duplicados', 'c.periodos', 'u.name as usuario', 'c.created_at as fecha', 'c.deshecha_at', 'd.name as deshecha_por'])
            ->map(fn ($c) => [...(array) $c, 'vigentes' => (int) ($vigentes[$c->id] ?? 0), 'periodos' => $c->periodos ? explode(',', $c->periodos) : []])];
    }

    /** Excel del periodo con impuestos desglosados (para la contabilidad). */
    public function exportar(Request $request): StreamedResponse
    {
        $empresa = $this->empresa($request);
        $periodo = (string) $request->query('periodo', 'todos');
        $cfdis = $this->consulta($empresa, $periodo)->with('marcador:id,nombre')->orderBy('fecha')->get();
        $pagos = $this->pagosPorUuid($empresa);
        $banco = $this->pagosBanco($empresa);

        $libro = new Spreadsheet;
        $h = $libro->getActiveSheet()->setTitle('CFDI recibidos');
        $h->setCellValue('A1', "CFDI recibidos · {$empresa->razon_social} ({$empresa->rfc})");
        $h->setCellValue('A2', 'Periodo: '.($periodo === 'todos' ? 'todos' : $periodo).' · generado el '.now()->format('d/m/Y H:i'));
        $h->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $enc = ['Fecha', 'Tipo', 'Serie-folio', 'UUID', 'RFC emisor', 'Proveedor', 'Uso CFDI', 'Método', 'Forma', 'Moneda', 'Subtotal', 'Descuento', 'IVA 16 %', 'IVA 8 %', 'IEPS', 'Ret. ISR', 'Ret. IVA', 'Total', 'Pago', 'Marcador', 'Observaciones'];
        $h->fromArray($enc, null, 'A4');
        $h->getStyle('A4:U4')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $h->getStyle('A4:U4')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('6D5DFC');
        $r = 5;
        foreach ($cfdis as $c) {
            $s = $c->signo() ?: 1;
            $fila = $this->fila($c, $pagos, $banco);
            $h->fromArray([ExcelFecha::PHPToExcel($c->fecha), LectorCfdi::TIPOS[$c->tipo] ?? $c->tipo, $c->serieFolio(), $c->uuid, $c->emisor_rfc, $c->emisor_nombre, $c->uso_cfdi,
                $c->metodo_pago, $c->forma_pago, $c->moneda, $s * $c->subtotal, $s * $c->descuento, $s * $c->iva_16, $s * $c->iva_8, $s * $c->ieps, $s * $c->ret_isr, $s * $c->ret_iva,
                $s * $c->total, $fila['pago_estado'], $c->marcador?->nombre, $c->observaciones], null, "A{$r}");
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
            $h->setAutoFilter('A4:U'.($r - 1));
        }
        foreach (range('A', 'U') as $col) {
            $h->getColumnDimension($col)->setAutoSize(! in_array($col, ['D', 'F', 'U'], true));
        }
        $h->getColumnDimension('D')->setWidth(38);
        $h->getColumnDimension('F')->setWidth(40);
        $h->getColumnDimension('U')->setWidth(40);
        $h->freezePane('A5');

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'), "CFDI recibidos {$empresa->nombre_corto} {$periodo}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    // ===== Apoyo =====

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()->empresaDeTrabajo();
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'consultar'), 403, 'No tienes permiso para consultar CFDI en la empresa seleccionada.');

        return $empresa;
    }

    private function acceso(Request $request, CfdiRecibido $c): Empresa
    {
        $empresa = $c->empresa;
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'consultar'), 403, 'No tienes permiso para consultar CFDI de esa empresa.');

        return $empresa;
    }

    private function consulta(Empresa $empresa, ?string $periodo)
    {
        return CfdiRecibido::where('empresa_id', $empresa->id)->when($periodo && $periodo !== 'todos', function ($q) use ($periodo) {
            $inicio = Carbon::createFromFormat('Y-m-d', "{$periodo}-01")->startOfDay();
            $q->where('fecha', '>=', $inicio)->where('fecha', '<', $inicio->copy()->addMonth());
        });
    }

    /** Importe pagado por UUID según los complementos de pago registrados (y el último saldo insoluto). */
    private function pagosPorUuid(Empresa $empresa): array
    {
        $r = [];
        foreach (CfdiRecibido::where('empresa_id', $empresa->id)->where('tipo', 'P')->get(['uuid', 'pagos']) as $p) {
            foreach ($p->pagos ?? [] as $pg) {
                foreach ($pg['documentos'] ?? [] as $d) {
                    $r[$d['uuid']]['pagado'] = ($r[$d['uuid']]['pagado'] ?? 0) + $d['pagado'];
                    $r[$d['uuid']]['n'] = ($r[$d['uuid']]['n'] ?? 0) + 1;
                }
            }
        }

        return $r;
    }

    /** Retiros del banco con la factura anotada en la conciliación (serie-folio o UUID), por clave normalizada. */
    private function pagosBanco(Empresa $empresa): Collection
    {
        return MovimientoBancario::where('empresa_id', $empresa->id)->where('retiro', '>', 0)->whereNotNull('factura')->get(['fecha', 'retiro', 'factura'])
            ->groupBy(fn ($m) => self::clave($m->factura));
    }

    /** Borra las vistas previas que no se registraron (más de un día). */
    private function limpiarTemporales(): void
    {
        $disco = Storage::disk('local');
        foreach ($disco->directories('recibidos/tmp') as $dir) {
            $archivos = $disco->files($dir);
            if (! $archivos || $disco->lastModified($archivos[0]) < now()->subDay()->getTimestamp()) {
                $disco->deleteDirectory($dir);
            }
        }
    }

    private static function clave(?string $t): string
    {
        return preg_replace('/[^A-Z0-9]/', '', mb_strtoupper((string) $t));
    }

    private function fila(CfdiRecibido $c, array $pagos, Collection $banco): array
    {
        // Pago: PUE se paga al emitirse; PPD con complementos de pago
        $pagado = $pagos[$c->uuid]['pagado'] ?? 0;
        $estado = match (true) {
            $c->tipo !== 'I' => 'No aplica',
            $c->metodo_pago !== 'PPD' => 'Pagada (PUE)',
            $pagado >= $c->total - 0.01 => 'Pagada',
            $pagado > 0 => 'Pago parcial',
            default => 'Por pagar',
        };
        $claves = array_filter([$c->folio ? self::clave($c->serie.$c->folio) : null, self::clave(mb_substr($c->uuid, 0, 8)), self::clave($c->uuid)]);
        $movs = collect($claves)->flatMap(fn ($k) => $banco[$k] ?? [])->unique(fn ($m) => $m->fecha->format('Y-m-d').$m->retiro);

        return [
            'id' => $c->id, 'uuid' => $c->uuid, 'tipo' => $c->tipo, 'tipo_txt' => LectorCfdi::TIPOS[$c->tipo] ?? $c->tipo, 'folio' => $c->serieFolio(),
            'fecha' => $c->fecha->format('Y-m-d H:i:s'), 'emisor_rfc' => $c->emisor_rfc, 'emisor_nombre' => $c->emisor_nombre ?: $c->emisor_rfc,
            'uso_cfdi' => $c->uso_cfdi, 'metodo_pago' => $c->metodo_pago, 'forma_pago' => $c->forma_pago, 'moneda' => $c->moneda === 'XXX' ? 'MXN' : $c->moneda,
            'tc' => in_array($c->moneda, ['MXN', 'XXX'], true) ? 1 : (float) ($c->tipo_cambio ?: 0),
            'subtotal' => $c->subtotal, 'iva' => round($c->iva_16 + $c->iva_8, 2), 'retenciones' => round($c->ret_isr + $c->ret_iva, 2), 'total' => $c->total, 'signo' => $c->signo(),
            'n_conceptos' => count($c->conceptos ?? []), 'concepto' => $c->conceptos[0]['descripcion'] ?? null,
            'pago_estado' => $estado, 'pagado' => round($pagado, 2), 'saldo' => $c->metodo_pago === 'PPD' && $c->tipo === 'I' ? round(max(0, $c->total - $pagado), 2) : 0,
            'banco' => $movs->isNotEmpty() ? ['monto' => round($movs->sum('retiro'), 2), 'fecha' => $movs->max('fecha')->format('Y-m-d'), 'n' => $movs->count()] : null,
            'pago_monto' => $c->tipo === 'P' ? round(collect($c->pagos ?? [])->sum('monto'), 2) : null,
            'marcador_id' => $c->marcador_id, 'marcador' => $c->marcador?->only('id', 'nombre', 'color'), 'observaciones' => $c->observaciones, 'carga_id' => $c->carga_recibido_id,
            'creado' => $c->created_at?->format('Y-m-d H:i:s'), 'creado_por' => $c->creador?->name,
            'modificado' => $c->updated_by && $c->updated_at?->ne($c->created_at) ? $c->updated_at?->format('Y-m-d H:i:s') : null, 'modificado_por' => $c->editor?->name,
        ];
    }
}
