<?php

namespace App\Mail;

use App\Services\BrandSettings;
use Illuminate\Mail\Mailables\Content;

/**
 * Para o cliente: a prova de que recebemos a declaracao de livre resolucao,
 * com o que ele escreveu e a data e hora a que chegou (Diretiva (UE)
 * 2023/2673). Sai logo, sem esperar pela loja.
 */
class WithdrawalReceivedMail extends ConversationMail
{
    protected function emailKind(): string
    {
        return 'withdrawal_received';
    }

    protected function subjectKey(): string
    {
        return 'store.mail.withdrawal_subject';
    }

    public function content(): Content
    {
        $details = (array) $this->conversation->details;

        return new Content(
            markdown: 'mail.conversations.withdrawal',
            with: [
                'conversation' => $this->conversation,
                'orderNumber' => (string) ($details['order_number'] ?? ''),
                'items' => (string) ($details['items'] ?? ''),
                'receivedAt' => $this->conversation->created_at
                    ->timezone((string) config('email.timezone'))
                    ->format('d/m/Y, H:i:s'),
                'url' => $this->url(),
                'brand' => app(BrandSettings::class)->name(),
            ],
        );
    }
}
