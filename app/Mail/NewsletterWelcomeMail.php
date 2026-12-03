<?php

namespace App\Mail;

use App\Automations\NewsletterWelcomeAutomation;
use App\Automations\OptOutLink;
use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\RendersTemplateLayout;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Services\BrandSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * As boas-vindas da newsletter (App\Automations\NewsletterWelcomeAutomation):
 * no passo 1, a historia da loja; no passo 2, ate 4 pecas da montra (as mais
 * vendidas, ou as mais recentes), so com o nome e o link, sem precos nem
 * codigos. O botao para a loja e a saida da newsletter (com o centro de
 * preferencias) ficam fixos no Blade e no `List-Unsubscribe`.
 */
class NewsletterWelcomeMail extends Mailable
{
    use DeclaresEmailFamily, RendersTemplateLayout, UsesEmailTemplate;

    /**
     * @param  list<array{name: string, url: string}>  $products  NewsletterWelcomeAutomation::products
     */
    public function __construct(
        public int $step,
        public array $products,
        public bool $bestSellers,
        public string $shopUrl,
        public string $optOutUrl,
        public ?string $preferencesUrl = null,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::MARKETING;
    }

    /**
     * O nome da classe, como nos outros (os dois passos sao o mesmo email);
     * o template e que muda por passo (`templateKey`).
     */
    protected function emailKind(): string
    {
        return 'newsletter_welcome';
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

        return $this->layoutContent('mail.automations.newsletter-welcome', [
            'intro' => $prose['intro'],
            'outro' => $prose['outro'],
            'showProducts' => $this->step === NewsletterWelcomeAutomation::STEP_BEST_SELLERS,
            // Outros nomes: as propriedades publicas do Mailable passam a vista por cima do `with`.
            'productLinks' => array_map(
                fn (array $product): array => ['name' => $product['name'], 'url' => $this->link($product['url'])],
                $this->products,
            ),
            'shopLink' => $this->link($this->shopUrl),
            'optOutFamily' => EmailFamily::MARKETING,
            'optOutLink' => $this->link($this->optOutUrl),
            // Na pre-visualizacao fica inerte.
            'preferencesLink' => $this->link($this->preferencesUrl ?? (string) config('app.url')),
        ]);
    }

    /**
     * O titulo de hoje: a historia no passo 1; no 2, os mais vendidos (ou as
     * pecas, quando sao as mais recentes). Na lingua em que o email se monta.
     */
    public static function title(bool $showProducts, bool $bestSellers): string
    {
        if (! $showProducts) {
            return (string) __('emails.automations.newsletter_welcome.story');
        }

        return (string) ($bestSellers
            ? __('emails.automations.newsletter_welcome.best_sellers')
            : __('emails.automations.newsletter_welcome.products'));
    }

    /** @return array<string, array<string, mixed>> */
    protected function layoutBlocks(): array
    {
        return [
            'title' => ['title' => self::title($this->step === NewsletterWelcomeAutomation::STEP_BEST_SELLERS, $this->bestSellers)],
        ];
    }

    protected function templateKey(): string
    {
        return $this->step === NewsletterWelcomeAutomation::STEP_BEST_SELLERS ? 'newsletter_welcome_2' : 'newsletter_welcome_1';
    }

    /** @return array<string, string> */
    protected function templateValues(): array
    {
        return [
            'marca' => app(BrandSettings::class)->name(),
        ];
    }
}
