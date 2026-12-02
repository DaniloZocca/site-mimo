<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class OrderShippedMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public Order $order
    ) {
        $this->order->loadMissing('items');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "📦 Sua peça MIMOO LAB (#{$this->order->order_number}) está a caminho!",
        );
    }

    public function content(): Content
    {
        // M-95: o Melhor Rastreio (do Melhor Envio) acha o pacote pelo código de qualquer transportadora (Correios, Jadlog, Loggi)
        $carrierTrackingUrl = $this->order->carrier_tracking_code
            ? 'https://www.melhorrastreio.com.br/rastreio/'.rawurlencode(trim((string) $this->order->carrier_tracking_code))
            : null;

        return new Content(
            view: 'emails.orders.shipped',
            with: [
                'order' => $this->order,
                'trackingUrl' => rtrim((string) config('app.frontend_url'), '/')."/?token={$this->order->tracking_token}",
                'carrierTrackingUrl' => $carrierTrackingUrl,
            ],
        );
    }

    /**
     * Get the attachments for the message.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [];
    }
}
