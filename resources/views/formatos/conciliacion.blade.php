@php
    $dinero = fn ($n) => $n === null ? '—' : ($n < 0 ? '-' : '').'$'.number_format(abs($n), 2);
    $f = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : '—';
    $pct = fn ($a, $b) => $b ? round($a / $b * 100, 1) : 0;
    $avance = $pct($total['autorizados'], $total['n']);
    $colores = ['pendiente' => '#ca8a04', 'proceso' => '#2563eb', 'autorizado' => '#16a34a'];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Resumen contable · {{ $empresa->nombre_corto }} · {{ $alcance }}</title>
    <style>
        @page { margin: 30px 36px 46px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1d1d24; font-size: 9.5px; margin: 0; }
        .enc td { vertical-align: top; padding: 0; border: 0; }
        h1 { margin: 0; font-size: 18px; color: #2a1f7a; }
        .sub { color: #6b6b76; margin-top: 3px; }
        .fecha { text-align: right; color: #6b6b76; font-size: 9px; }
        .linea { height: 4px; background: #6d5dfc; margin: 12px 0 12px; }
        table { width: 100%; border-collapse: collapse; }
        .kpis { margin-bottom: 8px; }
        .kpis td { padding: 0 3px; border: 0; vertical-align: top; }
        .kpis td:first-child { padding-left: 0; } .kpis td:last-child { padding-right: 0; }
        .kpi { border: 1px solid #e3e3ea; border-radius: 8px; padding: 7px 9px; }
        .kpi span { display: block; color: #6b6b76; font-size: 7.5px; text-transform: uppercase; letter-spacing: .04em; }
        .kpi b { font-size: 13px; display: block; margin-top: 2px; }
        .kpi small { color: #6b6b76; font-size: 7.5px; }
        .kpi.saldo { background: #f7f6ff; border-color: #dcd8ff; }
        .dep { color: #047857; } .ret { color: #b91c1c; }
        h2 { font-size: 11.5px; margin: 16px 0 6px; color: #2a1f7a; }
        .t th { background: #f4f2ff; color: #2a1f7a; text-align: left; padding: 5px 7px; font-size: 7.5px; text-transform: uppercase; letter-spacing: .04em; }
        .t td { padding: 5px 7px; border-bottom: 1px solid #ececf1; }
        .num { text-align: right; white-space: nowrap; }
        .dot { display: inline-block; width: 8px; height: 8px; border-radius: 4px; margin-right: 5px; }
        .t tfoot td { font-weight: bold; border-top: 1.5px solid #2a1f7a; border-bottom: 0; }
        .barra { height: 6px; background: #ececf1; border-radius: 3px; }
        .barra div { height: 6px; border-radius: 3px; }
        .nota { color: #6b6b76; font-size: 8px; margin-top: 4px; }
        .pie { position: fixed; bottom: -30px; left: 0; right: 0; text-align: center; color: #9a9aa3; font-size: 8px; }
    </style>
</head>
<body>
<div class="pie">Generado en SIFAC el {{ now()->format('d/m/Y H:i') }} por {{ $usuario }} · Neto = abonos menos cargos.</div>

<table class="enc"><tr>
    <td>
        <h1>Resumen contable</h1>
        <div class="sub">{{ $empresa->razon_social }} · RFC {{ $empresa->rfc }}</div>
        <div class="sub">{{ $alcance }} · Periodo del {{ $f($desde) }} al {{ $f($hasta) }}</div>
    </td>
    <td class="fecha">{{ now()->format('d/m/Y H:i') }}</td>
</tr></table>
<div class="linea"></div>

<table class="kpis"><tr>
    <td><div class="kpi saldo"><span>Saldo inicial</span><b>{{ $dinero($total['inicial']) }}</b><small>{{ $total['inicial'] === null ? 'el archivo del banco no trae saldos' : 'antes del primer movimiento' }}</small></div></td>
    <td><div class="kpi"><span>Total de abonos</span><b class="dep">{{ $dinero($total['depositos']) }}</b><small>&nbsp;</small></div></td>
    <td><div class="kpi"><span>Total de cargos</span><b class="ret">{{ $dinero($total['retiros']) }}</b><small>&nbsp;</small></div></td>
    <td><div class="kpi saldo"><span>Saldo final bancario</span><b>{{ $dinero($total['final']) }}</b><small>{{ $total['final'] === null ? 'el archivo del banco no trae saldos' : 'después del último movimiento' }}</small></div></td>
</tr></table>
<table class="kpis"><tr>
    <td><div class="kpi"><span>Movimientos</span><b>{{ number_format($total['n']) }}</b><small>{{ $total['pendientes'] }} abono(s) sin vincular</small></div></td>
    @foreach ($estados as $e)
        <td><div class="kpi"><span style="color: {{ $colores[$e['clave']] }}">{{ $e['nombre'] }}</span><b>{{ $e['n'] }}</b><small>{{ $dinero($e['depositos'] + $e['retiros']) }} en importe</small></div></td>
    @endforeach
    <td><div class="kpi"><span>Autorizados</span><b style="color: #16a34a">{{ $avance }}%</b><small>de los movimientos</small></div></td>
</tr></table>

<h2>Movimientos por estado</h2>
<table class="t">
    <thead><tr><th>Estado</th><th class="num">Movimientos</th><th class="num">Abonos</th><th class="num">Cargos</th><th class="num">Importe total</th><th style="width: 24%">Proporción</th></tr></thead>
    <tbody>
    @foreach ($estados as $e)
        <tr>
            <td><span class="dot" style="background: {{ $colores[$e['clave']] }}"></span>{{ $e['nombre'] }}</td>
            <td class="num">{{ $e['n'] }} <span style="color: #9a9aa3">({{ $pct($e['n'], $total['n']) }}%)</span></td>
            <td class="num dep">{{ $dinero($e['depositos']) }}</td>
            <td class="num ret">{{ $dinero($e['retiros']) }}</td>
            <td class="num">{{ $dinero($e['depositos'] + $e['retiros']) }}</td>
            <td><div class="barra"><div style="width: {{ $pct($e['n'], $total['n']) }}%; background: {{ $colores[$e['clave']] }}"></div></div></td>
        </tr>
    @endforeach
    </tbody>
</table>

<h2>Totales por marcador</h2>
<table class="t">
    <thead><tr><th>Marcador</th><th class="num">Movimientos</th><th class="num">Abonos</th><th class="num">Cargos</th><th class="num">Neto</th></tr></thead>
    <tbody>
    @foreach ($sumas as $s)
        <tr>
            <td><span class="dot" style="background: {{ $s['color'] }}"></span>{{ $s['nombre'] }}</td>
            <td class="num">{{ $s['n'] }}</td>
            <td class="num dep">{{ $dinero($s['depositos']) }}</td>
            <td class="num ret">{{ $dinero($s['retiros']) }}</td>
            <td class="num">{{ $dinero($s['neto']) }}</td>
        </tr>
    @endforeach
    </tbody>
    <tfoot>
        <tr><td>Total</td><td class="num">{{ $total['n'] }}</td><td class="num dep">{{ $dinero($total['depositos']) }}</td><td class="num ret">{{ $dinero($total['retiros']) }}</td><td class="num">{{ $dinero($total['depositos'] - $total['retiros']) }}</td></tr>
    </tfoot>
</table>

<h2>Totales por cuenta bancaria</h2>
<table class="t">
    <thead><tr><th>Cuenta</th><th class="num">Mov.</th><th class="num">Saldo inicial</th><th class="num">Abonos</th><th class="num">Cargos</th><th class="num">Saldo final</th><th class="num">Autorizados</th></tr></thead>
    <tbody>
    @foreach ($cuentas as $c)
        <tr>
            <td>{{ $c['nombre'] }} @if ($c['moneda'] !== 'MXN')<span style="color: #9a9aa3">({{ $c['moneda'] }})</span>@endif</td>
            <td class="num">{{ $c['n'] }}</td>
            <td class="num">{{ $dinero($c['inicial']) }}</td>
            <td class="num dep">{{ $dinero($c['depositos']) }}</td>
            <td class="num ret">{{ $dinero($c['retiros']) }}</td>
            <td class="num">{{ $dinero($c['final']) }}</td>
            <td class="num">{{ $c['autorizados'] }} / {{ $c['n'] }} · {{ $pct($c['autorizados'], $c['n']) }}%</td>
        </tr>
    @endforeach
    </tbody>
</table>
@if (! $todas)
    <div class="nota">Este resumen es de una sola cuenta. Para ver todas las cuentas de {{ $empresa->nombre_corto }} elige «Todas las cuentas de la empresa».</div>
@endif
</body>
</html>
