<?php

namespace App\Http\Controllers;

use App\Models\Articulo;
use App\Models\Cliente;
use App\Models\ConceptoPrefactura;
use App\Models\Empresa;
use App\Models\Giro;
use App\Models\MovimientoBancario;
use App\Models\NotaVenta;
use App\Models\SysLog;
use App\Support\Sat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Notas de venta de la empresa de trabajo: folio consecutivo por giro, conceptos, cliente del catálogo o público en general,
 * PDF con el formato del giro y estado de cobro según la conciliación bancaria (movimientos con ese folio).
 * El capturista solo ve y edita sus propias notas; cancelar es del administrador o el súper usuario.
 */
class NotaVentaController extends Controller
{
    public function index(Request $request): Response
    {
        $empresa = $this->empresa($request);
        $notas = $this->consulta($request, $empresa)->with(['giro:id,nombre,color', 'conceptos', 'cfdi:id,serie,folio,uuid,estado,prueba', 'creador:id,name', 'editor:id,name', 'canceladaPor:id,name'])
            ->latest('fecha')->latest('id')->get();
        $cobros = $this->cobros($empresa, $notas->pluck('folio'));
        // Prefactura vigente (borrador o lista) en la que está cada nota
        $prefacturas = ConceptoPrefactura::query()->join('prefacturas as p', 'p.id', '=', 'conceptos_prefactura.prefactura_id')
            ->whereIn('conceptos_prefactura.nota_venta_id', $notas->pluck('id'))->where('p.estado', '!=', 'descartada')
            ->get(['conceptos_prefactura.nota_venta_id', 'p.folio', 'p.estado'])->keyBy('nota_venta_id');

        return Inertia::render('Notas/Index', [
            'empresa' => ['id' => $empresa->id, 'nombre_corto' => $empresa->nombre_corto],
            'notas' => $notas->map(fn (NotaVenta $n) => $this->fila($request, $n, $cobros[$n->folio] ?? null, $prefacturas[$n->id] ?? null)),
            'giros' => $empresa->giros()->orderBy('orden')->orderBy('id')->get()
                ->map(fn (Giro $g) => ['id' => $g->id, 'nombre' => $g->nombre, 'serie' => $g->serie, 'color' => $g->color, 'siguiente' => $g->siguiente()]),
            'clientes' => Cliente::where('activo', true)->orderBy('razon_social')->get(['id', 'rfc', 'razon_social', 'nombre_comercial']),
            // Artículos activos para llenar los conceptos (precio con IVA, que es lo que paga el cliente)
            'articulos' => Articulo::where('empresa_id', $empresa->id)->where('activo', true)->orderBy('descripcion')->get()
                ->map(fn (Articulo $a) => ['id' => $a->id, 'codigo' => $a->codigo, 'descripcion' => $a->descripcion, 'precio' => $a->precioConIva(), 'unidad' => $a->unidad, 'giro_id' => $a->giro_id, 'tipo' => $a->tipo]),
            'puedeArticulos' => $request->user()->puedeEn($empresa, 'articulos'),
            'formasPago' => collect(Sat::FORMAS_PAGO)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "$c · $n"])->values(),
            'puedeCancelar' => $this->esAdministrador($request),
            'soloPropias' => ! $this->esAdministrador($request),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $datos = $this->validar($request, $empresa);

        $nota = DB::transaction(function () use ($request, $empresa, $datos) {
            // El giro se bloquea para que dos personas no tomen el mismo folio
            $giro = Giro::where('empresa_id', $empresa->id)->lockForUpdate()->findOrFail($datos['giro_id']);
            $numero = $giro->folio_siguiente;
            while (NotaVenta::where('empresa_id', $empresa->id)->where('folio', $giro->folio($numero))->exists()) {
                $numero++; // por si el consecutivo se ajustó hacia atrás en la configuración
            }
            $giro->update(['folio_siguiente' => $numero + 1]);
            $giro->setRelation('empresa', $empresa);

            $nota = NotaVenta::create([
                ...$this->encabezado($datos),
                'empresa_id' => $empresa->id, 'giro_id' => $giro->id, 'serie' => $giro->serie, 'numero' => $numero, 'folio' => $giro->folio($numero),
                'formato' => $this->fotoFormato($giro), 'estado' => 'vigente', 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id,
            ]);
            $this->guardarConceptos($nota, $datos['conceptos']);
            SysLog::registrar('notas', $nota, 'Alta de nota de venta', "{$nota->folio} · {$nota->cliente_nombre} · $".number_format($nota->total, 2));

            return $nota;
        });

        return back()->with('success', "Nota {$nota->folio} emitida.")->with('nota', $nota->id);
    }

