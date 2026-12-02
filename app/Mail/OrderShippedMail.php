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

class OrderShippedMail extends Mailable implements ShouldQueue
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
        return 'order_shipped';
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
            markdown: 'mail.orders.shipped',
            with: [
                'order' => $this->order,
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
                // Uma introducao sem o numero (ou apagada) nao o tira do email.
                'showOrderNumber' => ! str_contains($prose['intro']->plain, $this->order->order_number),
                'trackingUrl' => $this->order->tracking_url ? $this->link($this->order->tracking_url) : null,
            ],
        );
    }

    protected function templateKey(): string
    {
        return 'order_shipped';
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
