<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\Serie;
use App\Models\SysLog;
use App\Support\CatalogosSat;
use App\Support\Comprobante;
use App\Support\Facturador;
use App\Support\Sat;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Prefacturas: borradores de CFDI 4.0 de ingreso de la empresa de trabajo, para revisar antes de timbrar.
 * Llevan receptor, método y forma de pago, conceptos con claves del SAT e impuestos por concepto (IVA y retenciones),
 * y pueden incluir notas de venta. Estados: borrador → lista para timbrar; o descartada (con motivo).
 * El capturista solo ve las suyas.
 */
class PrefacturaController extends Controller
{
    public function index(Request $request): Response
    {
        $empresa = $this->empresa($request);
        $prefacturas = $this->consulta($request, $empresa)->with(['conceptos.notaVenta:id,folio', 'cfdi:id,serie,folio,uuid,estado,prueba', 'creador:id,name', 'editor:id,name', 'revisor:id,name', 'descartador:id,name'])
            ->latest('fecha')->latest('id')->get();

        return Inertia::render('Prefacturas/Index', [
            'empresa' => ['id' => $empresa->id, 'nombre_corto' => $empresa->nombre_corto],
            'prefacturas' => $prefacturas->map(fn (Prefactura $p) => $this->fila($p)),
            'soloPropias' => ! $this->esAdministrador($request),
            'haySerie' => $this->series($empresa)->isNotEmpty(),
            'puedeFacturar' => $request->user()->puedeEn($empresa, 'facturar'),
        ]);
    }

    /** Datos para capturar una prefactura en el modal de la lista (JSON). Abierta directo en el navegador, regresa a la lista. */
    /** Captura en su propia pantalla (Prefacturas/Form); con Accept JSON devuelve solo los datos. */
    public function create(Request $request): array|Response|RedirectResponse
    {
        $empresa = $this->empresa($request);

        return $this->pantalla($request, Comprobante::formulario($empresa, null, false));
    }

    public function edit(Request $request, Prefactura $prefactura): array|Response|RedirectResponse
    {
        $empresa = $this->acceso($request, $prefactura);
        if (! $prefactura->editable()) {
            abort_if($request->expectsJson(), 422, "La prefactura {$prefactura->folio} no es un borrador: regrésala a borrador para editarla.");

            return redirect('/prefacturas')->with('error', "La prefactura {$prefactura->folio} no es un borrador: regrésala a borrador para editarla.");
        }

        return $this->pantalla($request, Comprobante::formulario($empresa, $prefactura, false));
    }

    /** Nueva prefactura con los datos de otra (sin las notas de venta, que solo pueden estar en una). */
    public function duplicar(Request $request, Prefactura $prefactura): array|Response
    {
        $empresa = $this->acceso($request, $prefactura);

        return $this->pantalla($request, Comprobante::formulario($empresa, $prefactura, true));
    }

    private function pantalla(Request $request, array $datos): array|Response
    {
        return $request->expectsJson() && ! $request->header('X-Inertia') ? $datos : Inertia::render('Prefacturas/Form', $datos);
    }

    public function store(Request $request): RedirectResponse
    {
        $empresa = $this->empresa($request);
        $d = Comprobante::validar($request, $empresa);

        $p = DB::transaction(function () use ($request, $empresa, $d) {
            $serie = Serie::where('empresa_id', $empresa->id)->where('tipo', 'prefactura')->lockForUpdate()->findOrFail($d['serie_id']);
            $numero = $serie->folio_siguiente;
            while (Prefactura::where('empresa_id', $empresa->id)->where('folio', $this->folio($serie, $numero))->exists()) {
                $numero++;
            }
            $serie->update(['folio_siguiente' => $numero + 1]);
            $p = Prefactura::create([...$d['encabezado'], 'empresa_id' => $empresa->id, 'serie_id' => $serie->id, 'serie' => $serie->serie, 'numero' => $numero,
                'folio' => $this->folio($serie, $numero), 'estado' => 'borrador', 'created_by' => $request->user()->id, 'updated_by' => $request->user()->id]);
            $this->guardarConceptos($p, $d['conceptos']);
            SysLog::registrar('prefacturas', $p, 'Alta de prefactura', "{$p->folio} · {$p->receptor_nombre} · $".number_format($p->total, 2));
            $this->marcarLista($request, $p, $request->boolean('lista'));

            return $p;
        });

        return redirect('/prefacturas')->with('success', "Prefactura {$p->folio} guardada".($p->estado === 'lista' ? ' y lista para timbrar.' : ' como borrador.'))->with('prefactura', $p->id);
    }

