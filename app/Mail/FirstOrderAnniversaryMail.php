<?php

namespace App\Mail;

use App\Automations\OptOutLink;
use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\RendersTemplateLayout;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\User;
use App\Services\BrandSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Aniversario da 1.ª compra (App\Automations\FirstOrderAnniversaryAutomation):
 * o "obrigado por continuares por aqui", o botao para a pagina inicial da
 * montra e a saida das ofertas, no rodape e no `List-Unsubscribe`. Sem
 * desconto.
 */
class FirstOrderAnniversaryMail extends Mailable
{
    use DeclaresEmailFamily, RendersTemplateLayout, UsesEmailTemplate;

    public function __construct(
        public User $user,
        /** Os anos desde a primeira compra (o passo da corrida). */
        public int $years,
        public string $shopUrl,
        public string $optOutUrl,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::CUSTOMER;
    }

    protected function emailKind(): string
    {
        return 'first_order_anniversary';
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

        return $this->layoutContent('mail.automations.first-order-anniversary', [
            'intro' => $prose['intro'],
            'outro' => $prose['outro'],
            'shopLink' => $this->link($this->shopUrl),
            'optOutFamily' => EmailFamily::CUSTOMER,
            'optOutLink' => $this->link($this->optOutUrl),
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    protected function layoutBlocks(): array
    {
        return [
            'title' => ['title' => __('emails.automations.first_order_anniversary.title')],
        ];
    }

    protected function templateKey(): string
    {
        return 'first_order_anniversary';
    }

    /** @return array<string, string> */
    protected function templateValues(): array
    {
        return [
            // O nome da conta (sem o que vem antes do @, que nao e um nome).
            'nome' => $this->user->givenName(),
            // "um ano" ou "N anos", na lingua do email.
            'anos' => trans_choice('emails.automations.first_order_anniversary.years', $this->years, ['count' => $this->years], $this->templateLocale()),
            'marca' => app(BrandSettings::class)->name(),
        ];
    }
}
