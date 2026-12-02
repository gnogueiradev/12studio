<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Models\PromoCode;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Ao contrario dos outros, nao vai para a fila: quem o manda ja e um job, e uma
 * falha tem de voltar a ele para as tentativas contarem.
 *
 * O assunto, a introducao e o fecho vem do template; o codigo e as condicoes
 * (com a validade) ficam fixos no Blade.
 */
class WelcomePromoCodeMail extends Mailable
{
    use DeclaresEmailFamily, UsesEmailTemplate;

    public function __construct(
        public PromoCode $promoCode,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::REQUEST;
    }

    protected function emailKind(): string
    {
        return 'welcome_promo_code';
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
            markdown: 'mail.promo.welcome',
            with: [
                'promoCode' => $this->promoCode,
                'mailLocale' => $this->mailLocale(),
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
            ],
        );
    }

    protected function templateKey(): string
    {
        return 'welcome_promo_code';
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return [
            'codigo' => $this->promoCode->code,
            'valor' => MailFormat::money($this->promoCode->value, $this->mailLocale()),
            'validade' => $this->promoCode->expires_at === null ? '' : MailFormat::date($this->promoCode->expires_at, $this->mailLocale()),
        ];
    }
}
