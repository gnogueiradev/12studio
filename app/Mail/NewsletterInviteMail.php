<?php

namespace App\Mail;

use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * O convite unico a quem deixou o email na pagina "em breve": a loja abriu e
 * pode receber a newsletter. So o clique no botao inscreve.
 */
class NewsletterInviteMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $confirmUrl,
    ) {
        $this->afterCommit();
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
