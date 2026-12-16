<?php

namespace App\Http\Controllers;

use App\Models\CfdiEmitido;
use App\Models\CfdiRecibido;
use App\Models\Empresa;
use App\Models\NotaVenta;
use App\Models\SysLog;
use App\Support\Cobranza;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Reportes de la empresa de trabajo (permiso «consultar»): resumen, ventas por mes contra gastos, clientes,
 * cuentas por cobrar con antigüedad, impuestos (IVA trasladado contra acreditable), notas por giro y proveedores.
 * Las facturas canceladas no cuentan y las notas de crédito restan.
 */
class ReporteController extends Controller
{
    public function index(Request $request): Response
    {
        [$empresa, $desde, $hasta] = $this->periodo($request);

        return Inertia::render('Reportes/Index', [
            'empresa' => ['id' => $empresa->id, 'nombre_corto' => $empresa->nombre_corto, 'rfc' => $empresa->rfc, 'razon_social' => $empresa->razon_social],
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()],
            ...$this->datos($empresa, $desde, $hasta),
        ]);
    }

    public function exportar(Request $request): StreamedResponse
    {
        [$empresa, $desde, $hasta] = $this->periodo($request);
        $seccion = $request->input('seccion');
        abort_if($seccion !== null && ! isset(self::SECCIONES[$seccion]), 422, 'Reporte no válido.');
        $incluye = fn (string $k) => $seccion === null || $seccion === $k;
        $d = $this->datos($empresa, $desde, $hasta);
        $libro = new Spreadsheet;
        $titulo = "{$empresa->razon_social} ({$empresa->rfc}) · del {$desde->format('d/m/Y')} al {$hasta->format('d/m/Y')}";
        $hoja = function (string $nombre, array $enc, array $filas) use ($libro, $titulo) {
            $h = $libro->getSheetCount() === 1 && $libro->getActiveSheet()->getHighestRow() === 1 && $libro->getActiveSheet()->getCell('A1')->getValue() === null
                ? $libro->getActiveSheet() : $libro->createSheet();
            $h->setTitle(mb_substr($nombre, 0, 31));
            $h->setCellValue('A1', "{$nombre} · {$titulo}");
            $h->getStyle('A1')->getFont()->setBold(true)->setSize(12);
            $h->fromArray($enc, null, 'A3');
            $h->getStyle('A3:'.chr(64 + count($enc)).'3')->getFont()->setBold(true);
            $h->fromArray($filas ?: [['Sin datos en el periodo']], null, 'A4', true);
            foreach (range(1, count($enc)) as $i) {
                $h->getColumnDimension(chr(64 + $i))->setWidth($i === 1 || $i === 2 ? 30 : 16);
            }
            $h->freezePane('A4');
        };
        $r = $d['resumen'];
        $incluye('resumen') && $hoja('Resumen', ['Concepto', 'Importe'], [
            ['Facturado (total con impuestos)', $r['facturado']], ['Subtotal facturado', $r['subtotal']], ['IVA trasladado', $r['iva_trasladado']],
            ['Facturas emitidas', $r['facturas']], ['Gastos (CFDI recibidos)', $r['gastos']], ['IVA acreditable', $r['iva_acreditable']],
            ['IVA estimado a pagar (trasladado − acreditable)', $r['iva_por_pagar']], ['Por cobrar (PPD, todas las fechas)', $r['por_cobrar']],
            ['Ventas en notas', $r['ventas_notas']], ['Notas sin facturar', $r['notas_sin_facturar']],
        ]);
        $incluye('resumen') && $hoja('Por mes', ['Mes', 'Facturado', 'Gastos', 'Diferencia', 'Facturas', 'Recibidos'], array_map(fn ($m) => [$m['nombre'], $m['facturado'], $m['gastos'], $m['facturado'] - $m['gastos'], $m['facturas'], $m['recibidos']], $d['mensual']));
        $incluye('clientes') && $hoja('Clientes', ['Cliente', 'RFC', 'Facturas', 'Subtotal', 'IVA', 'Total', '% del total'], array_map(fn ($c) => [$c['nombre'], $c['rfc'], $c['facturas'], $c['subtotal'], $c['iva'], $c['total'], round($c['porcentaje'], 2)], $d['clientes']));
        $incluye('cobranza') && $hoja('Cobranza', ['Cliente', 'RFC', 'Facturas', '0–30 días', '31–60 días', '61–90 días', 'Más de 90', 'Saldo'], array_map(fn ($c) => [$c['nombre'], $c['rfc'], $c['facturas'], $c['b0'], $c['b30'], $c['b60'], $c['b90'], $c['saldo']], $d['cobranza']['clientes']));
        $incluye('impuestos') && $hoja('Impuestos', ['Mes', 'IVA trasladado', 'IVA acreditable', 'IVA a pagar (estimado)', 'Retenciones que te hicieron', 'Retenciones que hiciste'],
            array_map(fn ($m) => [$m['nombre'], $m['iva_trasladado'], $m['iva_acreditable'], $m['iva_trasladado'] - $m['iva_acreditable'], $m['ret_emitidas'], $m['ret_recibidas']], $d['mensual']));
        $incluye('notas') && $hoja('Notas por giro', ['Giro', 'Notas', 'Vendido', 'Facturadas', 'Importe facturado', 'Sin facturar', 'Importe sin facturar', 'Canceladas'],
            array_map(fn ($g) => [$g['giro'], $g['notas'], $g['vendido'], $g['facturadas'], $g['facturado'], $g['sin_facturar'], $g['pendiente'], $g['canceladas']], $d['giros']));
        $incluye('proveedores') && $hoja('Proveedores', ['Proveedor', 'RFC', 'Facturas', 'Subtotal', 'IVA', 'Total'], array_map(fn ($p) => [$p['nombre'], $p['rfc'], $p['facturas'], $p['subtotal'], $p['iva'], $p['total']], $d['proveedores']));
        foreach ($libro->getAllSheets() as $h) {
            $h->getStyle('B4:H400')->getNumberFormat()->setFormatCode('#,##0.00');
        }
        $libro->setActiveSheetIndex(0);
        $nombre = $seccion ? self::SECCIONES[$seccion] : 'Reportes';
        SysLog::registrar('emitidos', $empresa, 'Descarga de reportes', "{$nombre} en Excel, del {$desde->format('d/m/Y')} al {$hasta->format('d/m/Y')}");

        return response()->streamDownload(fn () => (new Xlsx($libro))->save('php://output'), "{$nombre} {$empresa->nombre_corto} {$desde->toDateString()} a {$hasta->toDateString()}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    public const SECCIONES = ['resumen' => 'Ventas y gastos', 'clientes' => 'Clientes', 'cobranza' => 'Cuentas por cobrar', 'impuestos' => 'Impuestos',
        'notas' => 'Notas por giro', 'proveedores' => 'Proveedores'];

    /** Reporte en PDF con las secciones elegidas; se ve en el modal o se descarga con ?descargar=1. */
    public function pdf(Request $request): HttpResponse
    {
        [$empresa, $desde, $hasta] = $this->periodo($request);
        $elegidas = array_values(array_intersect(array_keys(self::SECCIONES), explode(',', (string) $request->input('secciones', implode(',', array_keys(self::SECCIONES))))));
        abort_if($elegidas === [], 422, 'Elige al menos una sección.');
        $nombre = count($elegidas) === 1 ? self::SECCIONES[$elegidas[0]] : 'Reportes';
        $pdf = Pdf::loadView('formatos.reportes', [
            'empresa' => $empresa, 'desde' => $desde, 'hasta' => $hasta, 'secciones' => $elegidas, 'titulo' => $nombre, 'usuario' => $request->user()->name,
            ...$this->datos($empresa, $desde, $hasta),
        ])->setPaper('letter');
        $archivo = "{$nombre} {$empresa->nombre_corto} {$desde->toDateString()} a {$hasta->toDateString()}.pdf";
        if ($request->boolean('descargar')) {
            SysLog::registrar('emitidos', $empresa, 'Descarga de reportes', "{$nombre} en PDF, del {$desde->format('d/m/Y')} al {$hasta->format('d/m/Y')}");

            return $pdf->download($archivo);
        }

        return $pdf->stream($archivo);
    }

    /** @return array{0: Empresa, 1: Carbon, 2: Carbon} */
    private function periodo(Request $request): array
    {
        $empresa = $request->user()->empresaDeTrabajo();
        abort_unless($empresa && $request->user()->puedeEn($empresa, 'consultar'), 403, 'No tienes permiso para ver reportes de la empresa seleccionada.');
        $d = $request->validate(['desde' => ['nullable', 'date'], 'hasta' => ['nullable', 'date', 'after_or_equal:desde']],
            ['hasta.after_or_equal' => 'La fecha final debe ser igual o posterior a la inicial.']);
        $desde = isset($d['desde']) ? Carbon::parse($d['desde'])->startOfDay() : now()->startOfYear();
        $hasta = isset($d['hasta']) ? Carbon::parse($d['hasta'])->endOfDay() : now()->endOfDay();
        abort_if($desde->diffInDays($hasta) > 3660, 422, 'El periodo no puede ser mayor a 10 años.');

        return [$empresa, $desde, $hasta];
    }

    private function datos(Empresa $empresa, Carbon $desde, Carbon $hasta): array
    {
        $emitidos = CfdiEmitido::where('empresa_id', $empresa->id)->whereIn('tipo', ['I', 'E'])->where('estado', '!=', 'cancelado')
            ->whereBetween('fecha', [$desde, $hasta])->get(['id', 'tipo', 'fecha', 'receptor_rfc', 'receptor_nombre', 'moneda', 'tipo_cambio', 'subtotal', 'descuento', 'iva_16', 'iva_8', 'ret_isr', 'ret_iva', 'total']);
        $recibidos = CfdiRecibido::where('empresa_id', $empresa->id)->whereIn('tipo', ['I', 'E'])
            ->whereBetween('fecha', [$desde, $hasta])->get(['id', 'tipo', 'fecha', 'emisor_rfc', 'emisor_nombre', 'moneda', 'tipo_cambio', 'subtotal', 'descuento', 'iva_16', 'iva_8', 'ret_isr', 'ret_iva', 'total']);
        // En pesos: las notas de crédito restan y las otras monedas se convierten con su tipo de cambio
        $mx = fn ($c, string $campo) => ($c->tipo === 'E' ? -1 : 1) * (float) $c->{$campo} * (in_array($c->moneda, ['MXN', 'XXX', null], true) ? 1 : ((float) $c->tipo_cambio ?: 1));
        $suma = fn (Collection $cs, string $campo) => round($cs->sum(fn ($c) => $mx($c, $campo)), 2);
        $iva = fn (Collection $cs) => round($cs->sum(fn ($c) => $mx($c, 'iva_16') + $mx($c, 'iva_8')), 2);
        $ret = fn (Collection $cs) => round($cs->sum(fn ($c) => $mx($c, 'ret_isr') + $mx($c, 'ret_iva')), 2);

        // Mes por mes
        $mensual = [];
        for ($m = $desde->copy()->startOfMonth(); $m->lte($hasta); $m->addMonth()) {
            $k = $m->format('Y-m');
            $e = $emitidos->filter(fn ($c) => $c->fecha->format('Y-m') === $k);
            $r = $recibidos->filter(fn ($c) => $c->fecha->format('Y-m') === $k);
            $mensual[] = ['mes' => $k, 'nombre' => ucfirst($m->copy()->locale('es')->translatedFormat('M Y')),
                'facturado' => $suma($e, 'total'), 'gastos' => $suma($r, 'total'), 'facturas' => $e->where('tipo', 'I')->count(), 'recibidos' => $r->where('tipo', 'I')->count(),
                'iva_trasladado' => $iva($e), 'iva_acreditable' => $iva($r), 'ret_emitidas' => $ret($e), 'ret_recibidas' => $ret($r)];
        }

        $facturado = $suma($emitidos, 'total');
        $clientes = $emitidos->groupBy('receptor_rfc')->map(fn ($cs, $rfc) => ['rfc' => $rfc, 'nombre' => $cs->first()->receptor_nombre ?: $rfc, 'facturas' => $cs->where('tipo', 'I')->count(),
            'subtotal' => round($suma($cs, 'subtotal') - $suma($cs, 'descuento'), 2), 'iva' => $iva($cs), 'total' => $suma($cs, 'total'),
            'porcentaje' => $facturado > 0 ? $suma($cs, 'total') / $facturado * 100 : 0])->sortByDesc('total')->values()->all();
        $proveedores = $recibidos->groupBy('emisor_rfc')->map(fn ($cs, $rfc) => ['rfc' => $rfc, 'nombre' => $cs->first()->emisor_nombre ?: $rfc, 'facturas' => $cs->where('tipo', 'I')->count(),
            'subtotal' => round($suma($cs, 'subtotal') - $suma($cs, 'descuento'), 2), 'iva' => $iva($cs), 'total' => $suma($cs, 'total')])->sortByDesc('total')->values()->all();

        // Cuentas por cobrar (PPD con saldo, a la fecha de hoy) por antigüedad
        $hoy = now()->startOfDay();
        $pend = Cobranza::pendientes($empresa);
        $cuboDe = fn ($c) => match (true) {
            ($dias = (int) $c->fecha->copy()->startOfDay()->diffInDays($hoy)) <= 30 => 'b0', $dias <= 60 => 'b30', $dias <= 90 => 'b60', default => 'b90',
        };
        $cobranza = [
            'total' => round($pend->sum('saldo'), 2),
            'cubos' => collect(['b0' => '0–30 días', 'b30' => '31–60 días', 'b60' => '61–90 días', 'b90' => 'Más de 90 días'])
                ->map(fn ($t, $k) => ['clave' => $k, 'nombre' => $t, 'saldo' => round($pend->filter(fn ($c) => $cuboDe($c) === $k)->sum('saldo'), 2),
                    'facturas' => $pend->filter(fn ($c) => $cuboDe($c) === $k)->count()])->values()->all(),
            'clientes' => $pend->groupBy('receptor_rfc')->map(function ($cs, $rfc) use ($cuboDe) {
                $b = fn ($k) => round($cs->filter(fn ($c) => $cuboDe($c) === $k)->sum('saldo'), 2);

                return ['rfc' => $rfc, 'nombre' => $cs->first()->receptor_nombre ?: $rfc, 'facturas' => $cs->count(), 'b0' => $b('b0'), 'b30' => $b('b30'), 'b60' => $b('b60'), 'b90' => $b('b90'),
                    'saldo' => round($cs->sum('saldo'), 2), 'mas_antigua' => $cs->min('fecha')?->format('Y-m-d')];
            })->sortByDesc('saldo')->values()->all(),
        ];

        // Notas de venta por giro
        $notas = NotaVenta::with('giro:id,nombre,color')->where('empresa_id', $empresa->id)->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->get(['id', 'giro_id', 'estado', 'total', 'cfdi_emitido_id']);
        $giros = $notas->groupBy('giro_id')->map(function ($ns) {
            $v = $ns->where('estado', 'vigente');
            $f = $v->whereNotNull('cfdi_emitido_id');
            $p = $v->whereNull('cfdi_emitido_id');

            return ['giro' => $ns->first()->giro?->nombre ?? 'Sin giro', 'color' => $ns->first()->giro?->color ?? '#6d5dfc', 'notas' => $v->count(), 'vendido' => round($v->sum('total'), 2),
                'facturadas' => $f->count(), 'facturado' => round($f->sum('total'), 2), 'sin_facturar' => $p->count(), 'pendiente' => round($p->sum('total'), 2),
                'canceladas' => $ns->where('estado', '!=', 'vigente')->count()];
        })->sortByDesc('vendido')->values()->all();

        $ivaT = $iva($emitidos);
        $ivaA = $iva($recibidos);

        return [
            'resumen' => [
                'facturado' => $facturado, 'subtotal' => round($suma($emitidos, 'subtotal') - $suma($emitidos, 'descuento'), 2), 'iva_trasladado' => $ivaT,
                'facturas' => $emitidos->where('tipo', 'I')->count(), 'notas_credito' => $emitidos->where('tipo', 'E')->count(), 'clientes' => count($clientes),
                'gastos' => $suma($recibidos, 'total'), 'iva_acreditable' => $ivaA, 'iva_por_pagar' => round($ivaT - $ivaA, 2),
                'ret_emitidas' => $ret($emitidos), 'ret_recibidas' => $ret($recibidos),
                'por_cobrar' => $cobranza['total'], 'ventas_notas' => round(collect($giros)->sum('vendido'), 2), 'notas_sin_facturar' => collect($giros)->sum('sin_facturar'),
            ],
            'mensual' => $mensual, 'clientes' => $clientes, 'cobranza' => $cobranza, 'giros' => $giros, 'proveedores' => $proveedores,
        ];
    }
}
