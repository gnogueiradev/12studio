<?php

namespace App\Email\Webhooks;

use App\Email\Suppressions;
use App\Models\EmailSuppression;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use Illuminate\Support\Facades\Log;

/**
 * Os avisos de transacionais da Brevo (https://developers.brevo.com ->
 * transactional webhooks). Cada aviso traz `event`, `email` e `message-id`.
 *
 * So dois contam: o endereco que nao existe (hard_bounce, invalid_email) e a
 * queixa de spam. O resto (soft_bounce, blocked, delivered...) ignora-se.
 *
 * A supressao faz-se sempre pelo endereco. Marcar o `problem` na linha enviada
 * e um extra, que so acerta se o Message-ID que guardamos for o que a Brevo
 * devolve (o SMTP pode troca-lo pelo da fila do servidor).
 *
 * Nada aqui escreve o endereco no log.
 */
class BrevoEvents
{
    /** @var array<string, array{0: string, 1: string}> evento => [motivo da supressao, problem] */
    private const HANDLED = [
        'hard_bounce' => [EmailSuppression::REASON_HARD_BOUNCE, 'hard_bounce'],
        'invalid_email' => [EmailSuppression::REASON_HARD_BOUNCE, 'hard_bounce'],
        'spam' => [EmailSuppression::REASON_COMPLAINT, 'complaint'],
    ];

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * Um evento ou uma lista deles. O que vier torto salta-se.
     *
     * @param  array<mixed>  $payload
     */
    public function handle(array $payload): void
    {
        $events = array_is_list($payload) ? $payload : [$payload];

        foreach ($events as $event) {
            if (is_array($event)) {
                $this->handleOne($event);
            }
        }
    }

    /**
     * @param  array<mixed>  $event
     */
    private function handleOne(array $event): void
    {
        $name = $event['event'] ?? null;
        $email = $event['email'] ?? null;

        if (! is_string($name) || ! isset(self::HANDLED[$name]) || ! is_string($email)) {
            return;
        }

        if (trim($email) === '') {
            return;
        }

        [$reason, $problem] = self::HANDLED[$name];

        $this->suppressions->suppress($email, $reason, 'brevo');

        $messageId = is_string($event['message-id'] ?? null)
            ? OutboundEmail::normalizeMessageId($event['message-id'])
            : null;

        $marked = 0;
        // So marca a linha do proprio destinatario, e com um id plausivel.
        if ($messageId !== null && mb_strlen($messageId) <= 255) {
            $marked = OutboundEmail::query()
                ->where('provider_message_id', $messageId)
                ->where('email', PromoCode::normalizeEmail($email))
                // A queixa e mais forte: nao se sobrepoe com um hard_bounce.
                ->when($problem !== 'complaint', fn ($query) => $query->where(
                    fn ($inner) => $inner->whereNull('problem')->orWhere('problem', '!=', 'complaint')
                ))
                ->update(['problem' => $problem]);
        }

        Log::info('Aviso da Brevo tratado.', [
            'event' => $name,
            'email_hash' => Suppressions::hash($email),
            'marked' => $marked,
        ]);
    }
}
