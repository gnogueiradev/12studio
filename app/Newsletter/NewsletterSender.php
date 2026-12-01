<?php

namespace App\Newsletter;

use App\Alerts\SystemAlerts;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxDelivery;
use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * O envio da newsletter. Antes um email perdido do que um repetido.
 *
 * - `start` congela o conteudo e a lista de destinatarios.
 * - `sendBatch` corre a cada minuto (o `newsletter:send` do scheduler, nunca
 *   uma fila: o `--tries=3` do worker nunca pode repetir um envio) e manda ate
 *   `newsletter.per_minute` emails, um a um, pelo `OutboxDelivery`. Cada email
 *   e reservado de forma atomica antes de ir ao servidor; o que ficar
 *   reservado de um crash passa a `unknown` e nunca se reenvia, como o que
 *   caiu depois de o servidor aceitar o DATA (pode ter sido entregue).
 * - Depois de reservado, cada email passa pelo `OutboxGate`: salta (com o
 *   `skip_reason`) ou espera ate `next_attempt_at` sem gastar tentativas.
 * - `retryFailed` repoe as que falharam de vez, e so essas.
 *
 * Nenhum erro de envio sobe nem vai ao report() (ver `OutboxDelivery`).
 */
class NewsletterSender
{
    private const ALREADY_STARTED = 'Esta newsletter já saiu.';

    private const ANOTHER_SENDING = 'Já há uma newsletter a sair. Espera que acabe.';

    /**
     * Mailers que nao mandam cada email uma so vez: o `log` e o `array` nao
     * entregam a ninguem, e o `failover` e o `roundrobin`, depois de um
     * timeout a seguir ao DATA, tentam o mesmo email no transporte seguinte.
     */
    private const MAILERS_UNFIT_TO_SEND = ['log', 'array', 'failover', 'roundrobin'];

    private const MAILER_UNFIT = 'O serviço de email não está configurado para a newsletter (MAIL_MAILER=%s). Escolhe um servidor de email no .env antes de enviar.';

    public function __construct(
        private NewsletterRenderer $renderer,
        private Subscriptions $subscriptions,
        private SystemAlerts $alerts,
        private OutboxDelivery $delivery,
    ) {}

