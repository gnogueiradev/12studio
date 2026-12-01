<?php

namespace Tests\Feature\Email;

use App\Email\EmailFamily;
use App\Mail\Concerns\DeclaresEmailFamily;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Um email transacional de teste, sem template. `ShouldQueue` de proposito:
 * pela caixa de saida tem de sair na hora, nunca pela fila.
 */
class OutboxTestMail extends Mailable implements ShouldQueue
{
    use DeclaresEmailFamily, Queueable;

    protected function emailFamily(): string
    {
        return EmailFamily::TRANSACTIONAL;
    }

    protected function emailKind(): string
    {
        return 'outbox_test';
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Teste da caixa de saida');
    }

    public function content(): Content
    {
        return new Content(htmlString: '<p>Ola</p>');
    }
}