    public function update(Request $request, Prefactura $prefactura): RedirectResponse
    {
        $empresa = $this->acceso($request, $prefactura);
        abort_unless($prefactura->editable(), 422, 'Solo se editan las prefacturas en borrador.');
        $d = Comprobante::validar($request, $empresa, $prefactura);

        DB::transaction(function () use ($request, $prefactura, $d) {
            $antes = $prefactura->total;
            $prefactura->update([...$d['encabezado'], 'updated_by' => $request->user()->id]);
            $prefactura->conceptos()->delete();
            $this->guardarConceptos($prefactura, $d['conceptos']);
            $prefactura->refresh();
            SysLog::registrar('prefacturas', $prefactura, 'Prefactura modificada', $prefactura->folio.' · '.count($d['conceptos']).' concepto(s)'
                .(abs($antes - $prefactura->total) > 0.004 ? ' · Total: $'.number_format($antes, 2).' → $'.number_format($prefactura->total, 2) : ''));
            $this->marcarLista($request, $prefactura, $request->boolean('lista'));
        });

        return redirect('/prefacturas')->with('success', "Prefactura {$prefactura->folio} actualizada".($prefactura->estado === 'lista' ? ' y lista para timbrar.' : '.'));
    }

    /** Marcar como lista para timbrar o regresarla a borrador para corregirla. */
    public function estado(Request $request, Prefactura $prefactura): RedirectResponse
    {
        $this->acceso($request, $prefactura);
        $accion = $request->validate(['accion' => ['required', Rule::in(['lista', 'borrador'])]])['accion'];
        abort_if(in_array($prefactura->estado, ['descartada', 'timbrada'], true), 422, 'La prefactura está '.($prefactura->estado === 'timbrada' ? 'timbrada.' : 'descartada.'));
        if ($accion === 'lista') {
            abort_unless($prefactura->editable(), 422, 'La prefactura ya está lista para timbrar.');
            $this->marcarLista($request, $prefactura, true);
        } else {
            abort_unless($prefactura->estado === 'lista', 422, 'La prefactura ya es un borrador.');
            $prefactura->update(['estado' => 'borrador', 'revisada_por' => null, 'revisada_at' => null, 'updated_by' => $request->user()->id]);
            SysLog::registrar('prefacturas', $prefactura, 'Regresó a borrador', $prefactura->folio);
        }

        return back()->with('success', $accion === 'lista' ? "Prefactura {$prefactura->folio} lista para timbrar." : "Prefactura {$prefactura->folio} regresó a borrador para corregirla.");
    }

    /** Timbra una prefactura lista: se emite el CFDI con la serie de facturas (o la de público en general). Requiere permiso «facturar». */
    public function timbrar(Request $request, Prefactura $prefactura, Facturador $facturador): RedirectResponse
    {
        $empresa = $this->acceso($request, $prefactura);
        abort_unless($request->user()->puedeEn($empresa, 'facturar'), 403, 'No tienes permiso para facturar en esta empresa.');
        if ($prefactura->estado !== 'lista') {
            return back()->with('error', "La prefactura {$prefactura->folio} debe estar lista para timbrar (revisada).");
        }
        if (! $empresa->codigo_postal || ! $empresa->regimen_fiscal) {
            return back()->with('error', 'A la empresa le falta código postal o régimen fiscal: complétalo en Empresas antes de timbrar.');
        }
        $publico = $prefactura->receptor_rfc === Sat::RFC_PUBLICO;
        $serie = $request->integer('serie_id')
            ? Comprobante::series($empresa, ['factura', 'publico'])->firstWhere('id', $request->integer('serie_id'))
            : (Comprobante::series($empresa, [$publico ? 'publico' : 'factura'])->first() ?? Comprobante::series($empresa, ['factura'])->first());
        if (! $serie) {
            return back()->with('error', 'La empresa no tiene una serie de facturas activa (Empresas › Series).');
        }
        $prefactura->load('conceptos');
        $facturadas = NotaVenta::whereIn('id', $prefactura->conceptos->pluck('nota_venta_id')->filter())->whereNotNull('cfdi_emitido_id')->pluck('folio');
        if ($facturadas->isNotEmpty()) {
            return back()->with('error', 'Estas notas de la prefactura ya se facturaron en otro CFDI: '.$facturadas->implode(', ').'. Regrésala a borrador y quítalas.');
        }
        $num = fn ($v) => $v === null ? null : (float) $v;
        $conceptos = $prefactura->conceptos->map(fn ($c) => [
            ...$c->only(['articulo_id', 'nota_venta_id', 'clave_prod_serv', 'no_identificacion', 'clave_unidad', 'unidad', 'descripcion', 'objeto_imp', 'iva']),
            'cantidad' => (float) $c->cantidad, 'valor_unitario' => (float) $c->valor_unitario, 'importe' => (float) $c->importe, 'descuento' => (float) $c->descuento,
            'iva_importe' => (float) $c->iva_importe, 'ret_isr_tasa' => $num($c->ret_isr_tasa), 'ret_isr' => (float) $c->ret_isr, 'ret_iva_tasa' => $num($c->ret_iva_tasa), 'ret_iva' => (float) $c->ret_iva,
        ])->all();
        $enc = $prefactura->only(['cliente_id', 'receptor_rfc', 'receptor_nombre', 'receptor_cp', 'receptor_regimen', 'uso_cfdi', 'periodicidad', 'meses', 'anio', 'metodo_pago', 'forma_pago',
            'moneda', 'tipo_cambio', 'condiciones', 'observaciones', 'subtotal', 'descuento', 'iva_16', 'iva_8', 'base_iva_0', 'base_exenta', 'ret_isr', 'ret_iva', 'total']);
        $cfdi = $facturador->emitir($empresa, $request->user()->id, $enc, $conceptos, $serie->id, 'prefactura', $prefactura);

        return back()->with('success', "Prefactura {$prefactura->folio} timbrada como {$cfdi->serieFolio()}".($cfdi->prueba ? ' (modo de pruebas, sin validez fiscal).' : '.'))
            ->with('factura', FacturarController::resumen($cfdi));
    }