    public function update(Request $request, NotaVenta $nota): RedirectResponse
    {
        $empresa = $this->acceso($request, $nota);
        abort_unless($nota->vigente(), 422, 'Una nota cancelada ya no se puede modificar.');
        $datos = $this->validar($request, $empresa, $nota);

        DB::transaction(function () use ($request, $nota, $datos) {
            $antes = ['cliente' => $nota->cliente_nombre, 'total' => $nota->total, 'fecha' => $nota->fecha->format('d/m/Y'), 'forma' => $nota->forma_pago];
            $nota->update([...$this->encabezado($datos), 'updated_by' => $request->user()->id]);
            $nota->conceptos()->delete();
            $this->guardarConceptos($nota, $datos['conceptos']);
            $nota->refresh();
            $cambios = collect([
                $antes['cliente'] !== $nota->cliente_nombre ? "Cliente: {$antes['cliente']} → {$nota->cliente_nombre}" : null,
                abs($antes['total'] - $nota->total) > 0.004 ? 'Total: $'.number_format($antes['total'], 2).' → $'.number_format($nota->total, 2) : null,
                $antes['fecha'] !== $nota->fecha->format('d/m/Y') ? "Fecha: {$antes['fecha']} → {$nota->fecha->format('d/m/Y')}" : null,
                $antes['forma'] !== $nota->forma_pago ? "Forma de pago: {$antes['forma']} → {$nota->forma_pago}" : null,
            ])->filter()->implode(' · ');
            SysLog::registrar('notas', $nota, 'Nota de venta modificada', $nota->folio.($cambios ? " · $cambios" : ' · conceptos u observaciones'));
        });

        return back()->with('success', "Nota {$nota->folio} actualizada.");
    }

    /** Observaciones internas: se guardan solas mientras se escriben, incluso en notas canceladas. */
    public function observaciones(Request $request, NotaVenta $nota): array
    {
        $this->acceso($request, $nota);
        $data = $request->validate(['observaciones' => ['nullable', 'string', 'max:2000']]);
        $texto = trim((string) ($data['observaciones'] ?? '')) ?: null;
        if ($texto !== $nota->observaciones) {
            $nota->update(['observaciones' => $texto, 'updated_by' => $request->user()->id]);
            SysLog::registrar('notas', $nota, 'Observaciones', $nota->folio.' · '.($texto ? mb_strimwidth($texto, 0, 120, '…') : 'se borraron'));
        }

        return ['observaciones' => $nota->observaciones, 'modificado' => $nota->updated_at->format('Y-m-d H:i:s'), 'modificado_por' => $request->user()->name];
    }

    public function cancelar(Request $request, NotaVenta $nota): RedirectResponse
    {
        $this->acceso($request, $nota);
        abort_unless($this->esAdministrador($request), 403, 'Solo el administrador o el súper usuario cancelan notas.');
        abort_unless($nota->vigente(), 422, 'La nota ya está cancelada.');
        $pf = ConceptoPrefactura::where('nota_venta_id', $nota->id)->whereHas('prefactura', fn ($q) => $q->where('estado', '!=', 'descartada'))->with('prefactura:id,folio')->first();
        if ($pf) {
            throw ValidationException::withMessages(['motivo' => "La nota está en la prefactura {$pf->prefactura->folio}: descarta la prefactura o quítala de ahí antes de cancelar la nota."]);
        }
        $data = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:255']], ['motivo.required' => 'Escribe el motivo de la cancelación.', 'motivo.min' => 'Describe un poco más el motivo.']);

        $nota->update(['estado' => 'cancelada', 'motivo_cancelacion' => trim($data['motivo']), 'cancelada_por' => $request->user()->id, 'cancelada_at' => now(), 'updated_by' => $request->user()->id]);
        SysLog::registrar('notas', $nota, 'Nota de venta cancelada', "{$nota->folio} · {$nota->motivo_cancelacion}");

        return back()->with('success', "Nota {$nota->folio} cancelada. El folio no se vuelve a usar.");
    }

