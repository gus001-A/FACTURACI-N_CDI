@php
    $m = fn ($n) => '$'.number_format((float) $n, 2);
    $cant = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ','), '0'), '.');
    $vu = fn ($n) => '$'.number_format((float) $n, max(2, min(6, strlen(rtrim(substr(strrchr(number_format((float) $n, 6, '.', ''), '.'), 1), '0')))));
    $estados = ['borrador' => 'BORRADOR', 'lista' => 'LISTA PARA TIMBRAR', 'descartada' => 'DESCARTADA'];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Prefactura {{ $p->folio }}</title>
    <style>
        @page { margin: 28px 32px 50px; }
        body { font-family: 'DejaVu Sans', sans-serif; color: #1d1d24; font-size: 8.6px; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        .marca { position: fixed; top: 38%; left: 0; right: 0; text-align: center; font-size: 74px; font-weight: bold; color: rgba(109, 93, 252, .08); transform: rotate(-28deg); }
        .marca.desc { color: rgba(220, 38, 38, .12); }
        .enc td { vertical-align: top; border: 0; padding: 0; }
        .logo { max-height: 54px; max-width: 150px; margin-bottom: 6px; }
        .emisor b { font-size: 12px; color: #2a1f7a; }
        .gris { color: #6b6b76; }
        .doc { text-align: right; }
        .doc .tipo { display: inline-block; padding: 4px 10px; border-radius: 6px; background: #2563eb; color: #fff; font-weight: bold; font-size: 10px; letter-spacing: .06em; }
        .doc .folio { font-size: 17px; font-weight: bold; color: #2a1f7a; margin: 5px 0 2px; }
        .aviso { margin: 10px 0; padding: 6px 10px; border-radius: 6px; background: #fff7ed; border: 1px solid #fed7aa; color: #9a3412; font-size: 8px; }
        .cajas td { vertical-align: top; width: 50%; padding: 0 4px 0 0; border: 0; }
        .cajas td + td { padding: 0 0 0 4px; }
        .caja { border: 1px solid #e3e3ea; border-radius: 6px; padding: 7px 9px; }
        .caja h4 { margin: 0 0 4px; font-size: 7.5px; letter-spacing: .08em; text-transform: uppercase; color: #6d5dfc; }
        .kv { width: 100%; }
        .kv td { padding: 1px 0; border: 0; vertical-align: top; }
        .kv td.k { color: #6b6b76; width: 34%; }
        .conc { margin-top: 10px; }
        .conc th { background: #f4f2ff; color: #2a1f7a; text-align: left; padding: 5px 5px; font-size: 7px; text-transform: uppercase; letter-spacing: .04em; }
        .conc td { padding: 5px; border-bottom: 1px solid #ececf1; vertical-align: top; }
        .conc .det { color: #6b6b76; font-size: 7.2px; margin-top: 2px; }
        .num { text-align: right; white-space: nowrap; }
        .tot { width: 42%; margin-left: 58%; margin-top: 8px; }
        .tot td { padding: 3px 6px; border: 0; }
        .tot .k { text-align: right; color: #3d3d46; font-weight: bold; font-size: 8px; }
        .tot .final td { border-top: 1.5px solid #2a1f7a; font-size: 11px; color: #2a1f7a; padding-top: 5px; }
        .obs { margin-top: 12px; border-top: 1px dashed #d4d4dc; padding-top: 6px; color: #3d3d46; }
        .pie { position: fixed; bottom: -34px; left: 0; right: 0; text-align: center; color: #9a9aa3; font-size: 7.5px; }
    </style>
</head>
<body>
<div class="marca {{ $p->estado === 'descartada' ? 'desc' : '' }}">{{ $p->estado === 'descartada' ? 'DESCARTADA' : 'PREFACTURA' }}</div>
<div class="pie">Prefactura {{ $p->folio }} · Documento sin validez fiscal: no es un CFDI timbrado · Generado en SIFAC el {{ now()->format('d/m/Y H:i') }}</div>

<table class="enc"><tr>
    <td class="emisor" style="width: 60%">
        @if ($logo)<img src="{{ $logo }}" class="logo" alt="">@endif
        <div><b>{{ $empresa->razon_social }}</b></div>
        <div>RFC {{ $empresa->rfc }}</div>
        <div class="gris">Régimen fiscal: {{ $regimenEmisor }}</div>
        <div class="gris">Lugar de expedición (CP): {{ $empresa->codigo_postal ?? '—' }}</div>
    </td>
    <td class="doc">
        <span class="tipo">PREFACTURA · {{ $estados[$p->estado] ?? '' }}</span>
        <div class="folio">{{ $p->folio }}</div>
        <div class="gris">Fecha: {{ $p->fecha->format('d/m/Y') }}</div>
        <div class="gris">Tipo de comprobante: I · Ingreso</div>
    </td>
</tr></table>

<div class="aviso">Preparación de datos pendiente de revisión fiscal y timbrado. Este documento no es un comprobante fiscal digital: sirve para revisar receptor, conceptos e impuestos antes de timbrar.
    @if ($p->estado === 'descartada') <b>Descartada: {{ $p->motivo_descarte }}</b>@endif</div>

<table class="cajas"><tr>
    <td><div class="caja">
        <h4>Receptor</h4>
        <table class="kv">
            <tr><td class="k">Nombre</td><td><b>{{ $p->receptor_nombre }}</b></td></tr>
            <tr><td class="k">RFC</td><td>{{ $p->receptor_rfc }}</td></tr>
            <tr><td class="k">Domicilio fiscal (CP)</td><td>{{ $p->receptor_cp }}</td></tr>
            <tr><td class="k">Régimen fiscal</td><td>{{ $regimenReceptor }}</td></tr>
            <tr><td class="k">Uso CFDI</td><td>{{ $uso }}</td></tr>
            @if ($p->periodicidad)<tr><td class="k">Información global</td><td>{{ $global }}</td></tr>@endif
        </table>
    </div></td>
    <td><div class="caja">
        <h4>Pago</h4>
        <table class="kv">
            <tr><td class="k">Método de pago</td><td>{{ $metodo }}</td></tr>
            <tr><td class="k">Forma de pago</td><td>{{ $forma }}</td></tr>
            <tr><td class="k">Moneda</td><td>{{ $p->moneda }}@if ($p->tipo_cambio) · tipo de cambio {{ number_format($p->tipo_cambio, 4) }}@endif</td></tr>
            <tr><td class="k">Condiciones</td><td>{{ $p->condiciones ?? '—' }}</td></tr>
            <tr><td class="k">Exportación</td><td>01 · No aplica</td></tr>
        </table>
    </div></td>
</tr></table>

<table class="conc">
    <thead><tr>
        <th style="width: 9%">Clave</th><th style="width: 7%" class="num">Cant.</th><th style="width: 9%">Unidad</th><th>Descripción</th>
        <th style="width: 11%" class="num">Valor unitario</th><th style="width: 9%" class="num">Descuento</th><th style="width: 12%" class="num">Importe</th>
    </tr></thead>
    <tbody>
    @foreach ($p->conceptos as $c)
        <tr>
            <td>{{ $c->clave_prod_serv }}@if ($c->no_identificacion)<div class="det">{{ $c->no_identificacion }}</div>@endif</td>
            <td class="num">{{ $cant($c->cantidad) }}</td>
            <td>{{ $c->clave_unidad }}@if ($c->unidad)<div class="det">{{ $c->unidad }}</div>@endif</td>
            <td>{!! nl2br(e($c->descripcion)) !!}
                <div class="det">Objeto {{ $c->objeto_imp }}@if ($c->objeto_imp === '02') · IVA {{ $c->iva === 'exento' ? 'exento' : (is_numeric($c->iva) ? number_format($c->iva * 100, 0).' %: '.$m($c->iva_importe) : '') }}@endif
                    @if ($c->ret_isr) · Ret. ISR {{ $m($c->ret_isr) }}@endif @if ($c->ret_iva) · Ret. IVA {{ $m($c->ret_iva) }}@endif</div></td>
            <td class="num">{{ $vu($c->valor_unitario) }}</td>
            <td class="num">{{ $c->descuento ? $m($c->descuento) : '' }}</td>
            <td class="num">{{ $m($c->importe) }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<table class="tot">
    <tr><td class="k">SUBTOTAL</td><td class="num">{{ $m($p->subtotal) }}</td></tr>
    @if ($p->descuento > 0)<tr><td class="k">DESCUENTO</td><td class="num">-{{ $m($p->descuento) }}</td></tr>@endif
    <tr><td class="k">TRASLADO IVA TASA 0.160000</td><td class="num">{{ $m($p->iva_16) }}</td></tr>
    @if ($p->iva_8 > 0)<tr><td class="k">TRASLADO IVA TASA 0.080000</td><td class="num">{{ $m($p->iva_8) }}</td></tr>@endif
    <tr><td class="k">TRASLADO IVA TASA 0.000000</td><td class="num">{{ $m(0) }}</td></tr>
    @if ($p->ret_isr > 0)<tr><td class="k">RETENCIÓN ISR</td><td class="num">-{{ $m($p->ret_isr) }}</td></tr>@endif
    @if ($p->ret_iva > 0)<tr><td class="k">RETENCIÓN IVA</td><td class="num">-{{ $m($p->ret_iva) }}</td></tr>@endif
    <tr class="final"><td class="k">TOTAL</td><td class="num"><b>{{ $m($p->total) }} {{ $p->moneda }}</b></td></tr>
</table>

@if ($p->observaciones)
    <div class="obs"><b>Observaciones:</b> {!! nl2br(e($p->observaciones)) !!}</div>
@endif
</body>
</html>
