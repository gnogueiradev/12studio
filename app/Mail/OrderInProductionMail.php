<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\Order;
use App\Services\BrandSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * O aviso de que a encomenda ja esta a ser feita (o primeiro item foi para a
 * impressora: App\Automations\OrderInProductionAutomation). Transacional,
 * sem promocao; sai pela caixa de saida, com `sendNow()`.
 */
class OrderInProductionMail extends Mailable
{
    use DeclaresEmailFamily, UsesEmailTemplate;

    public function __construct(
        public Order $order,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'order_in_production';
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
            markdown: 'mail.orders.in-production',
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
        return 'order_in_production';
    }

    /**
     * O nome como no pagamento recebido (o da encomenda).
     *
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