    /** PDF con el formato del giro tal como estaba al emitir la nota; con «descargar» se baja el archivo. */
    public function pdf(Request $request, NotaVenta $nota): HttpResponse
    {
        $this->acceso($request, $nota);
        $nota->load('conceptos');
        $f = $nota->formato;
        // Pago realizado: lo recibido al emitir o lo conciliado en el banco, lo que sea mayor
        $cobro = $this->cobros($nota->empresa, collect([$nota->folio]))[$nota->folio]['monto'] ?? 0;
        $pagado = $nota->vigente() ? min(max($nota->pago_recibido, $cobro), $nota->total) : 0;
        $pdf = Pdf::loadView('formatos.nota', [
            'f' => $f,
            'logo' => $this->imagenEmbebida($f['logo'] ?? null),
            'folio' => $nota->folio,
            'fecha' => $nota->fecha->locale('es')->isoFormat('D [de] MMMM [de] YYYY'),
            'conceptos' => $nota->conceptos->map(fn ($c) => ['cantidad' => $c->cantidad, 'descripcion' => $c->descripcion, 'precio' => $c->precio])->all(),
            'cliente' => ['nombre' => $nota->cliente_nombre, 'rfc' => $nota->cliente_rfc],
            'formaPago' => $nota->forma_pago.' · '.(Sat::FORMAS_PAGO[$nota->forma_pago] ?? ''),
            'condiciones' => $nota->condiciones === 'credito' ? 'Crédito' : 'Contado',
            'vencimiento' => ($nota->vencimiento ?? $nota->fecha)->locale('es')->isoFormat('D MMM YYYY'),
            'fechaCorta' => $nota->fecha->locale('es')->isoFormat('D MMM YYYY'),
            'fechaFactura' => $nota->fecha_factura?->locale('es')->isoFormat('D MMM YYYY'),
            'pagado' => $pagado,
            'observacionesCliente' => $nota->observaciones_cliente,
            'cancelada' => $nota->vigente() ? null : ['motivo' => $nota->motivo_cancelacion, 'fecha' => $nota->cancelada_at?->format('d/m/Y')],
            'pdf' => true,
            'preview' => false,
        ])->setPaper('letter');
        $archivo = "Nota {$nota->folio} - ".str_replace(['/', '\\'], '-', $f['nombre_comercial'] ?? '').'.pdf';

        return $request->boolean('descargar') ? $pdf->download($archivo) : $pdf->stream($archivo);
    }

