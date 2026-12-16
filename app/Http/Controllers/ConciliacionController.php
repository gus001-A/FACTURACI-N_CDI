<?php

namespace App\Http\Controllers;

use App\Models\CuentaBancaria;
use App\Models\DiferenciaMovimiento;
use App\Models\Empresa;
use App\Models\Giro;
use App\Models\ImportacionBanco;
use App\Models\Marcador;
use App\Models\MovimientoBancario;
use App\Models\NotaVenta;
use App\Models\SysLog;
use App\Support\LectorEstadoCuenta;
use App\Support\Sat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelFecha;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Conciliación bancaria: se importa el archivo original del banco (sin plantilla), se revisa una vista previa
 * y cada movimiento se concilia con un marcador, un número de factura y una observación.
 * Al volver a subir un periodo que se traslapa, los movimientos que ya existen no se duplican ni pierden su avance.
 */
class ConciliacionController extends Controller
{
    public function index(Request $request): Response
    {
        $empresas = $this->empresas($request);
        abort_if($empresas->isEmpty(), 403, 'No tienes permiso de conciliación bancaria en ninguna empresa.');

        $empresa = $empresas->firstWhere('id', $request->integer('empresa')) ?? $empresas->firstWhere('id', $request->user()->empresaDeTrabajo()?->id) ?? $empresas->first();
        $cuenta = $empresa->cuentas->firstWhere('id', $request->integer('cuenta')) ?? $empresa->cuentas->first();

        $movimientos = $cuenta ? MovimientoBancario::with(['editor:id,name', 'autorizador:id,name', 'diferencias' => fn ($q) => $q->where('estado', 'pendiente')->with('importacion:id,archivo')])
            ->where('cuenta_bancaria_id', $cuenta->id)->orderBy('fecha')->orderBy('id')->get() : collect();
        $notas = $this->notas($empresa->id, $movimientos->pluck('folio'));
        $movimientos = $movimientos->map(fn (MovimientoBancario $m) => $this->fila($m, $notas));
        $empresa->loadMissing(['giros', 'series']);

        return Inertia::render('Conciliacion/Index', [
            'empresas' => $empresas->map(fn (Empresa $e) => [
                'id' => $e->id, 'nombre_corto' => $e->nombre_corto, 'rfc' => $e->rfc,
                'cuentas' => $e->cuentas->map(fn (CuentaBancaria $c) => ['id' => $c->id, 'banco' => $c->banco, 'etiqueta' => $c->etiqueta(), 'moneda' => $c->moneda])->values(),
            ])->values(),
            'seleccion' => ['empresa' => $empresa->id, 'cuenta' => $cuenta?->id],
            'movimientos' => $movimientos,
            'importaciones' => $cuenta ? ImportacionBanco::with('creador:id,name')->where('cuenta_bancaria_id', $cuenta->id)->latest('id')->get()
                ->map(fn (ImportacionBanco $i) => [
                    'id' => $i->id, 'archivo' => $i->archivo, 'desde' => $i->desde?->format('Y-m-d'), 'hasta' => $i->hasta?->format('Y-m-d'),
                    'leidos' => $i->leidos, 'nuevos' => $i->nuevos, 'repetidos' => $i->repetidos, 'diferencias' => $i->diferencias,
                    'usuario' => $i->creador?->name, 'fecha' => $i->created_at->format('Y-m-d H:i'),
                ]) : [],
            // Series para reconocer folios de notas de venta (por giro) y facturas de la empresa
            'series' => [
                'notas' => $empresa->giros->map(fn ($g) => ['serie' => $g->serie, 'nombre' => $g->nombre, 'color' => $g->color])->values(),
                'facturas' => $empresa->series->map(fn ($s) => ['serie' => $s->serie, 'nombre' => Sat::TIPOS_SERIE[$s->tipo]['nombre'] ?? $s->tipo, 'color' => Sat::TIPOS_SERIE[$s->tipo]['color'] ?? '#6d5dfc'])->values(),
            ],
            'estados' => MovimientoBancario::ESTADOS,
            'puedeAutorizar' => $this->puedeAutorizar($request),
            'marcadores' => Marcador::orderBy('orden')->orderBy('id')->get(['id', 'nombre', 'color']),
        ]);
    }