    public function descartar(Request $request, Prefactura $prefactura): RedirectResponse
    {
        $this->acceso($request, $prefactura);
        abort_if(in_array($prefactura->estado, ['descartada', 'timbrada'], true), 422, $prefactura->estado === 'timbrada' ? 'La prefactura ya se timbró: cancela el CFDI en el Registro.' : 'La prefactura ya está descartada.');
        $motivo = $request->validate(['motivo' => ['required', 'string', 'min:5', 'max:255']], ['motivo.required' => 'Escribe por qué se descarta.', 'motivo.min' => 'Describe un poco más el motivo.'])['motivo'];
        $prefactura->update(['estado' => 'descartada', 'motivo_descarte' => trim($motivo), 'descartada_por' => $request->user()->id, 'descartada_at' => now(), 'updated_by' => $request->user()->id]);
        SysLog::registrar('prefacturas', $prefactura, 'Prefactura descartada', "{$prefactura->folio} · {$prefactura->motivo_descarte}");

        return back()->with('success', "Prefactura {$prefactura->folio} descartada. Sus notas de venta quedan libres para otra prefactura.");
    }

    public function pdf(Request $request, Prefactura $prefactura): HttpResponse
    {
        $empresa = $this->acceso($request, $prefactura);
        $prefactura->load('conceptos');
        $disco = Storage::disk('public');
        $logo = $empresa->logo && $disco->exists($empresa->logo) ? 'data:'.$disco->mimeType($empresa->logo).';base64,'.base64_encode($disco->get($empresa->logo)) : null;
        $pdf = Pdf::loadView('formatos.prefactura', [
            'p' => $prefactura, 'empresa' => $empresa, 'logo' => $logo,
            'regimenEmisor' => $empresa->regimen_fiscal ? $empresa->regimen_fiscal.' · '.(Sat::REGIMENES[$empresa->regimen_fiscal][0] ?? '') : '—',
            'regimenReceptor' => $prefactura->receptor_regimen.' · '.(Sat::REGIMENES[$prefactura->receptor_regimen][0] ?? ''),
            'uso' => $prefactura->uso_cfdi.' · '.(Sat::USOS_CFDI[$prefactura->uso_cfdi][0] ?? ''),
            'metodo' => $prefactura->metodo_pago.' · '.(CatalogosSat::METODOS_PAGO[$prefactura->metodo_pago] ?? ''),
            'forma' => $prefactura->forma_pago.' · '.(Sat::FORMAS_PAGO[$prefactura->forma_pago] ?? ''),
            'objetos' => CatalogosSat::OBJETOS_IMPUESTO,
            'global' => $prefactura->periodicidad ? 'Periodicidad '.(CatalogosSat::PERIODICIDADES[$prefactura->periodicidad] ?? $prefactura->periodicidad)
                .' · '.(CatalogosSat::MESES[$prefactura->meses] ?? $prefactura->meses).' '.$prefactura->anio : null,
        ])->setPaper('letter');
        $archivo = "Prefactura {$prefactura->folio} - ".str_replace(['/', '\\'], '-', $prefactura->receptor_nombre).'.pdf';

        return $request->boolean('descargar') ? $pdf->download($archivo) : $pdf->stream($archivo);
    }

