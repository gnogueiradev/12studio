<?php

namespace App\Mail;

use App\Automations\OptOutLink;
use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\User;
use App\Services\BrandSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * "Viu e nao comprou" (App\Automations\BrowseAbandonmentAutomation): as
 * pecas que o cliente viu (imagem, nome e preco "desde"), o botao para a
 * loja e a saida da familia. Sem desconto.
 *
 * A familia e a da corrida (`customer` ou `marketing`, regra D1(a)), e a
 * saida e a dela, no rodape e no `List-Unsubscribe`. O nome e o da conta.
 */
class BrowseAbandonmentMail extends Mailable
{
    use DeclaresEmailFamily, UsesEmailTemplate;

    /** `customer` ou `marketing`, a da corrida. */
    public string $family = EmailFamily::CUSTOMER;

    /**
     * @param  list<array{name: string, url: string, image: string|null, price: string}>  $products  BrowseAbandonmentAutomation::items
     */
    public function __construct(
        public User $user,
        public array $products,
        string $family,
        public string $shopUrl,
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
        return 'browse_abandonment';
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

        return new Content(
            markdown: 'mail.automations.browse-abandonment',
            with: [
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
                'items' => array_map(fn (array $product): array => [
                    ...$product,
                    'url' => $this->link($product['url']),
                ], $this->products),
                'shopLink' => $this->link($this->shopUrl),
                // Outro nome: as propriedades publicas do Mailable passam a vista por cima do `with`.
                'optOutFamily' => $this->family,
                'optOutLink' => $this->link($this->optOutUrl),
                // So o marketing escolhe temas; na pre-visualizacao fica inerte.
                'preferencesLink' => $this->family === EmailFamily::MARKETING
                    ? $this->link($this->preferencesUrl ?? (string) config('app.url'))
                    : null,
            ],
        );
    }

    protected function templateKey(): string
    {
        return 'browse_abandonment';
    }

    /** @return array<string, string> */
    protected function templateValues(): array
    {
        return [
            'nome' => $this->user->givenName(),
            'marca' => app(BrandSettings::class)->name(),
        ];
    }
}
