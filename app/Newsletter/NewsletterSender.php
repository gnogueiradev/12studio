<?php

namespace App\Newsletter;

use App\Alerts\SystemAlerts;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxGate;
use App\Mail\NewsletterMail;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;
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
 *   `unknown` e nunca se reenvia, como o que caiu depois de o servidor aceitar
 *   o DATA (pode ter sido entregue).
 * - Depois de reservado, cada email passa pelo `OutboxGate`: salta (com o
 *   `skip_reason`) ou espera ate `next_attempt_at` sem gastar tentativas.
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

    /** Recusas da sessao SMTP (servico a fechar, autenticacao), nao do destinatario: nao podem gastar a lista. */
    private const SERVER_SIDE_SMTP_CODES = [421, 530, 534, 535, 538];

    /** O destinatario recusado de vez: `failed`. */
    private const ERROR_PERMANENT = 'permanent';

    /** O destinatario recusado por agora (4xx, o desconhecido): conta para as tentativas. */
    private const ERROR_TEMPORARY = 'temporary';

    /** O servidor em baixo ou a sessao recusada: volta a fila sem gastar tentativas. */
    private const ERROR_SESSION = 'session';

    /**
     * A ligacao caiu (ou o servidor nao respondeu) depois de aceitar o DATA:
     * o email pode ter sido entregue. `unknown`, e nunca volta a fila.
     */
    private const ERROR_UNCERTAIN = 'uncertain';

    /**
     * A resposta 354 ao DATA, na conversa que o SmtpTransport junta ao erro
     * (getDebug): "[data] < 354 End data with ...".
     */
    private const DATA_ACCEPTED = '/\] < 354(?!\d)/';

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
        private OutboxGate $gate,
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
     */
    public function sendBatch(): void
    {
        $this->markStaleAsUnknown();

        $newsletter = Newsletter::query()->where('status', Newsletter::STATUS_SENDING)->oldest('id')->first();

        if ($newsletter === null) {
            return;
        }

        // As que esperam (horas de silencio, limite diario) ficam de fora
        // ate chegar a hora delas.
        $ids = $newsletter->deliveries()
            ->where('status', OutboundEmail::STATUS_QUEUED)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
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
     * Para toda a caixa de saida, nao so a newsletter: uma linha reservada ha
     * mais de `newsletter.stale_minutes` pode ter saido e nunca se reenvia.
     */
    private function markStaleAsUnknown(): void
    {
        OutboundEmail::query()
            ->where('status', OutboundEmail::STATUS_SENDING)
            ->where('reserved_at', '<', now()->subMinutes((int) config('newsletter.stale_minutes')))
            ->update(['status' => OutboundEmail::STATUS_UNKNOWN, 'updated_at' => now()]);
    }

    /**
     * Um email. Devolve false numa recusa temporaria, para parar a corrida.
     */
    private function deliver(Newsletter $newsletter, int $deliveryId): bool
    {
        // A reserva: so uma corrida consegue passar esta linha de `queued` a
        // `sending`. Quem nao a conseguiu nao manda nada.
        $claimed = OutboundEmail::query()
            ->whereKey($deliveryId)
            ->where('status', OutboundEmail::STATUS_QUEUED)
            ->update([
                'status' => OutboundEmail::STATUS_SENDING,
                'reserved_at' => now(),
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => now(),
            ]);

        if ($claimed !== 1) {
            return true;
        }

        $delivery = OutboundEmail::query()->with('subscription')->findOrFail($deliveryId);
        $subscription = $delivery->subscription;

        // As regras na hora de sair: quem saiu da newsletter (ou foi
        // suprimido) depois do "Enviar" salta; fora de horas ou com o email
        // do dia ja dado, espera. Sem a inscricao nao ha link para sair.
        try {
            $decision = $subscription === null
                ? GateDecision::skip(GateDecision::REASON_NO_CONSENT)
                : $this->gate->check($delivery, CarbonImmutable::now());
        } catch (Throwable $exception) {
            // Nada saiu: a linha volta a fila com a tentativa devolvida, em
            // vez de ficar em `sending` e passar a `unknown`. A corrida para
            // (uma BD bloqueada nao melhora no email seguinte).
            $this->release($delivery, [
                'status' => OutboundEmail::STATUS_QUEUED,
                'attempts' => DB::raw('attempts - 1'),
                'reserved_at' => null,
            ]);

            Log::warning('Newsletter: o gate falhou, o email volta a fila.', [
                'newsletter_id' => $newsletter->id,
                'delivery_id' => $delivery->id,
                'exception' => $exception::class,
            ]);

            return false;
        }

        if ($subscription === null || $decision->action !== GateDecision::SEND) {
            $this->release($delivery, $decision->action === GateDecision::DEFER
                // Esperar nao e tentar: a tentativa que a reserva contou e
                // devolvida, e a corrida segue com a seguinte.
                ? [
                    'status' => OutboundEmail::STATUS_QUEUED,
                    'attempts' => DB::raw('attempts - 1'),
                    'reserved_at' => null,
                    'next_attempt_at' => $decision->until,
                ]
                : ['status' => OutboundEmail::STATUS_SKIPPED, 'skip_reason' => $decision->reason]);

            return true;
        }

        try {
            // Dentro do try: um erro a montar o email (o link de saida
            // assinado) passa pelo failed() como os outros, e a linha nunca
            // fica presa em `sending`.
            $mail = new NewsletterMail(
                $newsletter->subject,
                (string) $newsletter->preheader,
                (string) $newsletter->html,
                (string) $newsletter->text,
                $this->subscriptions->unsubscribeUrl($subscription),
            );

            // A marca da caixa de saida: o gate ja decidiu e a linha ja
            // existe, por isso os listeners dos emails diretos
            // (GuardDirectMail, RecordDirectMail) deixam-no passar sem o
            // registar outra vez. So conta a presenca: o valor nao leva o id
            // da linha, que e sequencial, a quem recebe.
            $mail->withSymfonyMessage(fn (Email $message) => $message->getHeaders()
                ->addTextHeader(EmailFamily::OUTBOX_HEADER, '1'));

            // Para o endereco congelado na linha, o que o gate verificou; a
            // inscricao so da o link para sair.
            $sent = Mail::to($delivery->email)->send($mail);
        } catch (Throwable $exception) {
            return $this->failed($newsletter, $delivery, $exception);
        }

        // Fora do try de proposito: se isto falhar, o email ja saiu, e a
        // linha fica em `sending` ate passar a `unknown`. Nunca volta a fila.
        // O Message-ID e o que os avisos do servidor (bounces, queixas) trazem.
        $delivery->forceFill([
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => now(),
            'provider_message_id' => OutboundEmail::normalizeMessageId($sent?->getSymfonySentMessage()->getMessageId()),
        ])->save();

        return true;
    }

    /**
     * Larga a reserva desta corrida, e so se ainda e dela.
     *
     * @param  array<string, mixed>  $values
     */
    private function release(OutboundEmail $delivery, array $values): void
    {
        OutboundEmail::query()
            ->whereKey($delivery->id)
            ->where('status', OutboundEmail::STATUS_SENDING)
            ->update([...$values, 'updated_at' => now()]);
    }

    /**
     * Devolve false para parar a corrida: so uma recusa definitiva deste
     * destinatario deixa seguir para o proximo.
     */
    private function failed(Newsletter $newsletter, OutboundEmail $delivery, Throwable $exception): bool
    {
        $kind = $this->classify($exception);

        $status = match (true) {
            $kind === self::ERROR_UNCERTAIN => OutboundEmail::STATUS_UNKNOWN,
            $kind === self::ERROR_PERMANENT => OutboundEmail::STATUS_FAILED,
            $kind === self::ERROR_TEMPORARY && $delivery->attempts >= (int) config('newsletter.max_attempts') => OutboundEmail::STATUS_FAILED,
            default => OutboundEmail::STATUS_QUEUED,
        };

        // So se ainda esta reservada por esta corrida. Um erro da sessao nao
        // e culpa do destinatario: a tentativa que a reserva contou e
        // devolvida, e nunca chega a `failed` por tentativas.
        OutboundEmail::query()
            ->whereKey($delivery->id)
            ->where('status', OutboundEmail::STATUS_SENDING)
            ->update([
                'status' => $status,
                ...($kind === self::ERROR_SESSION ? ['attempts' => DB::raw('attempts - 1')] : []),
                'updated_at' => now(),
            ]);

        // Nem o email nem a mensagem do servidor, que muitas vezes o traz.
        Log::warning('Newsletter: um email nao saiu.', [
            'newsletter_id' => $newsletter->id,
            'delivery_id' => $delivery->id,
            'exception' => $exception::class,
            'code' => $exception->getCode(),
            'kind' => $kind,
        ]);

        return $kind === self::ERROR_PERMANENT;
    }

    /**
     * - definitiva: o SMTP recusou este destinatario com um 5xx (endereco
     *   recusado, caixa que nao existe), ou o endereco nem e valido;
     * - incerta: um erro de transporte sem codigo SMTP (timeout, ligacao
     *   caida, resposta vazia) depois de o servidor aceitar o DATA. A
     *   mensagem ja la estava: pode ter sido entregue;
     * - da sessao: um codigo de SERVER_SIDE_SMTP_CODES, ou um erro de
     *   transporte sem codigo SMTP antes do DATA (ligacao recusada, TLS,
     *   autenticacao, timeout), ou sem conversa nenhuma;
     * - temporaria: um 4xx deste destinatario, ou o que nao se conhece.
     */
    private function classify(Throwable $exception): string
    {
        if ($exception instanceof RfcComplianceException) {
            return self::ERROR_PERMANENT;
        }

        if (! $exception instanceof TransportExceptionInterface) {
            return self::ERROR_TEMPORARY;
        }

        $code = $exception instanceof UnexpectedResponseException ? (int) $exception->getCode() : 0;

        if ($code === 0 && preg_match(self::DATA_ACCEPTED, $exception->getDebug()) === 1) {
            return self::ERROR_UNCERTAIN;
        }

        if ($code < 400 || $code >= 600 || in_array($code, self::SERVER_SIDE_SMTP_CODES, true)) {
            return self::ERROR_SESSION;
        }

        return $code >= 500 ? self::ERROR_PERMANENT : self::ERROR_TEMPORARY;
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