    /**
     * Antes de perguntar seja o que for a quem carrega em "Enviar". O `start`
     * volta a verificar tudo dentro da transacao.
     *
     * @throws ValidationException
     */
    public function ensureCanStart(Newsletter $newsletter): void
    {
        $this->ensureMailerSendsOnce();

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
        $this->ensureMailerSendsOnce();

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
                ->select(['id', 'email'])
                ->chunkById(500, function ($subscriptions) use ($newsletter, $now, &$recipients): void {
                    OutboundEmail::query()->insert($subscriptions->map(fn (NewsletterSubscription $subscription): array => [
                        'email' => $subscription->email,
                        'family' => EmailFamily::MARKETING,
                        'kind' => OutboundEmail::KIND_NEWSLETTER,
                        'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
                        'source_id' => $newsletter->id,
                        'newsletter_subscription_id' => $subscription->id,
                        'status' => OutboundEmail::STATUS_QUEUED,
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
     *
     * Manda ate `$limit` emails (null: `newsletter.per_minute`; 0: so marca os
     * `unknown` e fecha a newsletter que ja acabou) e devolve quantas linhas
     * tratou.
     */
    public function sendBatch(?int $limit = null): int
    {
        $this->delivery->markStaleAsUnknown();

        $newsletter = Newsletter::query()->where('status', Newsletter::STATUS_SENDING)->oldest('id')->first();

        if ($newsletter === null) {
            return 0;
        }

        $limit = $limit === null ? max(1, (int) config('newsletter.per_minute')) : max(0, $limit);
        $handled = 0;

        if ($limit > 0) {
            // As que esperam (horas de silencio, limite diario) ficam de fora
            // ate chegar a hora delas.
            $ids = $newsletter->deliveries()
                ->where('status', OutboundEmail::STATUS_QUEUED)
                ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->orderBy('id')
                ->limit($limit)
                ->pluck('id');

            foreach ($ids as $id) {
                $handled++;

                if (! $this->deliver($newsletter, (int) $id)) {
                    // Recusa temporaria: o servidor esta em baixo ou no limite.
                    // Os outros esperam pelo proximo minuto sem gastar tentativas.
                    break;
                }
            }
        }

        $this->finishIfDone($newsletter);

        return $handled;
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
                ->where('status', OutboundEmail::STATUS_FAILED)
                ->update([
                    'status' => OutboundEmail::STATUS_QUEUED,
                    'attempts' => 0,
                    'reserved_at' => null,
                    'updated_at' => now(),
                ]);

            // Pela BD e nao pelo modelo: o envio pode ter acabado depois de
            // o modelo ser lido. Se ainda esta a sair, o fim (finishIfDone)
            // ve as linhas repostas e nao acaba.
            if ($requeued > 0) {
                Newsletter::query()
                    ->whereKey($newsletter->id)
                    ->where('status', Newsletter::STATUS_SENT)
                    ->update([
                        'status' => Newsletter::STATUS_SENDING,
                        'finished_at' => null,
                        'updated_at' => now(),
                    ]);
            }

            $newsletter->refresh();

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

    /**
     * Em producao, so por um servidor de email a serio, e um de cada vez.
     *
     * @throws ValidationException
     */
    private function ensureMailerSendsOnce(): void
    {
        if (! app()->isProduction()) {
            return;
        }

        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);

        if (in_array($mailer, self::MAILERS_UNFIT_TO_SEND, true) || in_array($transport, self::MAILERS_UNFIT_TO_SEND, true)) {
            throw ValidationException::withMessages(['send' => sprintf(self::MAILER_UNFIT, $mailer)]);
        }
    }

    private function anotherIsSending(Newsletter $newsletter): bool
    {
        return Newsletter::query()
            ->whereKeyNot($newsletter->id)
            ->where('status', Newsletter::STATUS_SENDING)
            ->exists();
    }

    /**
     * Um email, pelo `OutboxDelivery`. Devolve false numa recusa temporaria,
     * para parar a corrida.
     */
    private function deliver(Newsletter $newsletter, int $deliveryId): bool
    {
        return $this->delivery->deliver(
            $deliveryId,
            // Sem a inscricao nao ha link para sair.
            fn (OutboundEmail $row): ?string => $row->subscription === null ? GateDecision::REASON_NO_CONSENT : null,
            fn (OutboundEmail $row): NewsletterMail => new NewsletterMail(
                $newsletter->subject,
                (string) $newsletter->preheader,
                (string) $newsletter->html,
                (string) $newsletter->text,
                // A inscricao so da o link para sair; o email vai para o
                // endereco congelado na linha, o que o gate verificou.
                $this->subscriptions->unsubscribeUrl($row->subscription ?? throw new LogicException('Linha da newsletter sem inscricao.')),
            ),
            'Newsletter',
        );
    }

    /**
     * Acaba numa so instrucao, condicionada: so passa a `sent` se ainda esta
     * a sair e nao ha linhas por enviar. Um "Tentar outra vez os falhados"
     * a meio nunca deixa linhas na fila de uma newsletter acabada.
     */
    private function finishIfDone(Newsletter $newsletter): void
    {
        $finished = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where('status', Newsletter::STATUS_SENDING)
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('outbound_emails')
                ->where('outbound_emails.source_type', OutboundEmail::SOURCE_NEWSLETTER)
                ->where('outbound_emails.source_id', $newsletter->id)
                ->whereIn('outbound_emails.status', [OutboundEmail::STATUS_QUEUED, OutboundEmail::STATUS_SENDING]))
            ->update([
                'status' => Newsletter::STATUS_SENT,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        if ($finished !== 1) {
            return;
        }

        $counts = $newsletter->deliveryCounts();

        // Se entretanto um "Tentar outra vez os falhados" a pos de novo a
        // sair, os numeros e o aviso ficam para quando acabar a serio.
        $counted = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where('status', Newsletter::STATUS_SENT)
            ->update([
                'sent_count' => $counts['sent'],
                'failed_count' => $counts['failed'],
                'unknown_count' => $counts['unknown'],
            ]);

        if ($counted === 1) {
            $this->alerts->newsletterFinished($newsletter->subject, $counts['sent'], $counts['failed'], $counts['unknown']);
        }
    }
}
