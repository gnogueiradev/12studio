<?php

namespace App\Email;

use App\Email\Templates\EmailTemplates;
use App\Email\Tracking\TrackedLinks;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;

/**
 * O envio de uma linha da caixa de saida, igual para a newsletter e para as
 * automacoes. Antes um email perdido do que um repetido:
 *
 * 1. a reserva atomica (`queued` -> `sending`, com mais uma tentativa): so uma
 *    corrida a consegue, quem nao a conseguiu nao manda nada;
 * 2. o `OutboxGate` e, se o gate nao saltou, o `$check` de quem manda;
 * 3. esperar devolve a tentativa e poe `next_attempt_at`; saltar grava o
 *    `skip_reason`. Se o gate ou o `$check` rebentarem, a linha volta a fila
 *    daqui a `BACKOFF_MINUTES`, com a tentativa gasta;
 * 4. o email monta-se e sai com `sendNow` (nunca `send`: um Mailable
 *    `ShouldQueue` iria para a fila, e o `--tries=3` do worker podia
 *    repeti-lo), para o endereco congelado na linha;
 * 5. `sent`, com o Message-ID e a versao do template gravado.
 *
 * Nada sobe do `deliver()`: nem um erro de envio, nem uma escrita na BD que
 * falhe (uma BD bloqueada), e a corrida para. Uma escrita que falha depois
 * da reserva deixa a linha em `sending` ate passar a `unknown` (nunca se
 * repete). Nenhum erro de envio vai ao report(): a mensagem de um SMTP traz
 * muitas vezes o email do destinatario, e o report() leva-a ao Discord. No
 * registo fica a linha, a classe do erro e o codigo. So os erros a montar a
 * mensagem (um template partido) vao ao report(), um aviso por corrida com a
 * conta e a classe (`deliverAll`).
 */
class OutboxDelivery
{
    /** Recusas da sessao SMTP (servico a fechar, autenticacao), nao do destinatario: nao podem gastar a lista. */
    private const SERVER_SIDE_SMTP_CODES = [421, 530, 534, 535, 538];

    /** O destinatario recusado de vez: `failed`. */
    private const ERROR_PERMANENT = 'permanent';

    /** O destinatario recusado por agora (4xx, o desconhecido): conta para as tentativas. */
    private const ERROR_TEMPORARY = 'temporary';

    /** O servidor em baixo ou a sessao recusada: volta a fila sem gastar tentativas. */
    private const ERROR_SESSION = 'session';

    /**
     * Um erro deste email, nao do servidor (montar o email, o template): conta
     * para as tentativas, espera `BACKOFF_MINUTES` e a corrida segue.
     */
    private const ERROR_MESSAGE = 'message';

    /**
     * Quanto espera uma linha cujo gate, `$check` ou email rebentou: sem isto
     * voltava a ser a primeira da fila no minuto seguinte, e um erro que se
     * repete travava as outras para sempre.
     */
    private const BACKOFF_MINUTES = 5;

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

    /**
     * Erros a montar a mensagem seguidos que param a corrida: um template
     * partido gastava uma tentativa a cada linha da fila em cada minuto, e
     * acabava com a fila toda em `failed`.
     */
    private const MAX_MESSAGE_ERRORS_IN_A_ROW = 5;

    public function __construct(
        private OutboxGate $gate,
        private EmailTemplates $templates,
        private TrackedLinks $links,
    ) {}

    /**
     * Em producao, a caixa de saida so sai por um servidor de email a serio,
     * e um de cada vez. Fora de producao (local, testes) qualquer um serve.
     */
    public function mailerSendsOnce(): bool
    {
        if (! app()->isProduction()) {
            return true;
        }

        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);

