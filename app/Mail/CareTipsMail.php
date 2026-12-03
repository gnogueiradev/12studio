<?php

namespace App\Mail;

use App\Automations\OptOutLink;
use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\RendersTemplateLayout;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\Order;
use App\Services\BrandSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Os cuidados com a peca (App\Automations\CareTipsAutomation), uns dias
 * depois do envio. Os conselhos estao no template (o dono pode muda-los);
 * a saida das ofertas fica fixa, no rodape e no `List-Unsubscribe`.
 */
class CareTipsMail extends Mailable
{
    use DeclaresEmailFamily, RendersTemplateLayout, UsesEmailTemplate;

    public function __construct(
        public Order $order,
        public string $optOutUrl,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::CUSTOMER;
    }

    protected function emailKind(): string
    {
        return 'care_tips';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->templateSubject(),
        );
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            ...$this->familyHeaders(),
            ...OptOutLink::headers($this->link($this->optOutUrl)),
        ]);
    }

    public function content(): Content
    {
        $prose = $this->templateProse('intro', 'outro');

        return $this->layoutContent('mail.automations.care-tips', [
            'intro' => $prose['intro'],
            'outro' => $prose['outro'],
            'optOutFamily' => EmailFamily::CUSTOMER,
            'optOutLink' => $this->link($this->optOutUrl),
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    protected function layoutBlocks(): array
    {
        return [
            'title' => ['title' => __('emails.automations.care_tips.title')],
        ];
    }

    protected function templateKey(): string
    {
        return 'care_tips';
    }

    /** @return array<string, string> */
    protected function templateValues(): array
    {
        return [
            // O nome da conta (sem o que vem antes do @, que nao e um nome).
            'nome' => $this->order->user?->givenName() ?? '',
            'encomenda' => $this->order->order_number,
            'marca' => app(BrandSettings::class)->name(),
        ];
    }
}
