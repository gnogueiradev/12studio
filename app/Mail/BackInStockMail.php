<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\ProductNames;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\RendersTemplateLayout;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\Variant;
use App\Services\BrandSettings;
use App\Shop\CartQuoter;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "Voltou ao stock" (App\Automations\BackInStockAutomation): a peca que a
 * pessoa pediu para ser avisada ja esta disponivel. Familia `request`: foi
 * pedido, so para esta peca, e gasta-se; sem a saida de um clique. O botao
 * para a pagina do produto e a linha do rodape ficam fixos no Blade.
 */
class BackInStockMail extends Mailable
{
    use DeclaresEmailFamily, RendersTemplateLayout, UsesEmailTemplate;

    public function __construct(
        public Variant $variant,
        public string $productUrl,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::REQUEST;
    }

    protected function emailKind(): string
    {
        return 'back_in_stock';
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

        return $this->layoutContent('mail.automations.back-in-stock', [
            'intro' => $prose['intro'],
            'outro' => $prose['outro'],
            'productLink' => $this->link($this->productUrl),
        ]);
    }

    /** @return array<string, array<string, mixed>> */
    protected function layoutBlocks(): array
    {
        return [
            'title' => ['title' => __('emails.automations.back_in_stock.title')],
        ];
    }

    protected function templateKey(): string
    {
        return 'back_in_stock';
    }

    /** @return array<string, string> */
    protected function templateValues(): array
    {
        return [
            'produto' => self::productName($this->variant, $this->mailLocale()),
            'marca' => app(BrandSettings::class)->name(),
        ];
    }

    /**
     * O nome do produto na lingua do email (o portugues, sem traducao), com a
     * variante entre parenteses (se a distinguir), essa em portugues.
     */
    public static function productName(Variant $variant, ?string $locale = null): string
    {
        $name = ProductNames::of($variant->product, $locale ?? (string) config('locales.default'));
        $label = CartQuoter::variantLabel($variant);

        return $label === null ? $name : "{$name} ({$label})";
    }
}
