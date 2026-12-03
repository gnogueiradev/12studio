<?php

namespace App\Mail;

use App\Automations\OptOutLink;
use App\Email\EmailFamily;
use App\Email\Locale\ProductNames;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\RendersTemplateLayout;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\Checkout;
use App\Services\BrandSettings;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * O pagamento abandonado (App\Automations\AbandonedPaymentAutomation): o que
 * ficou no checkout (nome, variante e quantidade, sem precos, que podem ter
 * mudado), o botao que volta a encher o carrinho e a saida da familia.
 *
 * A familia e a da corrida (`customer` ou `marketing`, regra D1(a)), e a
 * saida e a dela: a das ofertas ou a da newsletter, no rodape e no
 * `List-Unsubscribe`. Sem nome: foi escrito por quem comprou e o email pode
 * nao ser dele.
 */
class AbandonedPaymentMail extends Mailable
{
    use DeclaresEmailFamily, RendersTemplateLayout, UsesEmailTemplate;

    /**
     * `customer` ou `marketing`, a da corrida. Com valor por omissao: ha quem
     * leia a familia sem passar pelo construtor (o DirectMailTest).
     */
    public string $family = EmailFamily::CUSTOMER;

    public function __construct(
        public Checkout $checkout,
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
        return 'abandoned_payment';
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

        return $this->layoutContent('mail.automations.abandoned-payment', [
            'intro' => $prose['intro'],
            'outro' => $prose['outro'],
            'items' => $this->items(),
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
            'title' => ['title' => __('emails.automations.abandoned_payment.title')],
        ];
    }

    protected function templateKey(): string
    {
        return 'abandoned_payment';
    }

    /** @return array<string, string> */
    protected function templateValues(): array
    {
        return [
            'marca' => app(BrandSettings::class)->name(),
        ];
    }

    /**
     * As linhas do checkout, so o que se ve: nome, variante e quantidade.
     *
     * @return list<array{name: string, label: string|null, qty: int}>
     */
    private function items(): array
    {
        $items = [];

        foreach ($this->checkout->items_snapshot as $line) {
            $label = $line['variant_label'] ?? null;

            $variantId = $line['variant_id'] ?? null;

            $items[] = [
                // O nome registado no checkout, traduzido se o produto ainda existir.
                'name' => ProductNames::recorded((string) ($line['product_name'] ?? ''), is_numeric($variantId) ? (int) $variantId : null, $this->mailLocale()),
                'label' => is_string($label) && $label !== '' ? $label : null,
                'qty' => (int) ($line['qty'] ?? 1),
            ];
        }

        return $items;
    }
}