        return ! in_array($mailer, self::MAILERS_UNFIT_TO_SEND, true)
            && ! in_array($transport, self::MAILERS_UNFIT_TO_SEND, true);
    }

    /**
     * Para toda a caixa de saida: uma linha reservada ha mais de
     * `newsletter.stale_minutes` pode ter saido e nunca se reenvia.
     */
    public function markStaleAsUnknown(): void
    {
        OutboundEmail::query()
            ->where('status', OutboundEmail::STATUS_SENDING)
            ->where('reserved_at', '<', now()->subMinutes((int) config('newsletter.stale_minutes')))
            ->update(['status' => OutboundEmail::STATUS_UNKNOWN, 'updated_at' => now()]);
    }

    /**
     * Uma corrida: as linhas `$ids`, por ordem, ate uma parar a corrida (ver
     * `deliver`) ou ate MAX_MESSAGE_ERRORS_IN_A_ROW erros a montar a
     * mensagem seguidos. Devolve quantas tratou. Se houve erros a montar a
     * mensagem, um so aviso ao report(), com a conta e a classe (sem
     * enderecos): um erro de sistema (um template partido) nao pode ficar so
     * no registo.
     *
     * @param  iterable<int>  $ids
     * @param  Closure(OutboundEmail): ?string  $check  ver `deliver`
     * @param  Closure(OutboundEmail): Mailable  $build  ver `deliver`
     */
    public function deliverAll(iterable $ids, Closure $check, Closure $build, string $label): int
    {
        $handled = 0;
        $messageErrors = 0;
        $inARow = 0;
        $errorClass = null;

        foreach ($ids as $id) {
            $handled++;
            $outcome = $this->attempt($id, $check, $build, $label);

            if ($outcome instanceof Throwable) {
                $messageErrors++;
                $inARow++;
                $errorClass ??= class_basename($outcome);
            } else {
                $inARow = 0;
            }

            // Recusa temporaria ou da sessao, a BD bloqueada, ou um erro a
            // montar a mensagem que se repete: as outras esperam pelo
            // proximo minuto.
            if ($outcome === false || $inARow >= self::MAX_MESSAGE_ERRORS_IN_A_ROW) {
                break;
            }
        }

        if ($messageErrors > 0) {
            report(new RuntimeException("Caixa de saida ({$label}): {$messageErrors} emails com erro a montar a mensagem ({$errorClass})."));
        }

        return $handled;
    }

    /**
     * Um email. Devolve false numa recusa temporaria ou da sessao, se o gate
     * rebentar, ou se uma escrita na BD falhar, para parar a corrida; true no
     * resto (enviado, saltado, a espera, recusado de vez, um erro deste
     * email, ou reservado por outra corrida). Nunca lanca.
     *
     * @param  Closure(OutboundEmail): ?string  $check  o motivo para saltar (`skip_reason`), ou null; corre depois do gate
     * @param  Closure(OutboundEmail): Mailable  $build  monta o email
     * @param  string  $label  o prefixo dos registos (`Newsletter`, ...)
     */
    public function deliver(int $outboundId, Closure $check, Closure $build, string $label): bool
    {
        return $this->attempt($outboundId, $check, $build, $label) !== false;
    }

    /**
     * O `deliver`, mas um erro a montar a mensagem devolve a excecao (a
     * corrida segue, e o `deliverAll` conta-o) em vez de true.
     *
     * @param  Closure(OutboundEmail): ?string  $check
     * @param  Closure(OutboundEmail): Mailable  $build
     */
    private function attempt(int $outboundId, Closure $check, Closure $build, string $label): bool|Throwable
    {
        // A reserva: so uma corrida consegue passar esta linha de `queued` a
        // `sending`. Quem nao a conseguiu nao manda nada.
        try {
            $claimed = OutboundEmail::query()
                ->whereKey($outboundId)
                ->where('status', OutboundEmail::STATUS_QUEUED)
                ->update([
                    'status' => OutboundEmail::STATUS_SENDING,
                    'reserved_at' => now(),
                    'attempts' => DB::raw('attempts + 1'),
                    'updated_at' => now(),
                ]);
        } catch (Throwable $exception) {
            // Nada mudou: a linha continua na fila. A corrida para.
            Log::warning("{$label}: a reserva falhou, o email fica na fila.", [
                'delivery_id' => $outboundId,
                'exception' => $exception::class,
            ]);

            return false;
        }

        if ($claimed !== 1) {
            return true;
        }

        try {
            $row = OutboundEmail::query()->findOrFail($outboundId);
        } catch (Throwable $exception) {
            // Nada saiu: tenta devolver a linha a fila daqui a
            // BACKOFF_MINUTES. Se nem isso der, fica em `sending` ate passar
            // a `unknown`.
            Log::warning("{$label}: a linha reservada nao se leu.", [
                'delivery_id' => $outboundId,
                'exception' => $exception::class,
            ]);

            $this->release($outboundId, [
                'status' => OutboundEmail::STATUS_QUEUED,
                'reserved_at' => null,
                'next_attempt_at' => now()->addMinutes(self::BACKOFF_MINUTES),
            ], $label);

            return false;
        }

        // As regras na hora de sair: quem saiu (ou foi suprimido) depois de a
        // linha entrar salta; fora de horas ou com o email do dia ja dado,
        // espera. Depois do gate, o que so quem manda sabe (o `$check`).
        try {
            $decision = $this->gate->check($row, CarbonImmutable::now());

            if ($decision->action !== GateDecision::SKIP) {
                $reason = $check($row);

                if ($reason !== null) {
                    $decision = GateDecision::skip($reason);
                }
            }
        } catch (Throwable $exception) {
            // Nada saiu: a linha nao pode ficar em `sending` e passar a
            // `unknown`. Volta a fila daqui a BACKOFF_MINUTES, com a
            // tentativa gasta: um erro que se repete acaba em `failed`. A
            // corrida para (uma BD bloqueada nao melhora no email seguinte).
            $this->release($row->id, $this->retryLater($row), $label);

            Log::warning("{$label}: o gate falhou, o email volta a fila mais tarde.", [
                ...$this->context($row),
                'exception' => $exception::class,
            ]);

            return false;
        }

        if ($decision->action !== GateDecision::SEND) {
            // Uma escrita que falha (a BD bloqueada) para a corrida.
            return $this->release($row->id, $decision->action === GateDecision::DEFER
                // Esperar nao e tentar: a tentativa que a reserva contou e
                // devolvida, e a corrida segue com a seguinte.
                ? [
                    'status' => OutboundEmail::STATUS_QUEUED,
                    'attempts' => DB::raw('attempts - 1'),
                    'reserved_at' => null,
                    'next_attempt_at' => $decision->until,
                ]
                : ['status' => OutboundEmail::STATUS_SKIPPED, 'skip_reason' => $decision->reason], $label);
        }

        try {
            // Dentro do try: um erro a montar o email (um link assinado) passa
            // pelo failed() como os outros, e a linha nunca fica presa em
            // `sending`.
            $mail = $build($row);

            // Com a medicao ligada, os links para o proprio site de um email
            // marketing ou cliente saem com token (TrackedLinks). Decidido
            // aqui, antes do envio.
            $tracked = $this->links->applies($row);

            // A marca da caixa de saida: o gate ja decidiu e a linha ja
            // existe, por isso os listeners dos emails diretos
            // (GuardDirectMail, RecordDirectMail) deixam-no passar sem o
            // registar outra vez. So conta a presenca: o valor nao leva o id
            // da linha, que e sequencial, a quem recebe.
            //
            // Os links trocam-se aqui porque so aqui o HTML e o texto ja
            // estao montados (o Mailer poe o conteudo antes das callbacks).
            // Um erro a troca-los (a BD bloqueada a gravar um link) rebenta
            // antes de o transporte ver a mensagem: e um erro deste email
            // (`classify`), a linha volta a fila e nada sai sem medicao.
            $mail->withSymfonyMessage(function (Email $message) use ($row, $tracked): void {
                $message->getHeaders()->addTextHeader(EmailFamily::OUTBOX_HEADER, '1');

                if ($tracked) {
                    $this->links->rewrite($row, $message);
                }
            });

            // A versao lida mesmo antes de o email se montar no envio, na
            // lingua com que o email sai (a linha gravada dessa lingua). O
            // `$locale` do Mailable e null ate alguem o pedir.
            $templateVersion = method_exists($mail, 'emailTemplateKey')
                ? $this->templateVersion(
                    (string) $mail->emailTemplateKey(),
                    filled($mail->locale) ? $mail->locale : (string) config('locales.default'),
                )
                : null;

            // Para o endereco congelado na linha, o que o gate verificou.
            $sent = Mail::to($row->email)->sendNow($mail);
        } catch (Throwable $exception) {
            return $this->failed($row, $exception, $label);
        }

        // Fora do try do envio de proposito: se isto falhar, o email ja
        // saiu, e a linha fica em `sending` ate passar a `unknown`. Nunca
        // volta a fila. O Message-ID e o que os avisos do servidor (bounces,
        // queixas) trazem.
        try {
            $row->forceFill([
                'status' => OutboundEmail::STATUS_SENT,
                'sent_at' => now(),
                'provider_message_id' => OutboundEmail::normalizeMessageId($sent?->getSymfonySentMessage()->getMessageId()),
                'template_version' => $templateVersion,
            ])->save();
        } catch (Throwable $exception) {
            // A BD bloqueada nao melhora no email seguinte: a corrida para.
            Log::warning("{$label}: o email saiu, mas a linha nao se gravou; fica em sending ate passar a unknown.", [
                ...$this->context($row),
                'exception' => $exception::class,
            ]);

            return false;
        }

        return true;
    }

    /** A versao gravada do template nesta lingua, ou null se saiu com o texto por omissao. */
    private function templateVersion(string $key, string $locale): ?int
    {
        $version = $this->templates->state($key, $locale)['version'];

        return $version > 0 ? $version : null;
    }

    /**
     * Larga a reserva desta corrida, e so se ainda e dela. Devolve false se a
     * escrita falhar (a BD bloqueada): a linha fica em `sending` ate passar a
     * `unknown`, e quem chama para a corrida. No registo, so o id e a classe.
     *
     * @param  array<string, mixed>  $values
     */
    private function release(int $id, array $values, string $label): bool
    {
        try {
            OutboundEmail::query()
                ->whereKey($id)
                ->where('status', OutboundEmail::STATUS_SENDING)
                ->update([...$values, 'updated_at' => now()]);
        } catch (Throwable $exception) {
            Log::warning("{$label}: a reserva nao se gravou; a linha fica em sending ate passar a unknown.", [
                'delivery_id' => $id,
                'exception' => $exception::class,
            ]);

            return false;
        }

        return true;
    }

    /**
     * A linha volta a fila daqui a BACKOFF_MINUTES, com a tentativa que a
     * reserva contou; na ultima, `failed`.
     *
     * @return array<string, mixed>
     */
    private function retryLater(OutboundEmail $row): array
    {
        if ($row->attempts >= (int) config('newsletter.max_attempts')) {
            return ['status' => OutboundEmail::STATUS_FAILED, 'reserved_at' => null];
        }

        return [
            'status' => OutboundEmail::STATUS_QUEUED,
            'reserved_at' => null,
            'next_attempt_at' => now()->addMinutes(self::BACKOFF_MINUTES),
        ];
    }

    /**
     * Devolve false para parar a corrida: so uma recusa definitiva deste
     * destinatario, ou um erro deste email (nao do servidor), deixa seguir
     * para o proximo, e so se a linha se largou. Um erro deste email devolve
     * a propria excecao, para o `deliverAll` o contar.
     */
    private function failed(OutboundEmail $row, Throwable $exception, string $label): bool|Throwable
    {
        $kind = $this->classify($exception);

        // So se ainda esta reservada por esta corrida.
        if ($kind === self::ERROR_MESSAGE) {
            $released = $this->release($row->id, $this->retryLater($row), $label);
        } else {
            $status = match (true) {
                $kind === self::ERROR_UNCERTAIN => OutboundEmail::STATUS_UNKNOWN,
                $kind === self::ERROR_PERMANENT => OutboundEmail::STATUS_FAILED,
                $kind === self::ERROR_TEMPORARY && $row->attempts >= (int) config('newsletter.max_attempts') => OutboundEmail::STATUS_FAILED,
                default => OutboundEmail::STATUS_QUEUED,
            };

            // Um erro da sessao nao e culpa do destinatario: a tentativa que
            // a reserva contou e devolvida, e nunca chega a `failed` por
            // tentativas.
            $released = $this->release($row->id, [
                'status' => $status,
                ...($kind === self::ERROR_SESSION ? ['attempts' => DB::raw('attempts - 1')] : []),
            ], $label);
        }

        // Nem o email nem a mensagem do servidor, que muitas vezes o traz.
        Log::warning("{$label}: um email nao saiu.", [
            ...$this->context($row),
            'exception' => $exception::class,
            'code' => $exception->getCode(),
            'kind' => $kind,
        ]);

        // Uma escrita que falhou (a BD bloqueada) para a corrida.
        if (! $released) {
            return false;
        }

        return $kind === self::ERROR_MESSAGE ? $exception : $kind === self::ERROR_PERMANENT;
    }

    /**
     * Os ids para o registo, sem o email: a origem da linha (`newsletter_id`
     * numa newsletter, `automation_run_id` numa automacao, com o
     * `source_id`) e a propria linha.
     *
     * @return array<string, int|null>
     */
    private function context(OutboundEmail $row): array
    {
        $source = match ($row->source_type) {
            null => null,
            OutboundEmail::SOURCE_AUTOMATION => 'automation_run_id',
            default => $row->source_type.'_id',
        };

        return [
            ...($source !== null ? [$source => $row->source_id] : []),
            'delivery_id' => $row->id,
        ];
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
     * - temporaria: um 4xx deste destinatario;
     * - deste email: um erro que nao e do transporte (montar o email, o
     *   template, um link assinado). Nao chegou ao servidor, e o servidor
     *   nao tem culpa: os outros seguem.
     */
    private function classify(Throwable $exception): string
    {
        if ($exception instanceof RfcComplianceException) {
            return self::ERROR_PERMANENT;
        }

        if (! $exception instanceof TransportExceptionInterface) {
            return self::ERROR_MESSAGE;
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
}