    public function historial(Request $request, Prefactura $prefactura): array
    {
        $this->acceso($request, $prefactura);

        return [
            'historial' => SysLog::with('usuario:id,name')->where('tabla', 'prefacturas')->where('registro_id', $prefactura->id)->latest('id')->limit(80)->get()
                ->map(fn ($l) => ['id' => $l->id, 'accion' => $l->accion, 'detalle' => $l->detalle, 'usuario' => $l->usuario?->name, 'fecha' => $l->created_at->format('Y-m-d H:i:s'), 'ip' => $l->ip]),
        ];
    }

    public function buscarProducto(Request $request): array
    {
        $this->empresa($request);

        return ['resultados' => CatalogosSat::buscarProductos((string) $request->query('q'))];
    }

    // ===== Apoyo =====

    private function empresa(Request $request): Empresa
    {
        $empresa = $request->user()->empresaDeTrabajo();
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'prefacturas'), 403, 'No tienes permiso de prefacturas en la empresa seleccionada.');

        return $empresa;
    }

    private function acceso(Request $request, Prefactura $p): Empresa
    {
        $empresa = $p->empresa;
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'prefacturas'), 403, 'No tienes permiso de prefacturas en esa empresa.');
        abort_unless($this->esAdministrador($request) || $p->created_by === $request->user()->id, 403, 'Solo puedes consultar las prefacturas que tú elaboraste.');

        return $empresa;
    }

    private function consulta(Request $request, Empresa $empresa)
    {
        return Prefactura::where('empresa_id', $empresa->id)->when(! $this->esAdministrador($request), fn ($q) => $q->where('created_by', $request->user()->id));
    }

    private function esAdministrador(Request $request): bool
    {
        return $request->user()->esSuper() || $request->user()->esAdmin();
    }

    private function series(Empresa $empresa)
    {
        return Serie::where('empresa_id', $empresa->id)->where('tipo', 'prefactura')->where('activo', true)->orderByDesc('predeterminada')->orderBy('serie')->get();
    }

    private function folio(Serie $s, int $n): string
    {
        return $s->serie.'-'.str_pad((string) $n, $s->digitos, '0', STR_PAD_LEFT);
    }

    private function marcarLista(Request $request, Prefactura $p, bool $lista): void
    {
        if (! $lista) {
            return;
        }
        $p->update(['estado' => 'lista', 'revisada_por' => $request->user()->id, 'revisada_at' => now()]);
        SysLog::registrar('prefacturas', $p, 'Lista para timbrar', "{$p->folio} · revisó {$request->user()->name}");
    }

    private function guardarConceptos(Prefactura $p, array $conceptos): void
    {
        foreach (array_values($conceptos) as $i => $c) {
            $p->conceptos()->create([...$c, 'orden' => $i + 1]);
        }
    }

    private function fila(Prefactura $p): array
    {
        return [
            'id' => $p->id, 'folio' => $p->folio, 'fecha' => $p->fecha->format('Y-m-d'), 'receptor' => $p->receptor_nombre, 'rfc' => $p->receptor_rfc,
            'metodo_pago' => $p->metodo_pago, 'forma_pago' => $p->forma_pago, 'forma_txt' => Sat::FORMAS_PAGO[$p->forma_pago] ?? $p->forma_pago,
            'uso_cfdi' => $p->uso_cfdi, 'moneda' => $p->moneda, 'subtotal' => $p->subtotal, 'iva' => $p->iva_16 + $p->iva_8, 'retenciones' => $p->ret_isr + $p->ret_iva,
            'total' => $p->total, 'n_conceptos' => $p->conceptos->count(),
            'notas' => $p->conceptos->pluck('notaVenta.folio')->filter()->unique()->values(),
            'cfdi' => $p->cfdi ? ['id' => $p->cfdi->id, 'folio' => $p->cfdi->serieFolio(), 'estado' => $p->cfdi->estado, 'prueba' => $p->cfdi->prueba] : null,
            'observaciones' => $p->observaciones, 'estado' => $p->estado, 'estado_txt' => Prefactura::ESTADOS[$p->estado] ?? $p->estado, 'editable' => $p->editable(),
            'revisada_por' => $p->revisor?->name, 'revisada_at' => $p->revisada_at?->format('Y-m-d H:i'),
            'motivo_descarte' => $p->motivo_descarte, 'descartada_por' => $p->descartador?->name, 'descartada_at' => $p->descartada_at?->format('Y-m-d H:i'),
            'creado' => $p->created_at?->format('Y-m-d H:i:s'), 'creado_por' => $p->creador?->name,
            'modificado' => $p->updated_by ? $p->updated_at?->format('Y-m-d H:i:s') : null, 'modificado_por' => $p->editor?->name,
        ];
    }
}
