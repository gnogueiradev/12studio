<?php

namespace App\Email\Listeners;

use App\Email\EmailFamily;
use App\Models\OutboundEmail;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * O registo dos emails diretos (os que nao passam pela caixa de saida): uma
 * linha `sent` em `outbound_emails` por destinatario, com o Message-ID para
 * os avisos do servidor de email (bounces, queixas) a encontrarem.
 *
 * Fica de fora o que nao diz a familia (o reset da password), o que veio da
 * caixa de saida (a linha ja existe), o `internal` e a equipa.
 *
 * Nunca lanca: o email ja saiu, e um erro aqui fazia o worker repeti-lo.
 */
class RecordDirectMail
{
    public function handle(MessageSent $event): void
    {
        try {
            $this->record($event);
        } catch (Throwable $exception) {
            // Nem o email nem a mensagem do erro, que numa query o traz.
            Log::warning('Emails: um envio direto saiu mas nao ficou registado.', [
                'mailable' => $event->data['__laravel_mailable'] ?? null,
                'exception' => $exception::class,
            ]);
        }
    }

    private function record(MessageSent $event): void
    {
        $sent = $event->sent->getSymfonySentMessage();
        $message = $sent->getOriginalMessage();

        if (! $message instanceof Email) {
            return;
        }

        $headers = $message->getHeaders();

        if (! $headers->has(EmailFamily::HEADER) || $headers->has(EmailFamily::OUTBOX_HEADER)) {
            return;
        }

        $family = $headers->get(EmailFamily::HEADER)?->getBodyAsString();
        if ($family === null || $family === EmailFamily::INTERNAL) {
            return;
        }

        $kind = $headers->get(EmailFamily::KIND_HEADER)?->getBodyAsString() ?: 'unknown';
        $messageId = OutboundEmail::normalizeMessageId($sent->getMessageId());
        $now = now();

        foreach (DirectRecipients::of($message) as $email) {
            OutboundEmail::query()->create([
                'email' => $email,
                'family' => $family,
                'kind' => $kind,
                'status' => OutboundEmail::STATUS_SENT,
                'attempts' => 1,
                'sent_at' => $now,
                'provider_message_id' => $messageId,
            ]);
        }
    }
}