    /** Lee el archivo y devuelve la vista previa. El archivo queda guardado temporalmente hasta confirmar. */
    public function previsualizar(Request $request): array
    {
        $request->validate([
            'cuenta_id' => ['required', 'integer'],
            'token' => ['nullable', 'string', 'regex:/^[a-z0-9-]{36}\.(xls|xlsx|csv)$/'],
            'archivo' => ['required_without:token', 'nullable', 'file', 'max:10240', 'extensions:xls,xlsx,csv'],
        ], [
            'archivo.extensions' => 'Solo se aceptan archivos XLS, XLSX o CSV, tal como los descarga del banco.',
            'archivo.max' => 'El archivo pesa más de 10 MB.',
            'archivo.required_without' => 'Selecciona el archivo del banco.',
        ]);
        $cuenta = $this->cuenta($request, $request->integer('cuenta_id'));

        // Las vistas previas que nunca se confirmaron se borran al día siguiente
        $disco = Storage::disk('local');
        foreach ($disco->files('estados/tmp') as $viejo) {
            if ($disco->lastModified($viejo) < now()->subDay()->getTimestamp()) {
                $disco->delete($viejo);
            }
        }

        if ($request->hasFile('archivo')) {
            $ext = strtolower($request->file('archivo')->getClientOriginalExtension());
            $token = Str::uuid().'.'.$ext;
            $request->file('archivo')->storeAs('estados/tmp', $token, 'local');
            $nombre = $request->file('archivo')->getClientOriginalName();
        } else {
            $token = $request->string('token')->value();
            abort_unless($disco->exists("estados/tmp/$token"), 422, 'El archivo ya no está disponible. Vuelve a cargarlo.');
            $nombre = $request->string('nombre')->limit(200, '')->value() ?: $token;
        }

        $lectura = $this->leer($token, $nombre);
        $movs = $this->clasificar($cuenta, $lectura['movimientos']);
        $validos = $movs->whereNull('error');
        $nuevos = $validos->where('situacion', 'nuevo');
        $avisos = $lectura['avisos'];
        if ($lectura['banco'] && $cuenta->banco !== 'Otro' && $lectura['banco'] !== $cuenta->banco) {
            $avisos[] = "El archivo parece ser de {$lectura['banco']}, pero la cuenta seleccionada es de {$cuenta->banco}. Revisa que elegiste la cuenta correcta.";
        }

        return [
            'token' => $token,
            'nombre' => $nombre,
            'banco' => $lectura['banco'],
            'fila_encabezado' => $lectura['fila_encabezado'],
            'mapeo' => collect($lectura['mapeo'])->map(fn ($enc, $campo) => ['campo' => LectorEstadoCuenta::CAMPOS[$campo] ?? $campo, 'encabezado' => $enc])->values(),
            'avisos' => $avisos,
            'resumen' => [
                'leidos' => $movs->count(), 'nuevos' => $nuevos->count(), 'repetidos' => $validos->where('situacion', 'repetido')->count(),
                'diferencias' => $validos->where('situacion', 'diferencia')->count(), 'errores' => $movs->whereNotNull('error')->count(),
                'desde' => $validos->min('fecha'), 'hasta' => $validos->max('fecha'),
                'depositos' => round($nuevos->sum('deposito'), 2), 'retiros' => round($nuevos->sum('retiro'), 2),
            ],
            'movimientos' => $movs->map(fn ($m) => collect($m)->except(['llave', 'huella', 'existente']))->values(),
        ];
    }

    /**
     * Importación acumulativa: agrega solo los movimientos nuevos. Los ya registrados conservan su conciliación (folio, factura, marcador,
     * observación, estado y autorización), los que no vienen en el archivo no se tocan, y si uno registrado viene con datos distintos
     * se genera una diferencia para revisión manual en lugar de sobrescribirlo.
     */
    public function importar(Request $request): RedirectResponse
    {
        $request->validate([
            'cuenta_id' => ['required', 'integer'],
            'token' => ['required', 'string', 'regex:/^[a-z0-9-]{36}\.(xls|xlsx|csv)$/'],
            'nombre' => ['nullable', 'string', 'max:200'],
        ]);
        $cuenta = $this->cuenta($request, $request->integer('cuenta_id'));
        $token = $request->string('token')->value();
        abort_unless(Storage::disk('local')->exists("estados/tmp/$token"), 422, 'El archivo ya no está disponible. Vuelve a cargarlo.');

        $lectura = $this->leer($token, $request->input('nombre'));
        $validos = $this->clasificar($cuenta, $lectura['movimientos'])->whereNull('error');
        if ($validos->isEmpty()) {
            throw ValidationException::withMessages(['archivo' => 'El archivo no tiene movimientos válidos para importar.']);
        }

        $ruta = "estados/{$cuenta->empresa_id}/{$token}";
        $imp = DB::transaction(function () use ($request, $cuenta, $validos, $token, $ruta) {
            $imp = ImportacionBanco::create([
                'empresa_id' => $cuenta->empresa_id, 'cuenta_bancaria_id' => $cuenta->id,
                'archivo' => $request->input('nombre') ?: $token, 'ruta' => $ruta,
                'desde' => $validos->min('fecha'), 'hasta' => $validos->max('fecha'), 'leidos' => $validos->count(), 'created_by' => $request->user()->id,
            ]);
            $ahora = now();
            $nuevos = 0;
            foreach ($validos->where('situacion', 'nuevo')->chunk(500) as $bloque) {
                $nuevos += MovimientoBancario::insertOrIgnore($bloque->map(fn ($m) => [
                    'empresa_id' => $cuenta->empresa_id, 'cuenta_bancaria_id' => $cuenta->id, 'importacion_banco_id' => $imp->id,
                    'fecha' => $m['fecha'], 'movimiento' => $m['movimiento'], 'concepto' => $m['concepto'], 'referencia' => $m['referencia'],
                    'deposito' => $m['deposito'], 'retiro' => $m['retiro'], 'saldo' => $m['saldo'], 'llave' => $m['llave'], 'huella' => $m['huella'],
                    'estado' => 'pendiente', 'created_at' => $ahora, 'updated_at' => $ahora,
                ])->values()->all());
            }
            $diferencias = $validos->where('situacion', 'diferencia');
            foreach ($diferencias as $m) {
                DiferenciaMovimiento::create([
                    'movimiento_bancario_id' => $m['existente'], 'importacion_banco_id' => $imp->id, 'huella' => $m['huella'], 'campos' => $m['campos'],
                    'datos' => collect($m)->only(array_keys(MovimientoBancario::DATOS_BANCO))->all(),
                ]);
            }
            $imp->update(['nuevos' => $nuevos, 'repetidos' => $validos->count() - $nuevos - $diferencias->count(), 'diferencias' => $diferencias->count()]);

            return $imp;
        });
        Storage::disk('local')->move("estados/tmp/$token", $ruta);
        SysLog::registrar('conciliacion', $imp, 'Importación de movimientos',
            "{$imp->archivo} → {$cuenta->etiqueta()}: {$imp->nuevos} nuevo(s), {$imp->repetidos} ya registrado(s), {$imp->diferencias} con diferencias");

        $msg = $imp->nuevos ? "Se agregaron {$imp->nuevos} movimiento(s) nuevo(s)." : 'No había movimientos nuevos.';
        $msg .= $imp->repetidos ? " {$imp->repetidos} ya estaban registrados y conservan su conciliación." : '';
        $msg .= $imp->diferencias ? " {$imp->diferencias} movimiento(s) registrados vinieron con datos distintos: quedaron en revisión, sin sobrescribirse." : '';

        return redirect("/conciliacion?empresa={$cuenta->empresa_id}&cuenta={$cuenta->id}")->with($imp->diferencias ? 'error' : 'success', $msg);
    }

