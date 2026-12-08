<?php

namespace App\Mail;

use App\Automations\OptOutLink;
use App\Automations\ReviewRequestAutomation;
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
 * O pedido de opiniao (App\Automations\ReviewRequestAutomation). O link das
 * opinioes le-se aqui, na hora de sair: com ele, o botao; sem ele, a linha
 * fixa "Basta responder a este email." Nunca ha premio por opinar.
 */
class ReviewRequestMail extends Mailable
{
    use DeclaresEmailFamily, RendersTemplateLayout, UsesEmailTemplate;

    public function __construct(
        public Order $order,
        public string $optOutUrl,
        public ?string $verifiedReviewUrl = null,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::CUSTOMER;
    }

    protected function emailKind(): string
    {
        return 'review_request';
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
        $reviewUrl = $this->verifiedReviewUrl ?? ReviewRequestAutomation::reviewUrl();

        return $this->layoutContent('mail.automations.review-request', [
            'intro' => $prose['intro'],
            'outro' => $prose['outro'],
            'reviewLink' => $reviewUrl === null ? null : $this->link($reviewUrl),
            'optOutFamily' => EmailFamily::CUSTOMER,
            'optOutLink' => $this->link($this->optOutUrl),
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    protected function layoutBlocks(): array
    {
        return [
            'title' => ['title' => __('emails.automations.review_request.title')],
        ];
    }

    protected function templateKey(): string
    {
        return 'review_request';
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
