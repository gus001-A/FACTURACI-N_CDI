@php
    $total = collect($conceptos)->sum(fn ($c) => $c['cantidad'] * $c['precio']);
    $c = $f['color'];
    $dinero = fn ($n) => '$'.number_format($n, 2);
    $cant = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ','), '0'), '.');
    $cliente ??= ['nombre' => 'Público en general', 'rfc' => null];
    $formaPago ??= null;
    $cancelada ??= null;
    $preview ??= ! $pdf;
    $fechaCorta ??= $fecha;
    $fechaFactura ??= null;
    $condiciones ??= 'Contado';
    $vencimiento ??= $fechaCorta;
    $pagado ??= $cancelada ? 0 : $total;
    $observacionesCliente ??= null;
    $saldo = max(0, round($total - $pagado, 2));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Nota {{ $folio }} · {{ $f['nombre_comercial'] }}</title>
    <style>
        @page { margin: 28px 34px; }
        * { box-sizing: border-box; }
        body { font-family: {!! $pdf ? "'DejaVu Sans', sans-serif" : "'Segoe UI', system-ui, -apple-system, sans-serif" !!}; color: #1d1d24; font-size: 12px; margin: 0; background: {{ $pdf ? '#fff' : '#ececf1' }}; }
        .barra { position: sticky; top: 0; display: flex; gap: 10px; align-items: center; padding: 12px 20px; background: #0d0d10; color: #fff; font-size: 13px; z-index: 2; }
        .barra b { flex: 1; font-weight: 600; }
        .barra a, .barra button { border: 0; border-radius: 99px; padding: 9px 16px; font: inherit; font-weight: 600; cursor: pointer; text-decoration: none; }
        .barra .imp { background: #fff; color: #0d0d10; }
        .barra .pdf { background: linear-gradient(90deg, #6d5dfc, #ec4899); color: #fff; }
        .aviso { max-width: 816px; margin: 14px auto 0; padding: 10px 14px; border-radius: 10px; background: #fef3c7; color: #92400e; font-size: 12.5px; }
        .hoja { width: 100%; max-width: 816px; margin: {{ $pdf ? '0' : '14px auto 30px' }}; background: #fff; padding: {{ $pdf ? '0' : '36px 40px' }}; {{ $pdf ? '' : 'box-shadow: 0 10px 40px rgba(0,0,0,.12); border-radius: 6px;' }} }
        table { width: 100%; border-collapse: collapse; }
        .cab td { vertical-align: top; }
        .logo img { max-width: 190px; max-height: 70px; }
        .logo .sin { display: inline-block; padding: 10px 16px; border-radius: 10px; background: {{ $c }}; color: #fff; font-size: 18px; font-weight: bold; }
        .emisor { margin-top: 8px; }
        .emisor h1 { margin: 0 0 2px; font-size: 12.5px; text-transform: uppercase; color: #1d1d24; }
        .emisor p { margin: 1px 0; color: #55555f; font-size: 10px; }
        .doc { width: 260px; text-align: right; }
        .doc .tit { font-size: 21px; font-weight: bold; letter-spacing: .02em; color: #1d1d24; }
        .doc .folio { font-size: 17px; font-weight: bold; margin-top: 2px; }
        .doc .saldo { margin-top: 10px; font-size: 11px; font-weight: bold; color: {{ $saldo > 0 ? '#b91c1c' : '#3a3a44' }}; }
        .doc .giro { margin-top: 3px; font-size: 10px; color: #6b6b76; }
        .linea { height: 1px; background: #d4d4dc; margin: 14px 0; }
        .datos td { vertical-align: top; padding: 0; }
        .datos .cli small { display: block; font-size: 10px; font-weight: bold; color: #3a3a44; margin-bottom: 4px; }
        .datos .cli b { font-size: 12px; text-transform: uppercase; }
        .datos .cli span { display: block; color: #6b6b76; font-size: 10px; margin-top: 2px; }
        .fechas { width: 250px; border-left: 1px solid #d4d4dc; padding-left: 12px !important; }
        .fechas table td { padding: 1.5px 0; font-size: 10.5px; }
        .fechas .k { font-weight: bold; color: #3a3a44; width: 118px; }
        .conc { margin-top: 16px; }
        .conc th { background: #2b2b33; color: #fff; text-align: left; padding: 7px 8px; font-size: 10px; border: 1px solid #2b2b33; }
        .conc th.sep { border-left-color: #55555f; }
        .conc td { padding: 6px 8px; border: 1px solid #c9c9d1; font-size: 10.5px; }
        .conc .c { text-align: center; }
        .conc .num { text-align: right; white-space: nowrap; }
        .tot { width: 300px; margin: 14px 0 0 auto; }
        .tot td { padding: 4px 10px; font-size: 11px; }
        .tot .k { text-align: right; font-weight: bold; color: #3a3a44; }
        .tot .num { text-align: right; white-space: nowrap; }
        .tot .saldo td { background: #e8e8ee; font-weight: bold; padding: 7px 10px; }
        .obs { margin-top: 26px; font-size: 10.5px; }
        .obs b { display: block; margin-bottom: 2px; }
        .pie { margin-top: 40px; padding-top: 8px; border-top: 1px solid #c9c9d1; text-align: center; color: #3a3a44; font-size: 10px; font-style: italic; }
        .sello { position: fixed; top: 300px; left: 0; right: 0; text-align: center; font-size: 82px; font-weight: bold; color: rgba(220, 38, 38, .16); transform: rotate(-24deg); letter-spacing: .08em; }
        .cancel { margin-top: 10px; padding: 8px 12px; border-radius: 6px; background: #fdecec; color: #b91c1c; font-size: 11px; }
        @media print { body { background: #fff; } .barra, .aviso { display: none; } .hoja { box-shadow: none; margin: 0; padding: 0; max-width: none; } }
    </style>
</head>
<body>
@unless ($pdf)
    <div class="barra">
        <b>Vista previa · Nota de venta {{ $f['giro'] }}</b>
        <button type="button" class="imp" onclick="window.print()">Imprimir</button>
        <a class="pdf" href="?pdf=1">Descargar PDF</a>
    </div>
    @if ($preview)<div class="aviso">Vista previa con conceptos de ejemplo y el próximo folio del giro. Las notas emitidas conservarán los datos y el logotipo con que se generen.</div>@endif
@endunless
@if ($cancelada)<div class="sello">CANCELADA</div>@endif
<div class="hoja">
    <table class="cab">
        <tr>
            <td>
                <div class="logo">
                    @if ($logo)<img src="{{ $logo }}" alt="Logotipo">@else<span class="sin">{{ $f['nombre_comercial'] }}</span>@endif
                </div>
                <div class="emisor">
                    <h1>{{ $f['nombre_comercial'] }}</h1>
                    @if ($f['razon_social'] !== $f['nombre_comercial'])<p>{{ $f['razon_social'] }} · RFC {{ $f['rfc'] }}</p>@else<p>RFC {{ $f['rfc'] }}</p>@endif
                    @if ($f['domicilio'])<p>{{ $f['domicilio'] }}</p>@endif
                    @if ($f['telefono'])<p>{{ preg_replace('/(\d{3})(\d{3})(\d{4})/', '$1 $2 $3', $f['telefono']) }}</p>@endif
                    @if ($f['correo'])<p>{{ $f['correo'] }}</p>@endif
                </div>
            </td>
            <td class="doc">
                <div class="tit">NOTA DE VENTA</div>
                <div class="folio"># {{ $folio }}</div>
                <div class="saldo">Saldo pendiente {{ $dinero($saldo) }}</div>
                <div class="giro">{{ $f['giro'] }}</div>
            </td>
        </tr>
    </table>
    <div class="linea"></div>
    <table class="datos">
        <tr>
            <td class="cli">
                <small>Cliente:</small>
                <b>{{ $cliente['nombre'] }}</b>
                @if ($cliente['rfc'])<span>RFC {{ $cliente['rfc'] }}</span>@endif
                @if ($formaPago)<span>Forma de pago: {{ $formaPago }}</span>@endif
            </td>
            <td class="fechas">
                <table>
                    <tr><td class="k">Fecha de la nota:</td><td>{{ $fechaCorta }}</td></tr>
                    @if ($fechaFactura)<tr><td class="k">Fecha de factura:</td><td>{{ $fechaFactura }}</td></tr>@endif
                    <tr><td class="k">Condiciones:</td><td>{{ $condiciones }}</td></tr>
                    <tr><td class="k">Vencimiento:</td><td>{{ $vencimiento }}</td></tr>
                </table>
            </td>
        </tr>
    </table>
    <table class="conc">
        <thead><tr><th class="c" style="width: 30px">#</th><th class="sep">Artículo y descripción</th><th class="c sep" style="width: 55px">Cant.</th><th class="num sep" style="width: 100px">Precio unitario</th><th class="num sep" style="width: 100px">Importe</th></tr></thead>
        <tbody>
        @foreach ($conceptos as $i => $x)
            <tr><td class="c">{{ $i + 1 }}</td><td>{{ $x['descripcion'] }}</td><td class="c">{{ $cant($x['cantidad']) }}</td><td class="num">{{ number_format($x['precio'], 2) }}</td><td class="num">{{ number_format($x['cantidad'] * $x['precio'], 2) }}</td></tr>
        @endforeach
        </tbody>
    </table>
    <table class="tot">
        <tr><td class="k">Subtotal:</td><td class="num">{{ $dinero($total) }}</td></tr>
        <tr><td class="k">Total:</td><td class="num">{{ $dinero($total) }}</td></tr>
        <tr><td class="k">Pago realizado:</td><td class="num">{{ $pagado > 0 ? '-'.$dinero($pagado) : $dinero(0) }}</td></tr>
        <tr class="saldo"><td class="k">Saldo pendiente:</td><td class="num">{{ $dinero($saldo) }}</td></tr>
    </table>
    @if ($cancelada)
        <div class="cancel"><strong>Nota cancelada</strong> el {{ $cancelada['fecha'] }}. Motivo: {{ $cancelada['motivo'] }}</div>
    @endif
    @if ($observacionesCliente || $f['leyenda'])
        <div class="obs"><b>Observaciones:</b>{!! nl2br(e($observacionesCliente ?: $f['leyenda'])) !!}</div>
    @endif
    <div class="pie">Este documento no sustituye a un CFDI.</div>
</div>
</body>
</html>
