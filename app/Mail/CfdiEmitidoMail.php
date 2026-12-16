<?php

namespace App\Mail;

use App\Models\CfdiEmitido;
use App\Models\Empresa;
use App\Support\LectorCfdi;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Envío del XML y el PDF de un CFDI emitido a su cliente. */
class CfdiEmitidoMail extends Mailable
{
    public function __construct(public CfdiEmitido $cfdi, public Empresa $empresa, private ?string $xml, private string $pdf, private string $nombre, public ?string $mensaje = null) {}

    public function envelope(): Envelope
    {
        $tipo = LectorCfdi::TIPOS[$this->cfdi->tipo] ?? 'CFDI';

        return new Envelope(subject: "{$this->empresa->nombre_corto} · CFDI de {$tipo} {$this->cfdi->serieFolio()}".($this->cfdi->estado === 'cancelado' ? ' (cancelado)' : ''));
    }

    public function content(): Content
    {
        return new Content(view: 'correos.cfdi_emitido', with: ['tipo' => LectorCfdi::TIPOS[$this->cfdi->tipo] ?? 'CFDI']);
    }

    public function attachments(): array
    {
        return array_values(array_filter([
            $this->xml !== null ? Attachment::fromData(fn () => $this->xml, "{$this->nombre}.xml")->withMime('application/xml') : null,
            Attachment::fromData(fn () => $this->pdf, "{$this->nombre}.pdf")->withMime('application/pdf'),
        ]));
    }
}
