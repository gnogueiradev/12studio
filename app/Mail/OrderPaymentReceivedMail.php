<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Models\Order;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * O pagamento que chegou depois da encomenda (o Multibanco pago dias depois
 * da referencia). O cliente so tinha o email de "falta o pagamento".
 */
class OrderPaymentReceivedMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels;

    public function __construct(
        public Order $order,
    ) {
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'order_payment_received';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Pagamento recebido: encomenda {$this->order->order_number}",
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.orders.payment-received',
            with: [
                'order' => $this->order,
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
