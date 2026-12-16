<!DOCTYPE html>
<html lang="es">
<body style="margin:0;padding:24px;background:#f4f4f8;font-family:Arial,Helvetica,sans-serif;color:#1d1d24;">
<table role="presentation" width="100%" style="max-width:560px;margin:0 auto;background:#fff;border-radius:12px;border:1px solid #e6e6ee;">
    <tr><td style="padding:22px 26px;">
        <div style="font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:#6d5dfc;font-weight:bold;">{{ $empresa->razon_social }}</div>
        <h1 style="font-size:19px;margin:6px 0 14px;">CFDI de {{ mb_strtolower($tipo) }} {{ $cfdi->serieFolio() }}</h1>
        <p style="font-size:14px;line-height:1.5;margin:0 0 12px;">Estimado cliente, {{ $cfdi->receptor_nombre }}:</p>
        @if ($mensaje)<p style="font-size:14px;line-height:1.5;margin:0 0 12px;white-space:pre-line;">{{ $mensaje }}</p>@endif
        <p style="font-size:14px;line-height:1.5;margin:0 0 16px;">Le enviamos adjuntos el XML y la representación impresa (PDF) de su comprobante fiscal.@if ($cfdi->estado === 'cancelado') <b style="color:#dc2626;">Este CFDI está cancelado.</b>@endif</p>
        <table role="presentation" style="width:100%;font-size:13px;border-collapse:collapse;background:#f7f6ff;border-radius:8px;">
            <tr><td style="padding:8px 12px;color:#6b6b76;">Folio fiscal</td><td style="padding:8px 12px;font-family:monospace;">{{ $cfdi->uuid }}</td></tr>
            <tr><td style="padding:8px 12px;color:#6b6b76;">Fecha</td><td style="padding:8px 12px;">{{ $cfdi->fecha->format('d/m/Y') }}</td></tr>
            @if ($cfdi->tipo !== 'P')<tr><td style="padding:8px 12px;color:#6b6b76;">Total</td><td style="padding:8px 12px;font-weight:bold;">${{ number_format($cfdi->total, 2) }} {{ $cfdi->moneda }}</td></tr>@endif
        </table>
        <p style="font-size:12px;color:#8a8a94;margin:18px 0 0;">Emisor: {{ $empresa->razon_social }} · RFC {{ $empresa->rfc }}@if ($empresa->correo) · {{ $empresa->correo }}@endif</p>
    </td></tr>
</table>
</body>
</html>
