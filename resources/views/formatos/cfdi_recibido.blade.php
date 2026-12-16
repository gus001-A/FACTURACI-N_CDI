@php
    $m = fn ($n) => '$'.number_format((float) $n, 2);
    $cant = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ','), '0'), '.');
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>CFDI {{ $c->serieFolio() }}</title>
    <style>
        @page { margin: 28px 32px 50px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1d1d24; font-size: 8.6px; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        .enc td { vertical-align: top; border: 0; padding: 0; }
        .emisor b { font-size: 12px; color: #2a1f7a; }
        .gris { color: #6b6b76; }
        .doc { text-align: right; }
        .doc .tipo { display: inline-block; padding: 4px 10px; border-radius: 6px; background: #0f766e; color: #fff; font-weight: bold; font-size: 10px; letter-spacing: .06em; }
        .doc .folio { font-size: 17px; font-weight: bold; color: #2a1f7a; margin: 5px 0 2px; }
        .aviso { margin: 10px 0; padding: 6px 10px; border-radius: 6px; background: #f0fdfa; border: 1px solid #99f6e4; color: #115e59; font-size: 8px; }
        .cajas td { vertical-align: top; width: 50%; padding: 0 4px 0 0; border: 0; }
        .cajas td + td { padding: 0 0 0 4px; }
        .caja { border: 1px solid #e3e3ea; border-radius: 6px; padding: 7px 9px; }
        .caja h4 { margin: 0 0 4px; font-size: 7.5px; letter-spacing: .08em; text-transform: uppercase; color: #6d5dfc; }
        .kv td { padding: 1px 0; border: 0; vertical-align: top; }
        .kv td.k { color: #6b6b76; width: 34%; }
        .conc { margin-top: 10px; }
        .conc th { background: #f4f2ff; color: #2a1f7a; text-align: left; padding: 5px; font-size: 7px; text-transform: uppercase; letter-spacing: .04em; }
        .conc td { padding: 5px; border-bottom: 1px solid #ececf1; vertical-align: top; }
        .conc .det { color: #6b6b76; font-size: 7.2px; margin-top: 2px; }
        .num { text-align: right; white-space: nowrap; }
        .tot { width: 42%; margin-left: 58%; margin-top: 8px; }
        .tot td { padding: 3px 6px; border: 0; }
        .tot .k { text-align: right; color: #3d3d46; font-weight: bold; font-size: 8px; }
        .tot .final td { border-top: 1.5px solid #2a1f7a; font-size: 11px; color: #2a1f7a; padding-top: 5px; }
        .timbre { margin-top: 14px; border-top: 1px dashed #d4d4dc; padding-top: 6px; color: #3d3d46; font-size: 7.6px; }
        .logo img { max-width: 150px; max-height: 56px; margin-bottom: 4px; }
        .sello { position: fixed; top: 300px; left: 60px; right: 60px; text-align: center; font-size: 82px; font-weight: bold; color: #dc2626; opacity: .13; transform: rotate(-24deg); letter-spacing: .1em; }
        .sello.prueba { font-size: 66px; color: #d97706; }
        .aviso.cancel { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
        .pie { position: fixed; bottom: -34px; left: 0; right: 0; text-align: center; color: #9a9aa3; font-size: 7.5px; }
    </style>
</head>
<body>
<div class="pie">{{ $pie ?? 'Representación impresa generada por SIFAC a partir del XML recibido · No sustituye al CFDI' }} · {{ now()->format('d/m/Y H:i') }}</div>
@if ($cancelacion ?? null)<div class="sello">CANCELADO</div>@elseif ($prueba ?? false)<div class="sello prueba">SIN VALIDEZ</div>@endif

<table class="enc"><tr>
    <td class="emisor" style="width: 60%">
        @if ($logo ?? null)<div class="logo"><img src="{{ $logo }}" alt="Logotipo"></div>@endif
        <div><b>{{ $c->emisor_nombre ?: $c->emisor_rfc }}</b></div>
        <div>RFC {{ $c->emisor_rfc }}</div>
        <div class="gris">Régimen fiscal: {{ $regimen }}</div>
    </td>
    <td class="doc">
        <span class="tipo">CFDI {{ $c->version }} · {{ mb_strtoupper($tipos[$c->tipo] ?? $c->tipo) }}</span>
        <div class="folio">{{ $c->serieFolio() }}</div>
        <div class="gris">Fecha: {{ $c->fecha->format('d/m/Y H:i') }}</div>
    </td>
</tr></table>

<div class="aviso">{{ $aviso ?? "CFDI recibido por {$empresa->razon_social}. El documento con validez fiscal es el XML timbrado." }}</div>
@if ($cancelacion ?? null)<div class="aviso cancel">{{ $cancelacion }}</div>@endif
@if ($prueba ?? false)<div class="aviso cancel">TIMBRADO DE PRUEBAS · SIN VALIDEZ FISCAL. Este comprobante se generó para probar el sistema; no se envió al SAT y no sirve para deducir ni acreditar.</div>@endif

<table class="cajas"><tr>
    <td><div class="caja">
        <h4>Receptor</h4>
        <table class="kv">
            <tr><td class="k">Nombre</td><td><b>{{ $c->receptor_nombre }}</b></td></tr>
            <tr><td class="k">RFC</td><td>{{ $c->receptor_rfc }}</td></tr>
            <tr><td class="k">Uso CFDI</td><td>{{ $uso }}</td></tr>
        </table>
    </div></td>
    <td><div class="caja">
        <h4>Pago</h4>
        <table class="kv">
            <tr><td class="k">Método</td><td>{{ $metodo }}</td></tr>
            <tr><td class="k">Forma</td><td>{{ $forma }}</td></tr>
            <tr><td class="k">Moneda</td><td>{{ $c->moneda }}@if ($c->tipo_cambio && $c->moneda !== 'MXN') · TC {{ $c->tipo_cambio }}@endif</td></tr>
        </table>
    </div></td>
</tr></table>

<table class="conc">
    <thead><tr><th style="width: 9%">Clave</th><th style="width: 7%" class="num">Cant.</th><th style="width: 8%">Unidad</th><th>Descripción</th><th style="width: 12%" class="num">Valor unit.</th><th style="width: 12%" class="num">Importe</th></tr></thead>
    <tbody>
    @foreach ($c->conceptos as $k)
        <tr>
            <td>{{ $k['clave'] }}</td>
            <td class="num">{{ $cant($k['cantidad']) }}</td>
            <td>{{ $k['clave_unidad'] }}</td>
            <td>{{ $k['descripcion'] }}
                <div class="det">@if ($k['no_identificacion'])No. ident. {{ $k['no_identificacion'] }} · @endif IVA {{ $k['iva'] === null ? 'no aplica' : ($k['iva'] === 'exento' ? 'exento' : $k['iva'].' %') }}@if ($k['descuento'] > 0) · Descuento {{ $m($k['descuento']) }}@endif</div></td>
            <td class="num">{{ $m($k['valor_unitario']) }}</td>
            <td class="num">{{ $m($k['importe']) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="tot">
    <tr><td class="k">Subtotal</td><td class="num">{{ $m($c->subtotal) }}</td></tr>
    @if ($c->descuento > 0)<tr><td class="k">Descuento</td><td class="num">−{{ $m($c->descuento) }}</td></tr>@endif
    @if ($c->iva_16 > 0)<tr><td class="k">IVA 16 %</td><td class="num">{{ $m($c->iva_16) }}</td></tr>@endif
    @if ($c->iva_8 > 0)<tr><td class="k">IVA 8 %</td><td class="num">{{ $m($c->iva_8) }}</td></tr>@endif
    @if ($c->ieps > 0)<tr><td class="k">IEPS</td><td class="num">{{ $m($c->ieps) }}</td></tr>@endif
    @if ($c->ret_isr > 0)<tr><td class="k">Retención ISR</td><td class="num">−{{ $m($c->ret_isr) }}</td></tr>@endif
    @if ($c->ret_iva > 0)<tr><td class="k">Retención IVA</td><td class="num">−{{ $m($c->ret_iva) }}</td></tr>@endif
    <tr class="final"><td class="k">Total {{ $c->moneda }}</td><td class="num"><b>{{ $m($c->total) }}</b></td></tr>
</table>

@if ($c->pagos)
    <table class="conc">
        <thead><tr><th>Fecha de pago</th><th>Forma</th><th>Documento pagado</th><th class="num">Parcialidad</th><th class="num">Pagado</th><th class="num">Saldo insoluto</th></tr></thead>
        <tbody>
        @foreach ($c->pagos as $p)
            @foreach ($p['documentos'] as $d)
                <tr><td>{{ $p['fecha'] ? date('d/m/Y', strtotime($p['fecha'])) : '' }}</td><td>{{ $p['forma'] }}</td><td>{{ trim(($d['serie'] ?? '').'-'.($d['folio'] ?? ''), '-') ?: '' }} {{ $d['uuid'] }}</td>
                    <td class="num">{{ $d['parcialidad'] }}</td><td class="num">{{ $m($d['pagado']) }}</td><td class="num">{{ $m($d['saldo']) }}</td></tr>
            @endforeach
        @endforeach
        </tbody>
    </table>
@endif

<div class="timbre">
    <b>Folio fiscal (UUID):</b> {{ $c->uuid }}<br>
    <b>Fecha de timbrado:</b> {{ $c->fecha_timbrado?->format('d/m/Y H:i:s') ?? '—' }}
    @if ($c->relacionados)<br><b>CFDI relacionados:</b> @foreach ($c->relacionados as $r){{ $r['tipo_relacion'] }} · {{ $r['uuid'] }}@if (! $loop->last), @endif @endforeach @endif
</div>
</body>
</html>
