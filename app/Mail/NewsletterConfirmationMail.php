<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\Concerns\UsesEmailTemplate;
use App\Services\BrandSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Confirmar a inscricao na newsletter. O link so mostra um botao: quem
 * confirma e o clique, e quem nao pediu ignora o email.
 * O link leva o segredo da confirmacao (7 dias) em claro, por isso a fila
 * e o failed_jobs guardam-no encriptado.
 *
 * O assunto, a introducao e o fecho vem do template; o botao e o prazo do
 * link ficam fixos no Blade.
 */
class NewsletterConfirmationMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use DeclaresEmailFamily, Queueable, SerializesModels, UsesEmailTemplate;

    /**
     * Uma so tentativa: um timeout depois de o servidor aceitar o DATA pode
     * ter entregado, e repetir era mandar o mesmo email outra vez.
     */
    public int $tries = 1;

    public function __construct(
        public string $confirmUrl,
    ) {
        // A inscricao so existe depois do commit.
        $this->afterCommit();
    }

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'newsletter_confirmation';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->templateSubject());
    }

    public function content(): Content
    {
        $prose = $this->templateProse('intro', 'outro');

        return new Content(
            markdown: 'mail.newsletter.confirm',
            with: [
                'intro' => $prose['intro'],
                'outro' => $prose['outro'],
                // Outro nome: as propriedades publicas do Mailable passam a vista por cima do `with`.
                'confirmLink' => $this->link($this->confirmUrl),
            ],
        );
    }

    protected function templateKey(): string
    {
        return 'newsletter_confirmation';
    }

    /**
     * @return array<string, string>
     */
    protected function templateValues(): array
    {
        return ['marca' => app(BrandSettings::class)->name()];
    }
}
