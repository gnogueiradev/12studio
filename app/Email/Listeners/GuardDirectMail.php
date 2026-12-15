<?php

namespace App\Email\Listeners;

use App\Email\EmailFamily;
use App\Email\Suppressions;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

/**
 * A supressao na hora de sair, para os emails que nao passam pela caixa de
 * saida: um email que esperou na fila e cancelado se entretanto o endereco
 * deu um hard bounce ou se queixou. O Laravel cancela o envio quando um
 * listener do `MessageSending` devolve `false`. Um email com varios
 * destinatarios e cancelado inteiro se um deles estiver bloqueado (hoje todos
 * os Mailables tem um so).
 *
 * Um `reminder` (o lembrete unico do carrinho) so sai pela caixa de saida,
 * onde o gate confere o aval da corrida (ReminderPermission): direto, nunca.
 *
 * Nunca devolve `true`: o `until` do dispatcher para no primeiro valor nao
 * nulo, e os outros listeners ficavam por correr.
 */
class GuardDirectMail
{
    public function __construct(private Suppressions $suppressions) {}

    /**
     * @return false|null
     */
    public function handle(MessageSending $event): ?bool
    {
        $headers = $event->message->getHeaders();

        // A caixa de saida: o gate ja decidiu sobre esta linha.
        if ($headers->has(EmailFamily::OUTBOX_HEADER)) {
            return null;
        }

        // Sem familia (o reset da password, um email avulso) conta como
        // transacional: so o hard bounce o bloqueia.
        $family = $headers->get(EmailFamily::HEADER)?->getBodyAsString() ?: EmailFamily::TRANSACTIONAL;

        // O interno nunca se bloqueia: nem se procura a equipa nem a supressao.
        if ($family === EmailFamily::INTERNAL) {
            return null;
        }

        // Sem corrida nao ha aval: um lembrete direto nunca sai.
        if ($family === EmailFamily::REMINDER) {
            $first = DirectRecipients::of($event->message)[0] ?? null;

            // Nem o email: a classe, a familia e o hash.
            Log::info('Emails: um lembrete fora da caixa de saida foi cancelado.', [
                'mailable' => $event->data['__laravel_mailable'] ?? null,
                'family' => $family,
                'email_hash' => $first === null ? null : Suppressions::hash($first),
            ]);

            return false;
        }

        foreach (DirectRecipients::of($event->message) as $email) {
            if ($this->suppressions->blocks($email, $family)) {
                // Nem o email: a classe, a familia e o hash.
                Log::info('Emails: um envio direto foi cancelado pela supressao.', [
                    'mailable' => $event->data['__laravel_mailable'] ?? null,
                    'family' => $family,
                    'email_hash' => Suppressions::hash($email),
                ]);

                return false;
            }
        }

        return null;
    }
}
