<?php

namespace App\Newsletter;

use App\Alerts\SystemAlerts;
use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterSubscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * O envio da newsletter. Antes um email perdido do que um repetido.
 *
 * - `start` congela o conteudo e a lista de destinatarios.
 * - `sendBatch` corre a cada minuto (o `newsletter:send` do scheduler, nunca
 *   uma fila: o `--tries=3` do worker nunca pode repetir um envio) e manda ate
 *   `newsletter.per_minute` emails, um a um. Cada email e reservado de forma
 *   atomica antes de ir ao servidor; o que ficar reservado de um crash passa a
 *   `unknown` e nunca se reenvia.
 * - `retryFailed` repoe as que falharam de vez, e so essas.
 *
 * Nenhum erro de envio sobe nem vai ao report(): a mensagem de um SMTP traz
 * muitas vezes o email do destinatario, e o report() leva-a ao Discord. No
 * registo fica a linha, a classe do erro e o codigo.
 */
class NewsletterSender
{
    private const ALREADY_STARTED = 'Esta newsletter já saiu.';

    private const ANOTHER_SENDING = 'Já há uma newsletter a sair. Espera que acabe.';

    /** Recusas da sessao SMTP (autenticacao, servico), nao do destinatario: nao podem gastar a lista. */
    private const SERVER_SIDE_SMTP_CODES = [421, 530, 534, 535, 538];

    public function __construct(
        private NewsletterRenderer $renderer,
        private Subscriptions $subscriptions,
        private SystemAlerts $alerts,
    ) {}

    /**
     * Antes de perguntar seja o que for a quem carrega em "Enviar". O `start`
     * volta a verificar tudo dentro da transacao.
     *
     * @throws ValidationException
     */
    public function ensureCanStart(Newsletter $newsletter): void
    {
        if (! $newsletter->isEditable()) {
            throw ValidationException::withMessages(['newsletter' => self::ALREADY_STARTED]);
        }

        if ($this->anotherIsSending($newsletter)) {
            throw ValidationException::withMessages(['newsletter' => self::ANOTHER_SENDING]);
        }
    }

