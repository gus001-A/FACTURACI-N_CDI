@php
    $dinero = fn ($n) => ($n < 0 ? '-' : '').'$'.number_format(abs((float) $n), 2);
    $f = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : '—';
    $pct = fn ($a, $b) => $b > 0 ? number_format($a / $b * 100, 1).' %' : '—';
    $max = max(1, collect($mensual)->flatMap(fn ($m) => [$m['facturado'], $m['gastos']])->max());
    $totalGastos = collect($mensual)->sum('gastos');
    $tiene = fn ($s) => in_array($s, $secciones, true);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $titulo }} · {{ $empresa->nombre_corto }}</title>
    <style>
        @page { margin: 30px 36px 46px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1d1d24; font-size: 9px; margin: 0; }
        .enc td { vertical-align: top; padding: 0; border: 0; }
        h1 { margin: 0; font-size: 18px; color: #2a1f7a; }
        .sub { color: #6b6b76; margin-top: 3px; }
        .fecha { text-align: right; color: #6b6b76; font-size: 8.5px; }
        .linea { height: 4px; background: #6d5dfc; margin: 12px 0; }
        table { width: 100%; border-collapse: collapse; }
        .kpis td { padding: 0 3px; border: 0; vertical-align: top; width: 25%; }
        .kpis td:first-child { padding-left: 0; } .kpis td:last-child { padding-right: 0; }
        .kpi { border: 1px solid #e3e3ea; border-radius: 8px; padding: 7px 9px; }
        .kpi span { display: block; color: #6b6b76; font-size: 7px; text-transform: uppercase; letter-spacing: .04em; }
        .kpi b { font-size: 12.5px; display: block; margin-top: 2px; }
        .kpi small { color: #6b6b76; font-size: 7px; }
        h2 { font-size: 12px; margin: 18px 0 4px; color: #2a1f7a; }
        .nota { color: #6b6b76; font-size: 7.5px; margin: 0 0 6px; }
        .t th { background: #f4f2ff; color: #2a1f7a; text-align: left; padding: 5px 6px; font-size: 7px; text-transform: uppercase; letter-spacing: .04em; }
        .t td { padding: 4px 6px; border-bottom: 1px solid #ececf1; }
        .t tfoot td { font-weight: bold; border-top: 1.5px solid #2a1f7a; border-bottom: 0; }
        .num { text-align: right; white-space: nowrap; }
        .neg { color: #b91c1c; } .favor { color: #047857; }
        .mono { font-family: 'DejaVu Sans Mono', monospace; font-size: 8px; }
        .barras td { padding: 2px 6px; border-bottom: 1px solid #f2f2f6; vertical-align: middle; }
        .b { height: 6px; border-radius: 0 3px 3px 0; margin: 1px 0; }
        .b.f { background: #6d5dfc; } .b.g { background: #0d9488; }
        .ley i { display: inline-block; width: 8px; height: 8px; border-radius: 2px; margin: 0 4px 0 10px; }
        .pb { height: 5px; background: #ececf1; border-radius: 3px; width: 70px; display: inline-block; vertical-align: middle; }
        .pb div { height: 5px; border-radius: 3px; background: #6d5dfc; }
        .punto { display: inline-block; width: 7px; height: 7px; border-radius: 4px; margin-right: 4px; }
        .salto { page-break-before: always; }
        .pie { position: fixed; bottom: -30px; left: 0; right: 0; text-align: center; color: #9a9aa3; font-size: 7.5px; }
    </style>
</head>
<body>
<div class="pie">Generado en SIFAC el {{ now()->format('d/m/Y H:i') }} por {{ $usuario }} · Las facturas canceladas no cuentan y las notas de crédito restan.</div>

<table class="enc"><tr>
    <td>
        <h1>{{ $titulo === 'Reportes' ? 'Reportes' : 'Reporte de '.mb_strtolower($titulo) }}</h1>
        <div class="sub">{{ $empresa->razon_social }} · RFC {{ $empresa->rfc }}</div>
        <div class="sub">Periodo del {{ $desde->format('d/m/Y') }} al {{ $hasta->format('d/m/Y') }}</div>
    </td>
    <td class="fecha">{{ now()->format('d/m/Y H:i') }}</td>
</tr></table>
<div class="linea"></div>

<table class="kpis"><tr>
    <td><div class="kpi"><span>Facturado</span><b>{{ $dinero($resumen['facturado']) }}</b><small>{{ $resumen['facturas'] }} factura(s) · {{ $resumen['clientes'] }} cliente(s)</small></div></td>
    <td><div class="kpi"><span>Gastos</span><b>{{ $dinero($resumen['gastos']) }}</b><small>CFDI recibidos</small></div></td>
    <td><div class="kpi"><span>IVA a pagar (estimado)</span><b>{{ $dinero($resumen['iva_por_pagar']) }}</b><small>trasladado − acreditable</small></div></td>
    <td><div class="kpi"><span>Por cobrar hoy</span><b>{{ $dinero($resumen['por_cobrar']) }}</b><small>facturas PPD con saldo</small></div></td>
</tr></table>

@if ($tiene('resumen'))
    <h2>Facturado contra gastos por mes <span class="ley"><i style="background:#6d5dfc"></i>Facturado<i style="background:#0d9488"></i>Gastos</span></h2>
    <table class="barras">
        @foreach ($mensual as $m)
            <tr>
                <td style="width:62px">{{ $m['nombre'] }}</td>
                <td>
                    <div class="b f" style="width: {{ max(0.3, $m['facturado'] / $max * 100) }}%"></div>
                    <div class="b g" style="width: {{ max(0.3, $m['gastos'] / $max * 100) }}%"></div>
                </td>
                <td class="num" style="width:150px">{{ $dinero($m['facturado']) }}<br><span style="color:#6b6b76">{{ $dinero($m['gastos']) }}</span></td>
            </tr>
        @endforeach
    </table>
    <table class="t" style="margin-top:8px">
        <thead><tr><th>Mes</th><th class="num">Facturado</th><th class="num">Facturas</th><th class="num">Gastos</th><th class="num">Recibidos</th><th class="num">Diferencia</th></tr></thead>
        <tbody>
        @foreach ($mensual as $m)
            <tr><td>{{ $m['nombre'] }}</td><td class="num">{{ $dinero($m['facturado']) }}</td><td class="num">{{ $m['facturas'] }}</td><td class="num">{{ $dinero($m['gastos']) }}</td><td class="num">{{ $m['recibidos'] }}</td>
                <td class="num {{ $m['facturado'] - $m['gastos'] < 0 ? 'neg' : '' }}">{{ $dinero($m['facturado'] - $m['gastos']) }}</td></tr>
        @endforeach
        </tbody>
        <tfoot><tr><td>Total</td><td class="num">{{ $dinero($resumen['facturado']) }}</td><td class="num">{{ $resumen['facturas'] }}</td><td class="num">{{ $dinero($totalGastos) }}</td><td></td><td class="num">{{ $dinero($resumen['facturado'] - $totalGastos) }}</td></tr></tfoot>
    </table>
@endif

@if ($tiene('clientes'))
    <h2>Facturación por cliente</h2>
    <table class="t">
        <thead><tr><th>Cliente</th><th>RFC</th><th class="num">Facturas</th><th class="num">Subtotal</th><th class="num">IVA</th><th class="num">Total</th><th>Participación</th></tr></thead>
        <tbody>
        @forelse ($clientes as $c)
            <tr><td>{{ $c['nombre'] }}</td><td class="mono">{{ $c['rfc'] }}</td><td class="num">{{ $c['facturas'] }}</td><td class="num">{{ $dinero($c['subtotal']) }}</td><td class="num">{{ $dinero($c['iva']) }}</td><td class="num"><b>{{ $dinero($c['total']) }}</b></td>
                <td style="white-space:nowrap"><span class="pb"><div style="width: {{ max(0, min(100, $c['porcentaje'])) }}%"></div></span> {{ number_format($c['porcentaje'], 1) }} %</td></tr>
        @empty
            <tr><td colspan="7" style="text-align:center;color:#6b6b76">No hay facturas en el periodo.</td></tr>
        @endforelse
        </tbody>
    </table>
@endif

@if ($tiene('cobranza'))
    <h2>Cuentas por cobrar por antigüedad</h2>
    <p class="nota">Facturas PPD con saldo al {{ now()->format('d/m/Y') }}, sin importar el periodo.</p>
    <table class="t">
        <thead><tr><th>Cliente</th><th class="num">Facturas</th>@foreach ($cobranza['cubos'] as $b)<th class="num">{{ $b['nombre'] }}</th>@endforeach<th class="num">Saldo</th><th>Desde</th></tr></thead>
        <tbody>
        @forelse ($cobranza['clientes'] as $c)
            <tr><td>{{ $c['nombre'] }}<br><span class="mono" style="color:#6b6b76">{{ $c['rfc'] }}</span></td><td class="num">{{ $c['facturas'] }}</td>
                @foreach (['b0', 'b30', 'b60', 'b90'] as $k)<td class="num {{ $k === 'b90' && $c[$k] > 0 ? 'neg' : '' }}">{{ $c[$k] ? $dinero($c[$k]) : '—' }}</td>@endforeach
                <td class="num"><b>{{ $dinero($c['saldo']) }}</b></td><td>{{ $f($c['mas_antigua']) }}</td></tr>
        @empty
            <tr><td colspan="8" style="text-align:center;color:#6b6b76">No hay facturas PPD con saldo.</td></tr>
        @endforelse
        </tbody>
        @if (count($cobranza['clientes']))
            <tfoot><tr><td>Total</td><td></td>@foreach ($cobranza['cubos'] as $b)<td class="num">{{ $dinero($b['saldo']) }}</td>@endforeach<td class="num">{{ $dinero($cobranza['total']) }}</td><td></td></tr></tfoot>
        @endif
    </table>
@endif

@if ($tiene('impuestos'))
    <h2>IVA y retenciones por mes</h2>
    <p class="nota">Estimación con los CFDI cargados en el sistema, por fecha de emisión. No sustituye la declaración (que se calcula sobre lo cobrado y pagado).</p>
    <table class="t">
        <thead><tr><th>Mes</th><th class="num">IVA trasladado</th><th class="num">IVA acreditable</th><th class="num">IVA a pagar (est.)</th><th class="num">Te retuvieron</th><th class="num">Retuviste</th></tr></thead>
        <tbody>
        @foreach ($mensual as $m)
            @php $neto = $m['iva_trasladado'] - $m['iva_acreditable']; @endphp
            <tr><td>{{ $m['nombre'] }}</td><td class="num">{{ $dinero($m['iva_trasladado']) }}</td><td class="num">{{ $dinero($m['iva_acreditable']) }}</td>
                <td class="num {{ $neto < 0 ? 'favor' : '' }}"><b>{{ $dinero($neto) }}</b>{{ $neto < 0 ? ' (a favor)' : '' }}</td><td class="num">{{ $dinero($m['ret_emitidas']) }}</td><td class="num">{{ $dinero($m['ret_recibidas']) }}</td></tr>
        @endforeach
        </tbody>
        <tfoot><tr><td>Total</td><td class="num">{{ $dinero($resumen['iva_trasladado']) }}</td><td class="num">{{ $dinero($resumen['iva_acreditable']) }}</td><td class="num">{{ $dinero($resumen['iva_por_pagar']) }}</td><td class="num">{{ $dinero($resumen['ret_emitidas']) }}</td><td class="num">{{ $dinero($resumen['ret_recibidas']) }}</td></tr></tfoot>
    </table>
@endif

@if ($tiene('notas'))
    <h2>Notas de venta por giro</h2>
    <table class="t">
        <thead><tr><th>Giro</th><th class="num">Notas</th><th class="num">Vendido</th><th class="num">Facturadas</th><th class="num">Importe fact.</th><th class="num">Sin facturar</th><th class="num">Importe sin fact.</th><th class="num">Canceladas</th></tr></thead>
        <tbody>
        @forelse ($giros as $g)
            <tr><td><span class="punto" style="background: {{ $g['color'] }}"></span>{{ $g['giro'] }}</td><td class="num">{{ $g['notas'] }}</td><td class="num"><b>{{ $dinero($g['vendido']) }}</b></td><td class="num">{{ $g['facturadas'] }}</td>
                <td class="num">{{ $dinero($g['facturado']) }}</td><td class="num">{{ $g['sin_facturar'] }}</td><td class="num">{{ $dinero($g['pendiente']) }}</td><td class="num">{{ $g['canceladas'] }}</td></tr>
        @empty
            <tr><td colspan="8" style="text-align:center;color:#6b6b76">No hay notas de venta en el periodo.</td></tr>
        @endforelse
        </tbody>
    </table>
@endif

@if ($tiene('proveedores'))
    <h2>Gastos por proveedor</h2>
    <table class="t">
        <thead><tr><th>Proveedor</th><th>RFC</th><th class="num">Facturas</th><th class="num">Subtotal</th><th class="num">IVA</th><th class="num">Total</th><th class="num">%</th></tr></thead>
        <tbody>
        @forelse ($proveedores as $p)
            <tr><td>{{ $p['nombre'] }}</td><td class="mono">{{ $p['rfc'] }}</td><td class="num">{{ $p['facturas'] }}</td><td class="num">{{ $dinero($p['subtotal']) }}</td><td class="num">{{ $dinero($p['iva']) }}</td><td class="num"><b>{{ $dinero($p['total']) }}</b></td><td class="num">{{ $pct($p['total'], $resumen['gastos']) }}</td></tr>
        @empty
            <tr><td colspan="7" style="text-align:center;color:#6b6b76">No hay CFDI recibidos en el periodo.</td></tr>
        @endforelse
        </tbody>
    </table>
@endif
</body>
</html>
