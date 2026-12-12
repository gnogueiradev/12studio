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
 * O link para confirmar uma conta criada na montra. Leva o segredo em claro, por isso a
 * fila guarda-o encriptado, como os emails das conversas.
 */
class CustomerRegistrationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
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
        return 'customer_registration';
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: __('emails.registration.subject', ['brand' => app(BrandSettings::class)->name()], $this->mailLocale()),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.customers.registration',
            with: [
                'url' => $this->url,
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
