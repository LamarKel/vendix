<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\OrdenCompra;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** Orden de compra al proveedor, con el PDF adjunto. */
class OrdenCompraEnviada extends Mailable
{
    public function __construct(public OrdenCompra $orden, public string $mensaje = '') {}

    public function envelope(): Envelope
    {
        $empresa = $this->orden->empresa;

        return new Envelope(subject: "Orden de compra {$this->orden->numero} · ".($empresa->nombre_comercial ?: $empresa->razon_social));
    }

    public function content(): Content
    {
        return new Content(view: 'emails.orden-compra-enviada');
    }

    /** @return array<int, Attachment> */
    public function attachments(): array
    {
        $orden = $this->orden->loadMissing(['empresa', 'proveedor', 'detalles.producto', 'user', 'aprobadoPor']);
        $pdf = Pdf::loadView('ordenes-compra.pdf', ['orden' => $orden, 'empresa' => $orden->empresa]);

        return [Attachment::fromData(fn () => $pdf->output(), "OC-{$orden->numero}.pdf")->withMime('application/pdf')];
    }
}
