<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\HasMailLocale;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * O link para entrar na conta de cliente. Leva o segredo em claro, por isso a
 * fila guarda-o encriptado, como os emails das conversas.
 */
class CustomerLoginLinkMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use DeclaresEmailFamily, HasMailLocale, Queueable;

    public function __construct(
        public string $url,
    ) {
        // O link so funciona depois do commit que guardou o token.
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'customer_login_link';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('emails.login_link.subject', ['brand' => app(BrandSettings::class)->name()], $this->mailLocale()),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.customers.login-link',
            with: [
                'url' => $this->url,
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