    /**
     * Concilia un movimiento (se guarda al momento): folio / nota de venta, factura, marcador, observación y estado.
     * Solo se envían los campos que cambiaron. Un movimiento autorizado no se edita hasta regresarlo a «En proceso».
     */
    public function conciliar(Request $request, MovimientoBancario $movimiento): array
    {
        $this->cuenta($request, $movimiento->cuenta_bancaria_id);
        $campos = ['folio', 'factura', 'marcador_id', 'observacion', 'estado'];
        // Las observaciones conservan sus renglones; en lo demás se juntan los espacios
        $request->merge(collect($request->only($campos))->map(fn ($v, $k) => ! is_string($v) ? $v : (trim($v) === '' ? null
            : ($k === 'observacion' ? trim(preg_replace(['/\r\n?/', '/[ \t]+/', '/ *\n */', '/\n{3,}/'], ["\n", ' ', "\n", "\n\n"], $v)) : trim(preg_replace('/\s+/', ' ', $v)))))->all());
        foreach (['folio', 'factura'] as $k) {
            if ($request->filled($k)) {
                $request->merge([$k => mb_strtoupper($request->input($k))]);
            }
        }
        if ($request->filled('folio')) {
            $request->merge(['folio' => $this->folioNota($movimiento->empresa_id, $request->input('folio'))]);
        }
        $data = $request->validate([
            'folio' => ['sometimes', 'nullable', 'string', 'max:40'],
            'factura' => ['sometimes', 'nullable', 'string', 'max:40'],
            'marcador_id' => ['sometimes', 'nullable', 'integer', Rule::exists('marcadores', 'id')->whereNull('deleted_at')],
            'observacion' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'estado' => ['sometimes', 'required', Rule::in(array_keys(MovimientoBancario::ESTADOS))],
        ], [
            'folio.max' => 'El folio admite máximo 40 caracteres.', 'factura.max' => 'La factura admite máximo 40 caracteres.',
            'observacion.max' => 'La observación admite máximo 2,000 caracteres.', 'estado.in' => 'Elige un estado válido.',
        ]);

        $estado = $data['estado'] ?? $movimiento->estado;
        $otros = collect($data)->except('estado')->filter(fn ($v, $k) => (string) $v !== (string) $movimiento->$k);
        if ($movimiento->estado === 'autorizado' && $estado === 'autorizado' && $otros->isNotEmpty()) {
            throw ValidationException::withMessages(['estado' => 'El movimiento está autorizado. Cámbialo a «En proceso» para editarlo.']);
        }
        if (($estado === 'autorizado') !== ($movimiento->estado === 'autorizado') && ! $this->puedeAutorizar($request)) {
            throw ValidationException::withMessages(['estado' => 'Solo un administrador puede autorizar o desautorizar movimientos.']);
        }

        $antes = $movimiento->only($campos);
        $movimiento->fill([...$data, 'updated_by' => $request->user()->id]);
        // Al registrar una observación (o una vinculación) se considera que empezó su revisión: pendiente → «En proceso»
        if (! isset($data['estado']) && $movimiento->estado === 'pendiente' && $movimiento->trabajado()) {
            $movimiento->estado = 'proceso';
        }
        // Se autoriza cuando su documentación está completa: al menos factura, folio, marcador u observación que lo respalde
        if ($movimiento->estado === 'autorizado' && $movimiento->isDirty('estado') && ! $movimiento->trabajado()) {
            throw ValidationException::withMessages(['estado' => 'Antes de autorizar registra la factura, el folio, el marcador o una observación que documente el movimiento.']);
        }
        if ($movimiento->isDirty('estado')) {
            $autorizado = $movimiento->estado === 'autorizado';
            $movimiento->autorizado_por = $autorizado ? $request->user()->id : null;
            $movimiento->autorizado_at = $autorizado ? now() : null;
        }
        if ($movimiento->isDirty($campos)) {
            $movimiento->save();
            SysLog::registrar('conciliacion', $movimiento, $movimiento->wasChanged('estado') && $movimiento->estado === 'autorizado' ? 'Autorización' : 'Conciliación',
                $this->cambios($antes, $movimiento));
        }

        return $this->fila($movimiento->load(['editor:id,name', 'autorizador:id,name', 'diferencias' => fn ($q) => $q->where('estado', 'pendiente')->with('importacion:id,archivo')]));
    }

