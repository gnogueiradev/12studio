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
 * O carrinho abandonado (App\Automations\AbandonedCartAutomation): o que
 * ficou no carrinho (nome, variante e quantidade, sem precos, que podem
 * mudar), o botao que o volta a encher e a saida da familia.
 *
 * A familia e a da corrida (`customer`, `marketing` ou `reminder`), e a saida
 * e a dela, no rodape e no `List-Unsubscribe`. O nome e o da conta; um
 * visitante (sem conta) vai sem nome, com a saudacao sem nome do motor.
 */
class AbandonedCartMail extends Mailable
{
    use DeclaresEmailFamily, RendersTemplateLayout, UsesEmailTemplate;

    /**
     * `customer`, `marketing` ou `reminder`, a da corrida. Com valor por omissao: ha quem
     * leia a familia sem passar pelo construtor (o DirectMailTest).
     */
    public string $family = EmailFamily::CUSTOMER;

    /**
     * @param  list<array{name: string, label: string|null, qty: int}>  $items  AbandonedCartAutomation::itemsOf
     */
    public function __construct(
        public ?User $user,
        public array $items,
        string $family,
        public string $recoverUrl,
        public string $optOutUrl,
        public ?string $preferencesUrl = null,
    ) {
        $this->family = $family;
    }

    protected function emailFamily(): string
    {
        return $this->family;
    }

    protected function emailKind(): string
    {
        return 'abandoned_cart';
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

        return $this->layoutContent('mail.automations.abandoned-cart', [
            'intro' => $prose['intro'],
            'outro' => $prose['outro'],
            // As linhas (`$items`, a do partial) vao pela propriedade publica.
            'recoverLink' => $this->link($this->recoverUrl),
            // Outro nome: as propriedades publicas do Mailable passam a vista por cima do `with`.
            'optOutFamily' => $this->family,
            'optOutLink' => $this->link($this->optOutUrl),
            // So o marketing escolhe temas; na pre-visualizacao fica inerte.
            'preferencesLink' => $this->family === EmailFamily::MARKETING
                ? $this->link($this->preferencesUrl ?? (string) config('app.url'))
                : null,
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    protected function layoutBlocks(): array
    {
        return [
            'title' => ['title' => __('emails.automations.abandoned_cart.title')],
        ];
    }

    protected function templateKey(): string
    {
        return 'abandoned_cart';
    }

    /** @return array<string, string> */
    protected function templateValues(): array
    {
        return [
            // O nome da conta (sem o que vem antes do @, que nao e um nome); sem conta, vazio.
            'nome' => $this->user?->givenName() ?? '',
            'marca' => app(BrandSettings::class)->name(),
        ];
    }
}