    public function historial(Request $request, NotaVenta $nota): array
    {
        $this->acceso($request, $nota);

        return [
            'historial' => SysLog::with('usuario:id,name')->where('tabla', 'notas_venta')->where('registro_id', $nota->id)->latest('id')->limit(80)->get()
                ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip]),
        ];
    }

    // ===== Apoyo =====

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()->empresaDeTrabajo();
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'notas'), 403, 'No tienes permiso de notas de venta en la empresa seleccionada.');

        return $empresa;
    }

    /** La nota debe ser de una empresa en la que el usuario tiene el permiso; el capturista, además, solo las suyas. */
    private function acceso(Request $request, NotaVenta $nota): Empresa
    {
        $empresa = $nota->empresa;
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'notas'), 403, 'No tienes permiso de notas de venta en esa empresa.');
        abort_unless($this->esAdministrador($request) || $nota->created_by === $request->user()->id, 403, 'Solo puedes consultar las notas que tú emitiste.');

        return $empresa;
    }

    private function consulta(Request $request, Empresa $empresa)
    {
        return NotaVenta::where('empresa_id', $empresa->id)->when(! $this->esAdministrador($request), fn ($q) => $q->where('created_by', $request->user()->id));
    }

    private function esAdministrador(Request $request): bool
    {
        return $request->user()->esSuper() || $request->user()->esAdmin();
    }

    private function validar(Request $request, Empresa $empresa, ?NotaVenta $nota = null): array
    {
        $request->merge(['conceptos' => collect($request->input('conceptos', []))
            ->map(fn ($c) => ['articulo_id' => $c['articulo_id'] ?? null, 'cantidad' => $c['cantidad'] ?? null, 'descripcion' => trim(preg_replace('/\s+/', ' ', (string) ($c['descripcion'] ?? ''))), 'precio' => $c['precio'] ?? null])
            ->reject(fn ($c) => $c['descripcion'] === '' && ! (float) $c['precio'])->values()->all()]);

        return $request->validate([
            'giro_id' => [$nota ? 'nullable' : 'required', Rule::exists('giros', 'id')->where('empresa_id', $empresa->id)->whereNull('deleted_at')],
            'fecha' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString(), 'after:2000-01-01'],
            'cliente_id' => ['nullable', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'cliente_nombre' => ['nullable', 'string', 'max:255'],
            'forma_pago' => ['required', Rule::in(array_map('strval', array_keys(Sat::FORMAS_PAGO)))],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'observaciones_cliente' => ['nullable', 'string', 'max:500'],
            'fecha_factura' => ['nullable', 'date', 'after:2000-01-01'],
            'condiciones' => ['nullable', Rule::in(['contado', 'credito'])],
            'vencimiento' => ['nullable', 'required_if:condiciones,credito', 'date', 'after_or_equal:fecha'],
            'pago_recibido' => ['nullable', 'numeric', 'min:0'],
            'conceptos' => ['required', 'array', 'min:1', 'max:200'],
            'conceptos.*.articulo_id' => ['nullable', Rule::exists('articulos', 'id')->where('empresa_id', $empresa->id)],
            'conceptos.*.cantidad' => ['required', 'numeric', 'gt:0', 'max:999999'],
            'conceptos.*.descripcion' => ['required', 'string', 'max:500'],
            'conceptos.*.precio' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ], [
            'giro_id.required' => 'Elige el giro (serie) de la nota.',
            'conceptos.required' => 'Agrega al menos un concepto.',
            'conceptos.min' => 'Agrega al menos un concepto.',
            'conceptos.*.descripcion.required' => 'Escribe la descripción del concepto.',
            'conceptos.*.cantidad.gt' => 'La cantidad debe ser mayor a cero.',
            'fecha.before_or_equal' => 'La fecha no puede ser futura.',
            'vencimiento.required_if' => 'Con crédito indica la fecha de vencimiento.',
            'vencimiento.after_or_equal' => 'El vencimiento no puede ser anterior a la fecha de la nota.',
        ], ['conceptos.*.cantidad' => 'cantidad', 'conceptos.*.precio' => 'precio', 'conceptos.*.descripcion' => 'descripción']);
    }

    /** Cliente (foto al emitir), fecha, forma de pago, observaciones y total. */
    private function encabezado(array $d): array
    {
        $cliente = ! empty($d['cliente_id']) ? Cliente::find($d['cliente_id']) : null;
        $total = collect($d['conceptos'])->sum(fn ($c) => round((float) $c['cantidad'] * (float) $c['precio'], 2));

        return [
            'fecha' => $d['fecha'],
            'cliente_id' => $cliente?->id,
            'cliente_nombre' => $cliente?->razon_social ?? (trim((string) ($d['cliente_nombre'] ?? '')) ?: NotaVenta::PUBLICO),
            'cliente_rfc' => $cliente?->rfc,
            'forma_pago' => $d['forma_pago'],
            'observaciones' => trim((string) ($d['observaciones'] ?? '')) ?: null,
            'observaciones_cliente' => trim((string) ($d['observaciones_cliente'] ?? '')) ?: null,
            'fecha_factura' => $d['fecha_factura'] ?? null,
            'condiciones' => $d['condiciones'] ?? 'contado',
            'vencimiento' => ($d['condiciones'] ?? 'contado') === 'credito' ? $d['vencimiento'] : null,
            // De contado se paga completa al emitir; a crédito puede dejar un anticipo (nunca más que el total)
            'pago_recibido' => ($d['condiciones'] ?? 'contado') === 'contado' ? round($total, 2) : round(min((float) ($d['pago_recibido'] ?? 0), $total), 2),
            'total' => round($total, 2),
        ];
    }

    private function guardarConceptos(NotaVenta $nota, array $conceptos): void
    {
        foreach (array_values($conceptos) as $i => $c) {
            $nota->conceptos()->create([
                'orden' => $i + 1, 'articulo_id' => $c['articulo_id'] ?? null, 'cantidad' => round((float) $c['cantidad'], 3), 'descripcion' => $c['descripcion'],
                'precio' => round((float) $c['precio'], 2), 'importe' => round((float) $c['cantidad'] * (float) $c['precio'], 2),
            ]);
        }
    }

    /** Datos del giro al emitir; el logotipo se copia para que la nota lo conserve aunque después se cambie. */
    private function fotoFormato(Giro $giro): array
    {
        $f = $giro->datosFormato();
        $disco = Storage::disk('public');
        if ($f['logo'] && $disco->exists($f['logo'])) {
            $copia = 'notas/logos/'.sha1($disco->get($f['logo'])).'.'.pathinfo($f['logo'], PATHINFO_EXTENSION);
            if (! $disco->exists($copia)) {
                $disco->copy($f['logo'], $copia);
            }
            $f['logo'] = $copia;
        }

        return $f;
    }

    private function imagenEmbebida(?string $ruta): ?string
    {
        $disco = Storage::disk('public');

        return $ruta && $disco->exists($ruta) ? 'data:'.$disco->mimeType($ruta).';base64,'.base64_encode($disco->get($ruta)) : null;
    }

    /**
     * Cobro de cada nota según la conciliación: abonos de cualquier cuenta de la empresa cuyo folio es el de la nota.
     *
     * @return array<string, array{monto: float, fecha: string, cuenta: string, n: int}>
     */
    private function cobros(Empresa $empresa, Collection $folios): array
    {
        if ($folios->isEmpty()) {
            return [];
        }

        return MovimientoBancario::with('cuenta')->where('empresa_id', $empresa->id)->whereIn('folio', $folios->all())->where('deposito', '>', 0)
            ->orderBy('fecha')->get()->groupBy('folio')
            ->map(fn ($l) => ['monto' => round($l->sum('deposito'), 2), 'fecha' => $l->first()->fecha->format('Y-m-d'), 'cuenta' => $l->first()->cuenta?->etiqueta() ?? '', 'n' => $l->count()])
            ->all();
    }

    private function fila(Request $request, NotaVenta $n, ?array $cobro, $prefactura = null): array
    {
        $cobroEstado = match (true) {
            ! $n->vigente() => 'No aplica',
            ! $cobro => 'Por cobrar',
            abs($cobro['monto'] - $n->total) < 0.01 => 'Cobrada',
            $cobro['monto'] < $n->total => 'Cobro parcial',
            default => 'Cobro mayor',
        };

        return [
            'id' => $n->id, 'folio' => $n->folio, 'serie' => $n->serie, 'giro_id' => $n->giro_id, 'giro' => $n->giro?->nombre, 'color' => $n->giro?->color ?? '#6d5dfc',
            'fecha' => $n->fecha->format('Y-m-d'), 'cliente_id' => $n->cliente_id, 'cliente_nombre' => $n->cliente_nombre, 'cliente_rfc' => $n->cliente_rfc,
            'forma_pago' => $n->forma_pago, 'forma_nombre' => Sat::FORMAS_PAGO[$n->forma_pago] ?? $n->forma_pago, 'total' => $n->total,
            'observaciones' => $n->observaciones, 'estado' => $n->estado, 'estado_txt' => $n->vigente() ? 'Vigente' : 'Cancelada',
            'motivo_cancelacion' => $n->motivo_cancelacion, 'cancelada_por' => $n->canceladaPor?->name, 'cancelada_at' => $n->cancelada_at?->format('Y-m-d H:i'),
            'conceptos' => $n->conceptos->map(fn ($c) => ['articulo_id' => $c->articulo_id, 'cantidad' => $c->cantidad, 'descripcion' => $c->descripcion, 'precio' => $c->precio, 'importe' => $c->importe])->values(),
            'cobro' => $cobro, 'cobro_estado' => $cobroEstado,
            'fecha_factura' => $n->fecha_factura?->format('Y-m-d'), 'condiciones' => $n->condiciones, 'vencimiento' => $n->vencimiento?->format('Y-m-d'),
            'pago_recibido' => $n->pago_recibido, 'observaciones_cliente' => $n->observaciones_cliente,
            'saldo' => $n->vigente() ? round(max(0, $n->total - max($n->pago_recibido, $cobro['monto'] ?? 0)), 2) : 0,
            'facturacion' => ! $n->vigente() ? 'No aplica' : ($n->cfdi_emitido_id ? 'Facturada' : ($prefactura ? 'En prefactura' : 'Sin facturar')),
            'cfdi' => $n->cfdi_emitido_id && $n->cfdi ? ['folio' => $n->cfdi->serieFolio(), 'prueba' => $n->cfdi->prueba] : null,
            'prefactura' => $prefactura ? ['folio' => $prefactura->folio, 'estado' => $prefactura->estado] : null,
            'editable' => $n->vigente(),
            'creado' => $n->created_at?->format('Y-m-d H:i:s'), 'creado_por' => $n->creador?->name,
            'modificado' => $n->updated_by ? $n->updated_at?->format('Y-m-d H:i:s') : null, 'modificado_por' => $n->editor?->name,
        ];
    }
}
