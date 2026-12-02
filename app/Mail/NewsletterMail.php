<?php

namespace App\Mail;

use App\Automations\OptOutLink;
use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Newsletter\NewsletterRenderer;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;

/**
 * Uma campanha (a newsletter ou outro tipo) para um destinatario. O html e o
 * texto ja vem prontos (os que o envio congelou); aqui so se trocam os
 * marcadores pelos links desta pessoa. Nao vai para a fila de proposito: o
 * NewsletterSender e que a controla, um email de cada vez, e regista o
 * resultado de cada um.
 *
 * A familia e o `kind` sao os da linha (os do tipo). Com link de saida
 * (marketing, cliente) leva a recusa de um clique no cabecalho (RFC 8058) e
 * no rodape; sem ele (o aviso de servico, transacional), nenhuma das duas.
 */
class NewsletterMail extends Mailable
{
    use DeclaresEmailFamily;

    // Com valor fora do construtor: os testes leem os cabecalhos de uma
    // instancia sem construtor.
    public string $family = EmailFamily::MARKETING;

    public ?string $kind = null;

    public function __construct(
        string $subject,
        public string $preheader,
        public string $issueHtml,
        public string $issueText,
        public ?string $unsubscribeUrl,
        public ?string $preferencesUrl = null,
        string $family = EmailFamily::MARKETING,
        ?string $kind = null,
    ) {
        $this->subject = $subject;
        $this->family = $family;
        $this->kind = $kind;
    }

    protected function emailFamily(): string
    {
        return $this->family;
    }

    protected function emailKind(): string
    {
        return $this->kind ?? 'newsletter';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: (string) $this->subject);
    }

    public function headers(): Headers
    {
        return new Headers(text: [
            ...$this->familyHeaders(),
            ...OptOutLink::headers($this->unsubscribeUrl),
        ]);
    }

    public function content(): Content
    {
        return new Content(
            htmlString: $this->withLinks($this->issueHtml),
            text: 'mail.newsletter.plain',
            with: ['body' => $this->withLinks($this->issueText)],
        );
    }

    private function withLinks(string $content): string
    {
        // Sem link (o teste do admin sem inscricao, ou um tipo sem saida) fica
        // o endereco da loja, inerte; o rodape de um tipo sem saida nem traz
        // os marcadores.
        $shop = rtrim((string) config('app.url'), '/').'/';

        return str_replace(
            [NewsletterRenderer::UNSUBSCRIBE_MARKER, NewsletterRenderer::PREFERENCES_MARKER],
            [$this->unsubscribeUrl ?? $shop, $this->preferencesUrl ?? $shop],
            $content,
        );
    }
}
