<?php

namespace App\Support;

use App\Models\Articulo;
use App\Models\Cliente;
use App\Models\ConceptoPrefactura;
use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Models\Prefactura;
use App\Models\Serie;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Captura de un CFDI 4.0 de ingreso, compartida por Prefacturas y Facturar: datos del formulario y validación con las reglas del SAT
 * (uso CFDI según régimen, método y forma de pago, información global, notas de venta no repetidas) y cálculo de impuestos.
 */
class Comprobante
{
    /** @param  list<string>  $tipos */
    public static function series(Empresa $empresa, array $tipos = ['prefactura']): Collection
    {
        return Serie::where('empresa_id', $empresa->id)->whereIn('tipo', $tipos)->where('activo', true)->orderByDesc('predeterminada')->orderBy('serie')->get();
    }

    /**
     * Datos para capturar un comprobante (prefactura o factura).
     *
     * @param  list<string>  $tiposSerie
     */
    public static function formulario(Empresa $empresa, ?Prefactura $p, bool $duplicar, array $tiposSerie = ['prefactura']): array
    {
        $p?->load('conceptos');
        $usadas = ConceptoPrefactura::whereNotNull('nota_venta_id')->whereHas('prefactura', fn ($q) => $q->whereIn('estado', ['borrador', 'lista'])
            ->when($p && ! $duplicar, fn ($w) => $w->whereKeyNot($p->id)))->pluck('nota_venta_id');
        $articulos = Articulo::where('empresa_id', $empresa->id)->where('activo', true)->orderBy('descripcion')->get();
        $porId = $articulos->keyBy('id');

        return [
            'empresa' => ['id' => $empresa->id, 'nombre_corto' => $empresa->nombre_corto, 'rfc' => $empresa->rfc, 'razon_social' => $empresa->razon_social,
                'regimen' => $empresa->regimen_fiscal, 'cp' => $empresa->codigo_postal],
            'prefactura' => $p ? [
                ...$p->only(['serie_id', 'cliente_id', 'uso_cfdi', 'periodicidad', 'meses', 'anio', 'metodo_pago', 'forma_pago', 'moneda', 'tipo_cambio', 'condiciones', 'observaciones']),
                'id' => $duplicar ? null : $p->id, 'folio' => $duplicar ? null : $p->folio, 'fecha' => $duplicar ? now()->toDateString() : $p->fecha->format('Y-m-d'),
                'origen' => $duplicar ? $p->folio : null, 'publico' => $p->receptor_rfc === Sat::RFC_PUBLICO,
                'conceptos' => $p->conceptos->reject(fn ($c) => $duplicar && $c->nota_venta_id)->map(fn ($c) => [
                    ...$c->only(['articulo_id', 'clave_prod_serv', 'no_identificacion', 'cantidad', 'clave_unidad', 'unidad', 'descripcion', 'valor_unitario', 'descuento', 'objeto_imp', 'iva']),
                    'nota_venta_id' => $duplicar ? null : $c->nota_venta_id,
                    'ret_isr_tasa' => $c->ret_isr_tasa ? number_format($c->ret_isr_tasa, 6, '.', '') : null,
                    'ret_iva_tasa' => $c->ret_iva_tasa ? number_format($c->ret_iva_tasa, 6, '.', '') : null,
                ])->values(),
            ] : null,
            'series' => self::series($empresa, $tiposSerie)->map(fn ($s) => ['id' => $s->id, 'serie' => $s->serie, 'tipo' => $s->tipo, 'siguiente' => $s->siguiente(), 'predeterminada' => $s->predeterminada]),
            'clientes' => Cliente::where('activo', true)->where('rfc', '!=', Sat::RFC_PUBLICO)->orderBy('razon_social')
                ->get(['id', 'rfc', 'razon_social', 'nombre_comercial', 'codigo_postal', 'regimen_fiscal', 'uso_cfdi']),
            'articulos' => $articulos->map(fn (Articulo $a) => ['id' => $a->id, 'codigo' => $a->codigo, 'descripcion' => $a->descripcion, 'clave_prod_serv' => $a->clave_prod_serv,
                'clave_unidad' => $a->clave_unidad, 'unidad' => $a->unidad, 'precio' => $a->precio, 'objeto_imp' => $a->objeto_imp, 'iva' => $a->iva, 'tipo' => $a->tipo]),
            'notas' => NotaVenta::with('conceptos')->where('empresa_id', $empresa->id)->where('estado', 'vigente')->whereNull('cfdi_emitido_id')->whereNotIn('id', $usadas)
                ->latest('fecha')->latest('id')->limit(300)->get()
                ->map(fn (NotaVenta $n) => ['id' => $n->id, 'folio' => $n->folio, 'fecha' => $n->fecha->format('Y-m-d'), 'cliente_id' => $n->cliente_id, 'cliente' => $n->cliente_nombre, 'total' => $n->total,
                    'conceptos' => $n->conceptos->map(fn ($c) => ['cantidad' => $c->cantidad, 'descripcion' => $c->descripcion, 'precio' => $c->precio,
                        'articulo' => $c->articulo_id && isset($porId[$c->articulo_id]) ? $c->articulo_id : null])->values()]),
            'catalogos' => [
                'regimenes' => Sat::regimenes(), 'usos' => Sat::usos(),
                'formas' => collect(Sat::FORMAS_PAGO)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "$c · $n"])->values(),
                'metodos' => collect(CatalogosSat::METODOS_PAGO)->map(fn ($n, $c) => ['value' => $c, 'label' => "$c · $n"])->values(),
                'periodicidades' => collect(CatalogosSat::PERIODICIDADES)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "$c · $n"])->values(),
                'meses' => collect(CatalogosSat::MESES)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "$c · $n"])->values(),
                'monedas' => collect(CatalogosSat::MONEDAS)->map(fn ($n, $c) => ['value' => $c, 'label' => "$c · $n"])->values(),
                'objetos' => collect(CatalogosSat::OBJETOS_IMPUESTO)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => "$c · $n"])->values(),
                'ivas' => collect(CatalogosSat::IVA)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => $n])->values(),
                'retIsr' => collect(CatalogosSat::RETENCIONES_ISR)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => $n])->values(),
                'retIva' => collect(CatalogosSat::RETENCIONES_IVA)->map(fn ($n, $c) => ['value' => (string) $c, 'label' => $n])->values(),
                'unidades' => DB::table('sat_unidades')->orderBy('nombre')->get(['clave', 'nombre']),
                'comunes' => DB::table('sat_productos')->whereIn('clave', array_keys(CatalogosSat::PRODUCTOS))->orderBy('descripcion')->get(['clave', 'descripcion']),
                'productos' => DB::table('sat_productos')->whereIn('clave', collect($p?->conceptos ?? [])->pluck('clave_prod_serv')->merge($articulos->pluck('clave_prod_serv'))->unique())
                    ->pluck('descripcion', 'clave'),
            ],
        ];
    }

    /** @return array{encabezado: array, conceptos: list<array>, serie_id: ?int} */
    /**
     * Valida y calcula un comprobante capturado (receptor, pago, conceptos e impuestos).
     *
     * @param  list<string>  $tiposSerie
     */
    public static function validar(Request $request, Empresa $empresa, ?Prefactura $p = null, array $tiposSerie = ['prefactura']): array
    {
        $request->merge(['conceptos' => collect($request->input('conceptos', []))->map(fn ($c) => [
            ...$c,
            'descripcion' => trim(preg_replace('/[ \t]+/', ' ', (string) ($c['descripcion'] ?? ''))),
            'clave_prod_serv' => preg_replace('/\D/', '', (string) ($c['clave_prod_serv'] ?? '')),
            'clave_unidad' => mb_strtoupper(trim((string) ($c['clave_unidad'] ?? ''))),
            'no_identificacion' => trim((string) ($c['no_identificacion'] ?? '')) ?: null,
            'unidad' => trim((string) ($c['unidad'] ?? '')) ?: null,
        ])->values()->all()]);

        $d = $request->validate([
            'serie_id' => [$p ? 'nullable' : 'required', Rule::exists('series', 'id')->where('empresa_id', $empresa->id)->whereIn('tipo', $tiposSerie)->where('activo', true)],
            'fecha' => ['required', 'date', 'before_or_equal:'.now()->addDay()->toDateString(), 'after:2020-01-01'],
            'cliente_id' => ['nullable', Rule::exists('clientes', 'id')->whereNull('deleted_at')],
            'uso_cfdi' => ['required', Rule::in(array_keys(Sat::USOS_CFDI))],
            'periodicidad' => ['nullable', 'required_without:cliente_id', Rule::in(array_map('strval', array_keys(CatalogosSat::PERIODICIDADES)))],
            'meses' => ['nullable', 'required_without:cliente_id', Rule::in(array_map('strval', array_keys(CatalogosSat::MESES)))],
            'anio' => ['nullable', 'required_without:cliente_id', 'integer', 'min:2021', 'max:'.(now()->year + 1)],
            'metodo_pago' => ['required', Rule::in(array_keys(CatalogosSat::METODOS_PAGO))],
            'forma_pago' => ['required', Rule::in(array_map('strval', array_keys(Sat::FORMAS_PAGO)))],
            'moneda' => ['required', Rule::in(array_keys(CatalogosSat::MONEDAS))],
            'tipo_cambio' => ['nullable', 'required_unless:moneda,MXN', 'numeric', 'gt:0', 'max:9999'],
            'condiciones' => ['nullable', 'string', 'max:255'],
            'observaciones' => ['nullable', 'string', 'max:2000'],
            'conceptos' => ['required', 'array', 'min:1', 'max:300'],
            'conceptos.*.articulo_id' => ['nullable', Rule::exists('articulos', 'id')->where('empresa_id', $empresa->id)],
            'conceptos.*.nota_venta_id' => ['nullable', Rule::exists('notas_venta', 'id')->where('empresa_id', $empresa->id)->where('estado', 'vigente')],
            'conceptos.*.clave_prod_serv' => ['required', 'digits:8'],
            'conceptos.*.no_identificacion' => ['nullable', 'string', 'max:40'],
            'conceptos.*.cantidad' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'conceptos.*.clave_unidad' => ['required', Rule::exists('sat_unidades', 'clave')],
            'conceptos.*.unidad' => ['nullable', 'string', 'max:40'],
            'conceptos.*.descripcion' => ['required', 'string', 'max:1000'],
            'conceptos.*.valor_unitario' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'conceptos.*.descuento' => ['nullable', 'numeric', 'min:0'],
            'conceptos.*.objeto_imp' => ['required', Rule::in(array_keys(CatalogosSat::OBJETOS_IMPUESTO))],
            'conceptos.*.iva' => ['nullable', 'required_if:conceptos.*.objeto_imp,02', Rule::in(array_map('strval', array_keys(CatalogosSat::IVA)))],
            'conceptos.*.ret_isr_tasa' => ['nullable', Rule::in(array_keys(CatalogosSat::RETENCIONES_ISR))],
            'conceptos.*.ret_iva_tasa' => ['nullable', Rule::in(array_keys(CatalogosSat::RETENCIONES_IVA))],
        ], [
            'serie_id.required' => 'Elige la serie.',
            'periodicidad.required_without' => 'Para público en general indica la periodicidad.',
            'meses.required_without' => 'Para público en general indica el mes o bimestre.',
            'anio.required_without' => 'Para público en general indica el año.',
            'conceptos.required' => 'Agrega al menos un concepto.',
            'conceptos.min' => 'Agrega al menos un concepto.',
            'tipo_cambio.required_unless' => 'Con moneda extranjera indica el tipo de cambio.',
            'conceptos.*.clave_prod_serv.digits' => 'La clave de producto o servicio tiene 8 dígitos.',
            'conceptos.*.clave_unidad.exists' => 'La clave de unidad no está en el catálogo del SAT.',
            'conceptos.*.cantidad.gt' => 'La cantidad debe ser mayor a cero.',
        ], ['conceptos.*.descripcion' => 'descripción', 'conceptos.*.cantidad' => 'cantidad', 'conceptos.*.valor_unitario' => 'valor unitario', 'conceptos.*.clave_prod_serv' => 'clave de producto']);

        $errores = [];
        // Receptor: cliente del catálogo o público en general
        $cliente = ! empty($d['cliente_id']) ? Cliente::find($d['cliente_id']) : null;
        if ($cliente) {
            if (! $cliente->codigo_postal || ! $cliente->regimen_fiscal) {
                $errores['cliente_id'] = 'Al cliente le falta código postal o régimen fiscal: complétalo en Clientes.';
            }
            $receptor = ['receptor_rfc' => $cliente->rfc, 'receptor_nombre' => $cliente->razon_social, 'receptor_cp' => (string) $cliente->codigo_postal, 'receptor_regimen' => (string) $cliente->regimen_fiscal];
        } else {
            $receptor = ['receptor_rfc' => Sat::RFC_PUBLICO, 'receptor_nombre' => 'PUBLICO EN GENERAL', 'receptor_cp' => (string) $empresa->codigo_postal, 'receptor_regimen' => '616'];
            if (! $empresa->codigo_postal) {
                $errores['cliente_id'] = 'Para público en general se usa el código postal de la empresa, y no está registrado (Empresas › Datos fiscales).';
            }
        }

        // Uso CFDI compatible con el régimen y el tipo de persona del receptor
        $uso = Sat::USOS_CFDI[$d['uso_cfdi']];
        $publico = $receptor['receptor_rfc'] === Sat::RFC_PUBLICO;
        if ($publico && $d['uso_cfdi'] !== 'S01') {
            $errores['uso_cfdi'] = 'Para público en general el uso CFDI es S01 · Sin efectos fiscales.';
        } elseif (! $publico && ! in_array($receptor['receptor_regimen'], $uso[3], true)) {
            $errores['uso_cfdi'] = "El uso {$d['uso_cfdi']} no aplica al régimen {$receptor['receptor_regimen']} del receptor.";
        } elseif (! $publico && ! (Sat::esMoral($receptor['receptor_rfc']) ? $uso[2] : $uso[1])) {
            $errores['uso_cfdi'] = "El uso {$d['uso_cfdi']} no aplica a una persona ".(Sat::esMoral($receptor['receptor_rfc']) ? 'moral.' : 'física.');
        }
        // Información global: el bimestre (13–18) va solo con periodicidad bimestral
        if ($publico && isset($d['meses'], $d['periodicidad']) && (($d['periodicidad'] === '05') !== ((int) $d['meses'] >= 13))) {
            $errores['meses'] = $d['periodicidad'] === '05' ? 'Con periodicidad bimestral elige un bimestre (13 a 18).' : 'Elige un mes (01 a 12); los bimestres son para periodicidad bimestral.';
        }
        // Método y forma de pago: con PPD la forma es 99 (por definir); con PUE no
        if ($d['metodo_pago'] === 'PPD' && $d['forma_pago'] !== '99') {
            $errores['forma_pago'] = 'Con método PPD (pago en parcialidades o diferido) la forma de pago es 99 · Por definir.';
        } elseif ($d['metodo_pago'] === 'PUE' && $d['forma_pago'] === '99') {
            $errores['forma_pago'] = 'Con método PUE indica la forma de pago con la que se pagó (no 99).';
        }
        // Una nota de venta solo puede estar en una prefactura pendiente o en una factura vigente
        $notas = collect($d['conceptos'])->pluck('nota_venta_id')->filter()->unique();
        if ($notas->isNotEmpty()) {
            $ocupadas = ConceptoPrefactura::whereIn('nota_venta_id', $notas)->whereHas('prefactura', fn ($q) => $q->whereIn('estado', ['borrador', 'lista'])->when($p, fn ($w) => $w->whereKeyNot($p->id)))
                ->with('prefactura:id,folio', 'notaVenta:id,folio')->get();
            $facturadas = NotaVenta::whereIn('id', $notas)->whereNotNull('cfdi_emitido_id')->with('cfdi:id,serie,folio')->get();
            if ($ocupadas->isNotEmpty()) {
                $errores['conceptos'] = 'Estas notas ya están en otra prefactura: '.$ocupadas->map(fn ($c) => "{$c->notaVenta?->folio} ({$c->prefactura->folio})")->unique()->implode(', ').'.';
            } elseif ($facturadas->isNotEmpty()) {
                $errores['conceptos'] = 'Estas notas ya se facturaron: '.$facturadas->map(fn ($n) => "{$n->folio} (".($n->cfdi ? $n->cfdi->serieFolio() : 'CFDI').')')->implode(', ').'.';
            }
        }
        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        $conceptos = collect($d['conceptos'])->map(fn ($c) => CalculoCfdi::concepto([
            'articulo_id' => $c['articulo_id'] ?? null, 'nota_venta_id' => $c['nota_venta_id'] ?? null, 'clave_prod_serv' => $c['clave_prod_serv'],
            'no_identificacion' => $c['no_identificacion'] ?? null, 'cantidad' => round((float) $c['cantidad'], 3), 'clave_unidad' => $c['clave_unidad'], 'unidad' => $c['unidad'] ?? null,
            'descripcion' => $c['descripcion'], 'valor_unitario' => round((float) $c['valor_unitario'], 6), 'descuento' => (float) ($c['descuento'] ?? 0),
            'objeto_imp' => $c['objeto_imp'], 'iva' => $c['iva'] ?? null, 'ret_isr_tasa' => $c['ret_isr_tasa'] ?? null, 'ret_iva_tasa' => $c['ret_iva_tasa'] ?? null,
        ]))->all();

        return [
            'serie_id' => $d['serie_id'] ?? null,
            'conceptos' => $conceptos,
            'encabezado' => [
                ...$receptor, ...CalculoCfdi::totales($conceptos),
                'fecha' => $d['fecha'], 'cliente_id' => $cliente?->id, 'uso_cfdi' => $d['uso_cfdi'],
                'periodicidad' => $publico ? $d['periodicidad'] : null, 'meses' => $publico ? $d['meses'] : null, 'anio' => $publico ? (int) $d['anio'] : null, 'metodo_pago' => $d['metodo_pago'], 'forma_pago' => $d['forma_pago'],
                'moneda' => $d['moneda'], 'tipo_cambio' => $d['moneda'] === 'MXN' ? null : (float) $d['tipo_cambio'],
                'condiciones' => trim((string) ($d['condiciones'] ?? '')) ?: null, 'observaciones' => trim((string) ($d['observaciones'] ?? '')) ?: null,
            ],
        ];
    }
}