    /** Historial (bitácora) de un movimiento: quién cambió qué y cuándo. */
    public function historial(Request $request, MovimientoBancario $movimiento): array
    {
        $this->cuenta($request, $movimiento->cuenta_bancaria_id);

        return [
            'historial' => SysLog::with('usuario:id,name')->where('tabla', 'movimientos_bancarios')->where('registro_id', $movimiento->id)
                ->latest('id')->limit(80)->get()
                ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip]),
        ];
    }

    /** Revisión manual de una diferencia: conservar lo registrado o aplicar los datos del archivo (la conciliación no se toca). */
    public function resolverDiferencia(Request $request, DiferenciaMovimiento $diferencia): RedirectResponse
    {
        $mov = $diferencia->movimiento;
        $this->cuenta($request, $mov->cuenta_bancaria_id);
        $accion = $request->validate(['accion' => ['required', Rule::in(['conservar', 'aplicar'])]])['accion'];
        abort_unless($diferencia->estado === 'pendiente', 422, 'Esta diferencia ya fue revisada.');
        if ($accion === 'aplicar' && $mov->estado === 'autorizado') {
            return back()->with('error', 'El movimiento está autorizado. Cámbialo a «En proceso» antes de aplicar los datos del archivo.');
        }

        DB::transaction(function () use ($request, $diferencia, $mov, $accion) {
            $nombres = collect($diferencia->campos)->map(fn ($c) => MovimientoBancario::DATOS_BANCO[$c] ?? $c)->implode(', ');
            if ($accion === 'aplicar') {
                $antes = $mov->only($diferencia->campos);
                $mov->fill([...collect($diferencia->datos)->only($diferencia->campos)->all(), 'updated_by' => $request->user()->id]);
                $mov->huella = LectorEstadoCuenta::huella($mov->only(array_keys(MovimientoBancario::DATOS_BANCO)));
                $mov->save();
                SysLog::registrar('conciliacion', $mov, 'Diferencia aplicada', "Se tomaron del archivo: $nombres. Antes: ".collect($antes)->map(fn ($v) => $v ?? '—')->implode(' · '));
            } else {
                SysLog::registrar('conciliacion', $mov, 'Diferencia descartada', "Se conservó lo registrado ($nombres)");
            }
            $diferencia->update(['estado' => $accion === 'aplicar' ? 'aplicado' : 'conservado', 'resuelto_por' => $request->user()->id, 'resuelto_at' => now()]);
        });

        return back()->with('success', $accion === 'aplicar' ? 'Se aplicaron los datos del archivo; la conciliación del movimiento se conservó.' : 'Se conservaron los datos registrados.');
    }

    /** Deshace una importación: quita sus movimientos, siempre que ninguno esté conciliado todavía. */
    public function deshacer(Request $request, ImportacionBanco $importacion): RedirectResponse
    {
        $cuenta = $this->cuenta($request, $importacion->cuenta_bancaria_id);
        $movs = MovimientoBancario::where('importacion_banco_id', $importacion->id);
        $conciliados = (clone $movs)->where(fn ($q) => $q->whereNotNull('marcador_id')->orWhereNotNull('factura')->orWhereNotNull('folio')
            ->orWhereNotNull('observacion')->orWhere('estado', '!=', 'pendiente'))->count();
        if ($conciliados) {
            return back()->with('error', "No se puede deshacer: {$conciliados} movimiento(s) de este archivo ya tienen folio, factura, marcador, observación o cambio de estado.");
        }
        $n = $movs->delete();
        SysLog::registrar('conciliacion', $importacion, 'Importación deshecha', "{$importacion->archivo}: se quitaron {$n} movimiento(s) de {$cuenta->etiqueta()}");
        Storage::disk('local')->delete($importacion->ruta);
        $importacion->delete();

        return back()->with('success', "Se quitaron {$n} movimiento(s) del archivo {$importacion->archivo}.");
    }

    /** Descarga el archivo original tal como lo entregó el banco. */
    public function archivo(Request $request, ImportacionBanco $importacion): StreamedResponse
    {
        $this->cuenta($request, $importacion->cuenta_bancaria_id);
        abort_unless(Storage::disk('local')->exists($importacion->ruta), 404, 'El archivo original ya no está disponible.');

        return Storage::disk('local')->download($importacion->ruta, $importacion->archivo);
    }

    /**
     * Exporta a Excel (.xlsx) la hoja de conciliación de la cuenta con los filtros de la barra (periodo aaaa-mm, estado, marcador),
     * con quién autorizó y cuándo.
     */
    public function exportar(Request $request): StreamedResponse
    {
        $cuenta = $this->cuenta($request, $request->integer('cuenta'));
        $periodo = preg_match('/^\d{4}-\d{2}$/', (string) $request->input('periodo')) ? $request->input('periodo') : null;
        $estado = (string) $request->input('estado');
        $marcador = (string) $request->input('marcador');
        $movs = MovimientoBancario::with(['marcador:id,nombre', 'autorizador:id,name', 'editor:id,name'])->where('cuenta_bancaria_id', $cuenta->id)
            ->when($periodo, fn ($q) => $q->whereYear('fecha', substr($periodo, 0, 4))->whereMonth('fecha', substr($periodo, 5, 2)))
            ->when(isset(MovimientoBancario::ESTADOS[$estado]), fn ($q) => $q->where('estado', $estado))
            ->when($estado === 'diferencias', fn ($q) => $q->whereHas('diferencias', fn ($d) => $d->where('estado', 'pendiente')))
            ->when($marcador === 'sin', fn ($q) => $q->whereNull('marcador_id'))
            ->when(ctype_digit($marcador), fn ($q) => $q->where('marcador_id', (int) $marcador))
            ->orderBy('fecha')->orderBy('id')->get();

        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        $hoja->setTitle('Conciliación');
        $hoja->setCellValue('A1', "Conciliación bancaria · {$cuenta->empresa->nombre_corto} · {$cuenta->etiqueta()}");
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->setCellValue('A2', 'Exportado el '.now()->format('d/m/Y H:i').' por '.$request->user()->name.($periodo ? " · periodo {$periodo}" : ''));
        $hoja->getStyle('A2')->getFont()->setItalic(true)->getColor()->setRGB('6B6B76');

        $titulos = ['Fecha', 'Movimiento', 'Concepto bancario', 'Referencia', 'Abono', 'Cargo', 'Saldo', 'Folio', 'Factura', 'Marcador', 'Observaciones', 'Estado', 'Autorizó', 'Autorizado el', 'Modificó', 'Modificado el'];
        $hoja->fromArray($titulos, null, 'A4');
        $hoja->getStyle('A4:P4')->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '6D5DFC']],
        ]);
        $colores = ['pendiente' => ['FEF9C3', 'A16207'], 'proceso' => ['DBEAFE', '1D4ED8'], 'autorizado' => ['DCFCE7', '15803D']];
        $r = 5;
        foreach ($movs as $m) {
            $hoja->fromArray([null, $m->movimiento, $m->concepto, $m->referencia, (float) $m->deposito ?: null, (float) $m->retiro ?: null,
                $m->saldo !== null ? (float) $m->saldo : null, $m->folio, $m->factura, $m->marcador?->nombre, $m->observacion,
                MovimientoBancario::ESTADOS[$m->estado] ?? $m->estado, $m->autorizador?->name, $m->autorizado_at?->format('d/m/Y H:i'),
                $m->editor?->name, $m->updated_by ? $m->updated_at?->format('d/m/Y H:i') : null], null, "A{$r}", true);
            $hoja->setCellValue("A{$r}", ExcelFecha::PHPToExcel($m->fecha->copy()->startOfDay()));
            $hoja->setCellValueExplicit("B{$r}", $m->movimiento, DataType::TYPE_STRING);
            [$fondo, $texto] = $colores[$m->estado] ?? ['FFFFFF', '1D1D24'];
            $hoja->getStyle("L{$r}")->applyFromArray(['font' => ['bold' => true, 'color' => ['rgb' => $texto]], 'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $fondo]]]);
            $hoja->getStyle("K{$r}")->getAlignment()->setWrapText(true);
            $r++;
        }
        $ultimo = max(5, $r - 1);
        if ($movs->isNotEmpty()) {
            $hoja->setCellValue("D{$r}", 'Totales');
            $hoja->setCellValue("E{$r}", '=SUM(E5:E'.($r - 1).')');
            $hoja->setCellValue("F{$r}", '=SUM(F5:F'.($r - 1).')');
            $hoja->getStyle("D{$r}:F{$r}")->getFont()->setBold(true);
        }
        $hoja->getStyle("A5:A{$ultimo}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $hoja->getStyle("E5:G{$r}")->getNumberFormat()->setFormatCode('$#,##0.00;-$#,##0.00');
        $hoja->getStyle("E5:E{$r}")->getFont()->getColor()->setRGB('047857');
        $hoja->getStyle("F5:F{$r}")->getFont()->getColor()->setRGB('B91C1C');
        foreach (['A' => 12, 'B' => 12, 'C' => 42, 'D' => 18, 'E' => 14, 'F' => 14, 'G' => 15, 'H' => 12, 'I' => 12, 'J' => 18, 'K' => 45, 'L' => 13, 'M' => 18, 'N' => 17, 'O' => 18, 'P' => 17] as $c => $w) {
            $hoja->getColumnDimension($c)->setWidth($w);
        }
        $hoja->freezePane('A5');
        $hoja->setAutoFilter("A4:P{$ultimo}");

        $nombre = 'conciliacion-'.Str::slug($cuenta->empresa->nombre_corto.' '.$cuenta->etiqueta().($periodo ? " {$periodo}" : '')).'.xlsx';

        return response()->streamDownload(function () use ($libro) {
            (new Xlsx($libro))->save('php://output');
        }, $nombre, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * Resumen contable en PDF del periodo seleccionado (se muestra en un modal; con «descargar» se baja el archivo).
     * Alcance: la cuenta elegida o todas las cuentas de su empresa. Incluye saldo inicial y final cuando el banco los trae,
     * totales de abonos y cargos, número e importe por estado, totales por marcador y por cuenta, y porcentaje autorizado.
     */
    public function resumen(Request $request): HttpResponse
    {
        $cuenta = $this->cuenta($request, $request->integer('cuenta'));
        $request->validate(['desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date', 'after_or_equal:desde'], 'alcance' => ['nullable', Rule::in(['cuenta', 'empresa'])]]);
        $todas = $request->input('alcance') === 'empresa';
        $cuentas = $todas ? CuentaBancaria::where('empresa_id', $cuenta->empresa_id)->orderBy('banco')->orderBy('id')->get() : collect([$cuenta]);
        $movs = MovimientoBancario::with('marcador')->whereIn('cuenta_bancaria_id', $cuentas->pluck('id'))
            ->when($request->filled('desde'), fn ($q) => $q->whereDate('fecha', '>=', $request->input('desde')))
            ->when($request->filled('hasta'), fn ($q) => $q->whereDate('fecha', '<=', $request->input('hasta')))
            ->orderBy('fecha')->orderBy('id')->get();

        $porCuenta = $cuentas->map(function (CuentaBancaria $c) use ($movs) {
            $l = $movs->where('cuenta_bancaria_id', $c->id);
            [$inicial, $final] = $this->saldos($l);

            return ['nombre' => $c->etiqueta(), 'moneda' => $c->moneda, 'n' => $l->count(), 'depositos' => $l->sum('deposito'), 'retiros' => $l->sum('retiro'),
                'inicial' => $inicial, 'final' => $final, 'autorizados' => $l->where('estado', 'autorizado')->count()];
        })->values();
        // Saldos del alcance: los de la cuenta, o la suma de las cuentas si todas los traen
        $conSaldo = $porCuenta->where('n', '>', 0);
        $inicial = $conSaldo->isNotEmpty() && $conSaldo->every(fn ($c) => $c['inicial'] !== null) ? $conSaldo->sum('inicial') : null;
        $final = $conSaldo->isNotEmpty() && $conSaldo->every(fn ($c) => $c['final'] !== null) ? $conSaldo->sum('final') : null;

        $pdf = Pdf::loadView('formatos.conciliacion', [
            'empresa' => $cuenta->empresa, 'cuenta' => $cuenta, 'todas' => $todas,
            'alcance' => $todas ? "Todas las cuentas ({$cuentas->count()})" : $cuenta->etiqueta(),
            'desde' => $request->input('desde') ?: $movs->min('fecha'), 'hasta' => $request->input('hasta') ?: $movs->max('fecha'),
            'total' => ['n' => $movs->count(), 'depositos' => $movs->sum('deposito'), 'retiros' => $movs->sum('retiro'), 'inicial' => $inicial, 'final' => $final,
                'autorizados' => $movs->where('estado', 'autorizado')->count(), 'pendientes' => $movs->reject->vinculado()->where('deposito', '>', 0)->count()],
            'sumas' => $this->sumas($movs),
            'estados' => collect(MovimientoBancario::ESTADOS)->map(fn ($n, $e) => ['clave' => $e, 'nombre' => $n, 'n' => $movs->where('estado', $e)->count(),
                'depositos' => $movs->where('estado', $e)->sum('deposito'), 'retiros' => $movs->where('estado', $e)->sum('retiro')])->values(),
            'cuentas' => $porCuenta,
            'usuario' => $request->user()->name,
        ]);
        $archivo = "Resumen contable {$cuenta->empresa->nombre_corto}".($todas ? '' : " - {$cuenta->etiqueta()}").'.pdf';
        $archivo = str_replace(['···', '·', '/', '\\'], ['', '-', '-', '-'], $archivo);

        return $request->boolean('descargar') ? $pdf->download($archivo) : $pdf->stream($archivo);
    }

    /**
     * Saldo inicial (antes del primer movimiento) y final (después del último) del periodo, si el banco trae saldos.
     * Como los bancos listan ascendente o descendente, se arma la cadena: el primero es aquel cuyo saldo previo no es el saldo
     * de ningún otro movimiento, y el último aquel cuyo saldo no es el saldo previo de ningún otro.
     *
     * @return array{0: ?float, 1: ?float}
     */
    private function saldos(Collection $movs): array
    {
        $l = $movs->filter(fn ($m) => $m->saldo !== null)->values();
        if ($l->isEmpty()) {
            return [null, null];
        }
        $previo = fn ($m) => round((float) $m->saldo - (float) $m->deposito + (float) $m->retiro, 2);
        $saldos = $l->map(fn ($m) => round((float) $m->saldo, 2));
        $previos = $l->map($previo);
        $esta = fn ($v, Collection $lista, int $yo) => $lista->contains(fn ($x, $k) => $k !== $yo && abs($x - $v) < 0.005);

        $dia1 = $l->min('fecha');
        $primero = $l->keys()->first(fn ($k) => $l[$k]->fecha->eq($dia1) && ! $esta($previos[$k], $saldos, $k)) ?? $l->keys()->first();
        $diaN = $l->max('fecha');
        $ultimo = $l->keys()->last(fn ($k) => $l[$k]->fecha->eq($diaN) && ! $esta($saldos[$k], $previos, $k)) ?? $l->keys()->last();

        return [$previos[$primero], $saldos[$ultimo]];
    }

    // ===== Marcadores (catálogo general) =====

    public function guardarMarcador(Request $request, ?Marcador $marcador = null): RedirectResponse
    {
        abort_if($this->empresas($request)->isEmpty(), 403);
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:60', Rule::unique('marcadores', 'nombre')->whereNull('deleted_at')->ignore($marcador?->id)],
            'color' => ['required', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], ['nombre.unique' => 'Ya existe un marcador con ese nombre.', 'nombre.required' => 'Escribe el nombre del marcador.']);
        $data['nombre'] = trim(preg_replace('/\s+/', ' ', $data['nombre']));
        $yo = $request->user()->id;
        if ($marcador) {
            $antes = $marcador->nombre;
            $marcador->update([...$data, 'updated_by' => $yo]);
            SysLog::registrar('conciliacion', $marcador, 'Marcador modificado', $antes !== $marcador->nombre ? "{$antes} → {$marcador->nombre}" : 'Color');
        } else {
            $marcador = Marcador::create([...$data, 'orden' => (int) Marcador::max('orden') + 1, 'created_by' => $yo, 'updated_by' => $yo]);
            SysLog::registrar('conciliacion', $marcador, 'Alta de marcador', $marcador->nombre);
        }

        return back()->with('success', "Marcador {$marcador->nombre} guardado.");
    }

    public function eliminarMarcador(Request $request, Marcador $marcador): RedirectResponse
    {
        abort_if($this->empresas($request)->isEmpty(), 403);
        $n = MovimientoBancario::where('marcador_id', $marcador->id)->count();
        $marcador->delete();
        MovimientoBancario::where('marcador_id', $marcador->id)->update(['marcador_id' => null]);
        SysLog::registrar('conciliacion', $marcador, 'Marcador eliminado', "{$marcador->nombre}: {$n} movimiento(s) quedaron sin marcador");

        return back()->with('success', "Marcador {$marcador->nombre} eliminado.".($n ? " {$n} movimiento(s) quedaron sin marcador." : ''));
    }

    // ===== Apoyo =====

    /** Empresas en las que el usuario tiene el permiso «conciliar», con sus cuentas bancarias. */
    private function empresas(Request $request): Collection
    {
        $u = $request->user();

        return $u->empresasDisponibles()->filter(fn (Empresa $e) => $u->puedeEn($e, 'conciliar'))->load('cuentas')->values();
    }

    /** Cuenta bancaria de una empresa en la que el usuario puede conciliar. */
    private function cuenta(Request $request, int $id): CuentaBancaria
    {
        $cuenta = CuentaBancaria::withTrashed()->with('empresa')->find($id);
        abort_unless($cuenta && $cuenta->empresa && $request->user()->puedeEn($cuenta->empresa, 'conciliar'), 403, 'No tienes permiso de conciliación en esa cuenta.');

        return $cuenta;
    }

    private function leer(string $token, ?string $nombre = null): array
    {
        try {
            return LectorEstadoCuenta::leer(Storage::disk('local')->path("estados/tmp/$token"), pathinfo($token, PATHINFO_EXTENSION), $nombre);
        } catch (RuntimeException $e) {
            throw ValidationException::withMessages(['archivo' => $e->getMessage()]);
        }
    }

    /** «a-12», «A 12» o «A12» de un giro de la empresa → el folio con que se emitió la nota («A-0012»). Otro texto queda igual. */
    private function folioNota(int $empresaId, string $folio): string
    {
        if (! preg_match('/^([A-ZÑ]+)[-\s]?0*(\d+)$/u', $folio, $m)) {
            return $folio;
        }
        $giro = Giro::where('empresa_id', $empresaId)->where('serie', $m[1])->first();

        return $giro ? $giro->folio((int) $m[2]) : $folio;
    }

    /**
     * Notas de venta de la empresa con esos folios (para reconocerlas en la hoja).
     *
     * @return array<string, array>
     */
    private function notas(int $empresaId, Collection $folios): array
    {
        $folios = $folios->filter()->unique()->values();

        return $folios->isEmpty() ? [] : NotaVenta::where('empresa_id', $empresaId)->whereIn('folio', $folios->all())->get(['folio', 'cliente_nombre', 'total', 'estado', 'fecha'])
            ->mapWithKeys(fn (NotaVenta $n) => [$n->folio => ['cliente' => $n->cliente_nombre, 'total' => $n->total, 'estado' => $n->estado, 'fecha' => $n->fecha->format('Y-m-d')]])->all();
    }

    private function fila(MovimientoBancario $m, ?array $notas = null): array
    {
        $notas ??= $this->notas($m->empresa_id, collect([$m->folio]));
        $dif = $m->relationLoaded('diferencias') ? $m->diferencias->where('estado', 'pendiente') : collect();

        return [
            'id' => $m->id, 'fecha' => $m->fecha->format('Y-m-d'), 'movimiento' => $m->movimiento, 'concepto' => $m->concepto, 'referencia' => $m->referencia,
            'deposito' => (float) $m->deposito, 'retiro' => (float) $m->retiro, 'saldo' => $m->saldo !== null ? (float) $m->saldo : null,
            'folio' => $m->folio, 'factura' => $m->factura, 'marcador_id' => $m->marcador_id, 'observacion' => $m->observacion, 'estado' => $m->estado,
            'nota' => $m->folio ? ($notas[$m->folio] ?? null) : null,
            'autorizado_por' => $m->autorizador?->name, 'autorizado' => $m->autorizado_at?->format('Y-m-d H:i'),
            'creado' => $m->created_at?->format('Y-m-d H:i'), 'modificado_por' => $m->editor?->name, 'modificado' => $m->updated_by ? $m->updated_at?->format('Y-m-d H:i') : null,
            'diferencias' => $dif->map(fn (DiferenciaMovimiento $d) => [
                'id' => $d->id, 'archivo' => $d->importacion?->archivo, 'fecha' => $d->created_at->format('Y-m-d H:i'),
                'campos' => collect($d->campos)->map(fn ($c) => ['campo' => $c, 'nombre' => MovimientoBancario::DATOS_BANCO[$c] ?? $c, 'registrado' => $m->$c, 'archivo' => $d->datos[$c] ?? null])->values(),
            ])->values(),
        ];
    }

    /**
     * Clasifica los movimientos del archivo contra lo registrado en la cuenta (por llave):
     * nuevo · repetido (mismos datos, o diferencia ya reportada antes) · diferencia (mismo movimiento, datos distintos) · error.
     */
    private function clasificar(CuentaBancaria $cuenta, array $movs): Collection
    {
        $existentes = MovimientoBancario::where('cuenta_bancaria_id', $cuenta->id)->whereIn('llave', collect($movs)->pluck('llave')->filter())->get()->keyBy('llave');
        $reportadas = DiferenciaMovimiento::whereIn('movimiento_bancario_id', $existentes->pluck('id'))->get(['movimiento_bancario_id', 'huella'])
            ->map(fn ($d) => $d->movimiento_bancario_id.'|'.$d->huella)->flip();

        return collect($movs)->map(function ($m) use ($existentes, $reportadas) {
            if ($m['error']) {
                return [...$m, 'situacion' => 'error'];
            }
            $e = $existentes[$m['llave']] ?? null;
            if (! $e) {
                return [...$m, 'situacion' => 'nuevo'];
            }
            $campos = $e->huella === $m['huella'] ? [] : $this->distintos($e, $m);
            if (! $campos || isset($reportadas[$e->id.'|'.$m['huella']])) {
                return [...$m, 'situacion' => 'repetido', 'existente' => $e->id];
            }

            return [...$m, 'situacion' => 'diferencia', 'existente' => $e->id, 'campos' => $campos,
                'detalle' => collect($campos)->map(fn ($c) => ucfirst(MovimientoBancario::DATOS_BANCO[$c]).': registrado «'.($e->$c ?? '—').'», archivo «'.($m[$c] ?? '—').'»')->implode(' · ')];
        });
    }

    /** Datos del banco que no coinciden (un dato que uno de los dos no trae no cuenta como diferencia). */
    private function distintos(MovimientoBancario $e, array $m): array
    {
        $dif = [];
        foreach (array_keys(MovimientoBancario::DATOS_BANCO) as $c) {
            $a = $e->$c;
            $b = $m[$c];
            if (in_array($c, ['deposito', 'retiro', 'saldo'], true)) {
                $distinto = $a !== null && $b !== null && abs((float) $a - (float) $b) > 0.005;
            } else {
                $distinto = filled($a) && filled($b) && LectorEstadoCuenta::normal((string) $a) !== LectorEstadoCuenta::normal((string) $b);
            }
            if ($distinto) {
                $dif[] = $c;
            }
        }

        return $dif;
    }

    /** «Marcador: — → Clip · Estado: Pendiente → Autorizado» */
    private function cambios(array $antes, MovimientoBancario $m): string
    {
        $nombres = ['folio' => 'Folio', 'factura' => 'Factura', 'marcador_id' => 'Marcador', 'observacion' => 'Observación', 'estado' => 'Estado'];
        $texto = fn ($k, $v) => match ($k) {
            'marcador_id' => $v ? Marcador::withTrashed()->find($v)?->nombre : null,
            'estado' => MovimientoBancario::ESTADOS[$v] ?? $v,
            'observacion' => $v !== null ? '«'.mb_strimwidth(preg_replace('/\s+/', ' ', (string) $v), 0, 90, '…').'»' : null,
            default => $v,
        } ?? '—';

        return collect($nombres)->filter(fn ($n, $k) => (string) $antes[$k] !== (string) $m->$k)
            ->map(fn ($n, $k) => "$n: {$texto($k, $antes[$k])} → {$texto($k, $m->$k)}")->implode(' · ');
    }

    /** Autorizar movimientos: administrador o súper usuario. */
    private function puedeAutorizar(Request $request): bool
    {
        return $request->user()->esSuper() || $request->user()->esAdmin();
    }

    /** Sumas por marcador (incluye «Sin marcador»). */
    private function sumas(Collection $movs): array
    {
        $marcadores = Marcador::orderBy('orden')->orderBy('id')->get();
        $fila = fn ($nombre, $color, $grupo) => ['nombre' => $nombre, 'color' => $color, 'n' => $grupo->count(),
            'depositos' => $grupo->sum('deposito'), 'retiros' => $grupo->sum('retiro'), 'neto' => $grupo->sum('deposito') - $grupo->sum('retiro')];

        return [
            ...$marcadores->map(fn ($mk) => $fila($mk->nombre, $mk->color, $movs->where('marcador_id', $mk->id)))->all(),
            $fila('Sin marcador', '#94a3b8', $movs->whereNull('marcador_id')),
        ];
    }
}
