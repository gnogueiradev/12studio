<?php

namespace App\Mail;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Newsletter\NewsletterRenderer;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Uma newsletter para um destinatario. O html e o texto ja vem prontos (os que
 * o envio congelou); aqui so se troca o marcador pelo link de saida desta
 * pessoa. Nao vai para a fila de proposito: o NewsletterSender e que a
 * controla, um email de cada vez, e regista o resultado de cada um.
 *
 * E marketing: leva a recusa de um clique no cabecalho (RFC 8058) e no rodape.
 */
class NewsletterMail extends Mailable
{
    use DeclaresEmailFamily;

    public function __construct(
        string $subject,
        public string $preheader,
        public string $issueHtml,
        public string $issueText,
        public string $unsubscribeUrl,
        public ?string $preferencesUrl = null,
    ) {
        $this->subject = $subject;
    }

    protected function emailFamily(): string
    {
        return EmailFamily::MARKETING;
    }

    protected function emailKind(): string
    {
        return 'newsletter';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) $this->subject);
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            ...$this->familyHeaders(),
            'List-Unsubscribe' => "<{$this->unsubscribeUrl}>",
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ]);
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->withUnsubscribeUrl($this->issueHtml),
            text: 'mail.newsletter.plain',
            with: ['body' => $this->withUnsubscribeUrl($this->issueText)],
        );
    }

    private function withUnsubscribeUrl(string $content): string
    {
        // Sem link de preferencias (o teste do admin, sem inscricao) fica o
        // endereco da loja, inerte como o de sair.
        return str_replace(
            [NewsletterRenderer::UNSUBSCRIBE_MARKER, NewsletterRenderer::PREFERENCES_MARKER],
            [$this->unsubscribeUrl, $this->preferencesUrl ?? rtrim((string) config('app.url'), '/').'/'],
            $content,
        );
    }
}
