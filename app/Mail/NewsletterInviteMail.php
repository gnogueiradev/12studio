<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * O convite unico a quem deixou o email na pagina "em breve": a loja abriu e
 * pode receber a newsletter. So o clique no botao inscreve.
 * O link leva o segredo da confirmacao (7 dias) em claro, por isso a fila
 * e o failed_jobs guardam-no encriptado.
 */
class NewsletterInviteMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels;

    /**
     * Uma so tentativa: um timeout depois de o servidor aceitar o DATA pode
     * ter entregado, e repetir era mandar o mesmo email outra vez.
     */
    public int $tries = 1;

    public function __construct(
        public string $confirmUrl,
    ) {
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::REQUEST;
    }

    protected function emailKind(): string
    {
        return 'newsletter_invite';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'A loja abriu: queres receber as novidades?');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.newsletter.invite',
            with: [
                'confirmUrl' => $this->confirmUrl,
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
