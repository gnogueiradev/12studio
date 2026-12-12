<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\HasMailLocale;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Alguem tentou criar conta com um email que ja tem conta confirmada. O
 * "Criar conta" responde o mesmo a toda a gente; quem sabe e o dono do email,
 * por aqui: entra, ou define uma palavra-passe nova. Sem segredos no email.
 */
class CustomerAccountExistsMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, HasMailLocale, Queueable;

    public function __construct(
        public string $loginUrl,
        public string $recoverUrl,
    ) {}

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'customer_account_exists';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('emails.account_exists.subject', ['brand' => app(BrandSettings::class)->name()], $this->mailLocale()),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.customers.account-exists',
            with: [
                'loginUrl' => $this->loginUrl,
                'recoverUrl' => $this->recoverUrl,
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
