<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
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
    use DeclaresEmailFamily, Queueable, SerializesModels, UsesEmailTemplate;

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
            subject: $this->templateSubject(),
        );
    }

    public function content(): Content
    {
        $prose = $this->templateProse('intro', 'outro');

        return new Content(
            markdown: 'mail.orders.payment-received',
            with: [
                'order' => $this->order,
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
                // Uma introducao sem o numero (ou apagada) nao o tira do email.
                'showOrderNumber' => ! str_contains($prose['intro']->plain, $this->order->order_number),
            ],
        );
    }

    protected function templateKey(): string
    {
        return 'order_payment_received';
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'nome' => $this->order->customer_name,
            'encomenda' => $this->order->order_number,
            'total' => MailFormat::money($this->order->total_cents, $this->mailLocale()),
            'marca' => app(BrandSettings::class)->name(),
        ];
    }
}
