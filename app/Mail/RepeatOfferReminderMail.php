<?php

namespace App\Mail;

use App\Automations\WinBackAutomation;
use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Email\Locale\MailLocale;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\PromoCode;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * O lembrete da oferta para voltar a comprar, uns dias antes de o codigo
 * expirar. Como a oferta, leva a recusa de um clique no cabecalho (RFC 8058) e
 * no rodape, e da encomenda so o numero.
 *
 * O assunto, a introducao e o fecho vem do template; o codigo, o desconto com
 * a validade, o botao da loja e a recusa ficam fixos no Blade.
 */
class RepeatOfferReminderMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels, UsesEmailTemplate;

    public function __construct(
        public PromoCode $promoCode,
        public string $orderNumber,
        public string $unsubscribeUrl,
    ) {
        // O lembrete so fica marcado depois do commit.
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::CUSTOMER;
    }

    protected function emailKind(): string
    {
        return 'repeat_offer_reminder';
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
            'List-Unsubscribe' => '<'.$this->link($this->unsubscribeUrl).'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        $prose = $this->templateProse('intro', 'outro');

        return new Content(
            markdown: 'mail.promo.repeat-reminder',
            with: [
                'promoCode' => $this->promoCode,
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
                'shopUrl' => $this->link($this->shopUrl()),
                'mailLocale' => $this->mailLocale(),
                // Outro nome: as propriedades publicas do Mailable passam a vista por cima do `with`.
                'unsubscribeLink' => $this->link($this->unsubscribeUrl),
            ],
        );
    }

    protected function templateKey(): string
    {
        return 'repeat_offer_reminder';
    }

    /**
     * Sem o nome, como a oferta.
     *
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'encomenda' => $this->orderNumber,
            'codigo' => $this->promoCode->code,
            'valor' => MailFormat::percent($this->promoCode->value, $this->mailLocale()),
            'validade' => $this->promoCode->expires_at === null ? '' : MailFormat::date($this->promoCode->expires_at, $this->mailLocale()),
            'marca' => app(BrandSettings::class)->name(),
        ];
    }

    /** A pagina inicial, como na oferta (RepeatOfferMail). */
    private function shopUrl(): string
    {
        $locale = $this->mailLocale();

        return MailLocale::isDefault($locale) ? (string) config('app.url') : WinBackAutomation::shopUrl($locale);
    }
}