    /**
     * Carregar em "Enviar": o email monta-se uma vez, com os produtos e
     * precos deste instante, e entra uma linha por inscricao confirmada.
     *
     * @throws ValidationException
     */
    public function start(Newsletter $newsletter): void
    {
        DB::transaction(function () use ($newsletter): void {
            $now = CarbonImmutable::now();

            // Primeiro a escrita: num SQLite, a transacao fica com o lock de
            // escrita, e dois "Enviar" ao mesmo tempo passam um de cada vez.
            $claimed = Newsletter::query()
                ->whereKey($newsletter->id)
                ->where('status', Newsletter::STATUS_DRAFT)
                ->update(['status' => Newsletter::STATUS_SENDING, 'started_at' => $now, 'updated_at' => $now]);

            if ($claimed !== 1) {
                throw ValidationException::withMessages(['newsletter' => self::ALREADY_STARTED]);
            }

            if ($this->anotherIsSending($newsletter)) {
                throw ValidationException::withMessages(['newsletter' => self::ANOTHER_SENDING]);
            }

            $rendered = $this->renderer->render($newsletter);

            $recipients = 0;
            NewsletterSubscription::query()
                ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
                ->select('id')
                ->chunkById(500, function ($subscriptions) use ($newsletter, $now, &$recipients): void {
                    NewsletterDelivery::query()->insert($subscriptions->map(fn (NewsletterSubscription $subscription): array => [
                        'newsletter_id' => $newsletter->id,
                        'newsletter_subscription_id' => $subscription->id,
                        'status' => NewsletterDelivery::STATUS_QUEUED,
                        'attempts' => 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->all());

                    $recipients += $subscriptions->count();
                });

            $newsletter->forceFill([
                'status' => Newsletter::STATUS_SENDING,
                'html' => $rendered['html'],
                'text' => $rendered['text'],
                'recipients_count' => $recipients,
                'sent_count' => 0,
                'failed_count' => 0,
                'unknown_count' => 0,
                'started_at' => $now,
                'finished_at' => null,
            ])->save();
        });
    }

    /**
     * Uma corrida do scheduler. Nunca lanca por causa de um email.
     */
    public function sendBatch(): void
    {
        $this->markStaleAsUnknown();

        $newsletter = Newsletter::query()->where('status', Newsletter::STATUS_SENDING)->oldest('id')->first();

        if ($newsletter === null) {
            return;
        }

        $ids = $newsletter->deliveries()
            ->where('status', NewsletterDelivery::STATUS_QUEUED)
            ->orderBy('id')
            ->limit(max(1, (int) config('newsletter.per_minute')))
            ->pluck('id');

        foreach ($ids as $id) {
            if (! $this->deliver($newsletter, (int) $id)) {
                // Recusa temporaria: o servidor esta em baixo ou no limite.
                // Os outros esperam pelo proximo minuto sem gastar tentativas.
                break;
            }
        }

        $this->finishIfDone($newsletter);
    }

    /**
     * Repoe as linhas `failed` (e so essas: as `unknown` podem ter saido).
     * Uma newsletter que ja tinha acabado volta a sair.
     *
     * @throws ValidationException
     */
    public function retryFailed(Newsletter $newsletter): int
    {
        return DB::transaction(function () use ($newsletter): int {
            if ($this->anotherIsSending($newsletter)) {
                throw ValidationException::withMessages(['newsletter' => self::ANOTHER_SENDING]);
            }

            $requeued = $newsletter->deliveries()
                ->where('status', NewsletterDelivery::STATUS_FAILED)
                ->update([
                    'status' => NewsletterDelivery::STATUS_QUEUED,
                    'attempts' => 0,
                    'reserved_at' => null,
                    'updated_at' => now(),
                ]);

            if ($requeued > 0 && $newsletter->status === Newsletter::STATUS_SENT) {
                $newsletter->forceFill([
                    'status' => Newsletter::STATUS_SENDING,
                    'finished_at' => null,
                ])->save();
            }

            return $requeued;
        });
    }

    /**
     * Dias inteiros desde o ultimo envio de outra newsletter, ou null se nunca
     * saiu nenhuma.
     */
    public function daysSinceLastStart(Newsletter $newsletter): ?int
    {
        $last = Newsletter::query()
            ->whereKeyNot($newsletter->id)
            ->where('status', '!=', Newsletter::STATUS_DRAFT)
            ->whereNotNull('started_at')
            ->latest('started_at')
            ->value('started_at');

        if ($last === null) {
            return null;
        }

        return (int) CarbonImmutable::parse($last)->diffInDays(CarbonImmutable::now());
    }

    private function anotherIsSending(Newsletter $newsletter): bool
    {
        return Newsletter::query()
            ->whereKeyNot($newsletter->id)
            ->where('status', Newsletter::STATUS_SENDING)
            ->exists();
    }

    private function markStaleAsUnknown(): void
    {
        NewsletterDelivery::query()
            ->where('status', NewsletterDelivery::STATUS_SENDING)
            ->where('reserved_at', '<', now()->subMinutes((int) config('newsletter.stale_minutes')))
            ->update(['status' => NewsletterDelivery::STATUS_UNKNOWN, 'updated_at' => now()]);
    }

    /**
     * Um email. Devolve false numa recusa temporaria, para parar a corrida.
     */
    private function deliver(Newsletter $newsletter, int $deliveryId): bool
    {
        // A reserva: so uma corrida consegue passar esta linha de `queued` a
        // `sending`. Quem nao a conseguiu nao manda nada.
        $claimed = NewsletterDelivery::query()
            ->whereKey($deliveryId)
            ->where('status', NewsletterDelivery::STATUS_QUEUED)
            ->update([
                'status' => NewsletterDelivery::STATUS_SENDING,
                'reserved_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return true;
        }

        $delivery = NewsletterDelivery::query()->with('subscription')->findOrFail($deliveryId);
        $subscription = $delivery->subscription;

        if ($subscription === null || $subscription->status !== NewsletterSubscription::STATUS_CONFIRMED) {
            $delivery->forceFill(['status' => NewsletterDelivery::STATUS_SKIPPED])->save();

            return true;
        }

        try {
            Mail::to($subscription->email)->send(new NewsletterMail(
                $newsletter->subject,
                (string) $newsletter->preheader,
                (string) $newsletter->html,
                (string) $newsletter->text,
                $this->subscriptions->unsubscribeUrl($subscription),
            ));
        } catch (Throwable $exception) {
            return $this->failed($newsletter, $delivery, $exception);
        }

        // Fora do try de proposito: se isto falhar, o email ja saiu, e a
        // linha fica em `sending` ate passar a `unknown`. Nunca volta a fila.
        $delivery->forceFill([
            'status' => NewsletterDelivery::STATUS_SENT,
            'sent_at' => now(),
        ])->save();

        return true;
    }

    private function failed(Newsletter $newsletter, NewsletterDelivery $delivery, Throwable $exception): bool
    {
        $permanent = $this->isPermanent($exception);
        $giveUp = $permanent || $delivery->attempts >= (int) config('newsletter.max_attempts');

        $delivery->forceFill([
            'status' => $giveUp ? NewsletterDelivery::STATUS_FAILED : NewsletterDelivery::STATUS_QUEUED,
        ])->save();

        // Nem o email nem a mensagem do servidor, que muitas vezes o traz.
        Log::warning('Newsletter: um email nao saiu.', [
            'newsletter_id' => $newsletter->id,
            'delivery_id' => $delivery->id,
            'exception' => $exception::class,
            'code' => $exception->getCode(),
        ]);

        return $permanent;
    }

    /**
     * Uma recusa definitiva deste destinatario: o SMTP respondeu 5xx
     * (endereco recusado, caixa que nao existe) ou o endereco nem e valido. O
     * resto (4xx, ligacao recusada, timeout, autenticacao, o que nao se
     * conhece) tenta-se outra vez.
     */
    private function isPermanent(Throwable $exception): bool
    {
        if ($exception instanceof RfcComplianceException) {
            return true;
        }

        if (! $exception instanceof UnexpectedResponseException) {
            return false;
        }

        $code = (int) $exception->getCode();

        return $code >= 500 && $code < 600 && ! in_array($code, self::SERVER_SIDE_SMTP_CODES, true);
    }

    private function finishIfDone(Newsletter $newsletter): void
    {
        $unfinished = $newsletter->deliveries()
            ->whereIn('status', [NewsletterDelivery::STATUS_QUEUED, NewsletterDelivery::STATUS_SENDING])
            ->exists();

        if ($unfinished) {
            return;
        }

        $counts = $newsletter->deliveryCounts();

        $finished = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where('status', Newsletter::STATUS_SENDING)
            ->update([
                'status' => Newsletter::STATUS_SENT,
                'finished_at' => now(),
                'sent_count' => $counts['sent'],
                'failed_count' => $counts['failed'],
                'unknown_count' => $counts['unknown'],
                'updated_at' => now(),
            ]);

        if ($finished === 1) {
            $this->alerts->newsletterFinished($newsletter->subject, $counts['sent'], $counts['failed'], $counts['unknown']);
        }
    }
}
