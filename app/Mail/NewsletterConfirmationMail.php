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
 * Confirmar a inscricao na newsletter. O link so mostra um botao: quem
 * confirma e o clique, e quem nao pediu ignora o email.
 */
class NewsletterConfirmationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $confirmUrl,
    ) {
        // A inscricao so existe depois do commit.
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Confirma a tua inscrição na newsletter');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'mail.newsletter.confirm',
            with: [
                'confirmUrl' => $this->confirmUrl,
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
