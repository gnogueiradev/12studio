<?php

namespace App\Campaigns;

use App\Email\Tracking\ClickTracking;
use App\Models\Newsletter;
use App\Models\OutboundEmail;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * O teste A/B do assunto de uma campanha (`newsletters.subject_b`).
 *
 * - Existe quando ha segundo assunto, e so com a medicao de cliques ligada
 *   (`ClickTracking`): sem ela nao ha como escolher.
 * - Precisa de `MIN_RECIPIENTS` pessoas pelo menos.
 * - No arranque, os destinatarios baralham-se de forma determinista (pelo id
 *   da campanha, nao pela ordem em que chegam): os primeiros `ab_share` %,
 *   arredondados para cima a um numero par, sao o grupo do teste, metade A e
 *   metade B; o resto fica sem variante, a esperar o vencedor.
 * - Passadas `ab_wait_hours` horas, ganha o assunto com a taxa mais alta:
 *   pessoas distintas que clicaram a dividir pelos emails enviados dessa
 *   variante. O B so ganha se a taxa for estritamente maior (empate, ou
 *   nenhum clique, da o A). A decisao grava-se uma so vez (`decide`).
 */
class AbTest
{
    /** As percentagens de gente que recebe o teste. */
    public const SHARES = [10, 20, 30, 40, 50];

    public const DEFAULT_SHARE = 20;

    public const DEFAULT_WAIT_HOURS = 4;

    public const MIN_WAIT_HOURS = 1;

    public const MAX_WAIT_HOURS = 24;

    public const MIN_RECIPIENTS = 100;

    public const NEEDS_TRACKING = 'Liga a medição de cliques para testar dois assuntos.';

    public const TOO_FEW = 'Um teste A/B precisa de pelo menos 100 pessoas.';

    public const VARIANT_A = 'A';

    public const VARIANT_B = 'B';

    public function __construct(private ClickTracking $tracking) {}

    /**
     * A medicao de cliques tem de estar ligada.
     *
     * @throws ValidationException
     */
    public function ensureTrackingOn(): void
    {
        if (! $this->tracking->enabled()) {
            throw ValidationException::withMessages(['subject_b' => self::NEEDS_TRACKING]);
        }
    }

    /**
     * O que um teste pede antes de agendar ou de sair: a medicao ligada e
     * gente que chegue. Sem teste (sem `subject_b`) nao pede nada.
     *
     * @throws ValidationException
     */
    public function ensureReady(Newsletter $newsletter, int $recipients): void
    {
        if (! $newsletter->hasAbTest()) {
            return;
        }

        $this->ensureTrackingOn();

        if ($recipients < self::MIN_RECIPIENTS) {
            throw ValidationException::withMessages(['newsletter' => self::TOO_FEW]);
        }
    }

    public function share(Newsletter $newsletter): int
    {
        return $newsletter->ab_share ?? self::DEFAULT_SHARE;
    }

    public function waitHours(Newsletter $newsletter): int
    {
        return $newsletter->ab_wait_hours ?? self::DEFAULT_WAIT_HOURS;
    }

    /** O tamanho do grupo do teste: `share` % de `$total`, para cima, a um numero par (nunca mais do que ha). */
    public function groupSize(int $total, int $share): int
    {
        $size = (int) ceil($total * $share / 100);
        $size += $size % 2;

        return min($size, $total - $total % 2);
    }

    /**
     * Baralha os destinatarios pelo id da campanha e dá a variante a cada um:
     * os primeiros `groupSize`, alternando A e B (metade e metade), e os
     * outros sem variante (null). Devolve-os por essa ordem (o grupo do teste
     * primeiro), sem consultar a base.
     *
     * @param  list<array{email: string, subscription_id: int|null}>  $recipients
     * @return list<array{recipient: array{email: string, subscription_id: int|null}, variant: string|null}>
     */
    public function assign(Newsletter $newsletter, array $recipients): array
    {
        $seed = (string) $newsletter->id;

        // Pelo email e nao pela ordem de chegada: a mesma gente da sempre a
        // mesma ordem. O empate (um email repetido) desfaz-se pelo proprio email.
        usort($recipients, function (array $a, array $b) use ($seed): int {
            return [hash('sha256', $seed.'|'.$a['email']), $a['email']] <=> [hash('sha256', $seed.'|'.$b['email']), $b['email']];
        });

        $group = $this->groupSize(count($recipients), $this->share($newsletter));
        $assigned = [];

        foreach ($recipients as $index => $recipient) {
            $assigned[] = [
                'recipient' => $recipient,
                'variant' => $index < $group ? ($index % 2 === 0 ? self::VARIANT_A : self::VARIANT_B) : null,
            ];
        }

        return $assigned;
    }

    /** O assunto que esta linha leva: o da variante, ou o do vencedor nas que esperaram. */
    public function subjectFor(Newsletter $newsletter, OutboundEmail $row): string
    {
        if (! $newsletter->hasAbTest()) {
            return $newsletter->subject;
        }

        $variant = $row->variant ?? $newsletter->ab_winner;

        return $variant === self::VARIANT_B ? (string) $newsletter->subject_b : $newsletter->subject;
    }

    /**
     * Os numeros de cada variante: emails enviados, pessoas distintas que
     * clicaram (uma linha de saida e uma pessoa, por mais links e cliques que
     * tenha) e a taxa (0 sem enviados).
     *
     * @return array{A: array{sent: int, clickers: int, rate: float}, B: array{sent: int, clickers: int, rate: float}}
     */
    public function results(Newsletter $newsletter): array
    {
        $rows = OutboundEmail::query()
            ->where('source_type', OutboundEmail::SOURCE_NEWSLETTER)
            ->where('source_id', $newsletter->id)
            ->where('status', OutboundEmail::STATUS_SENT)
            ->whereIn('variant', [self::VARIANT_A, self::VARIANT_B])
            ->toBase()
            ->groupBy('variant')
            ->selectRaw('variant, count(*) as sent')
            ->selectRaw('sum(case when exists (select 1 from email_links where email_links.outbound_email_id = outbound_emails.id and email_links.clicks > 0) then 1 else 0 end) as clickers')
            ->get()
            ->keyBy('variant');

        $result = [];

        foreach ([self::VARIANT_A, self::VARIANT_B] as $variant) {
            $row = $rows->get($variant);
            $sent = (int) ($row->sent ?? 0);
            $clickers = (int) ($row->clickers ?? 0);
            $result[$variant] = ['sent' => $sent, 'clickers' => $clickers, 'rate' => $sent > 0 ? $clickers / $sent : 0.0];
        }

        /** @var array{A: array{sent: int, clickers: int, rate: float}, B: array{sent: int, clickers: int, rate: float}} $result */
        return $result;
    }

    /**
     * Decide as campanhas a sair cuja espera acabou. Devolve quantas decidiu.
     * Corre no inicio de cada `NewsletterSender::sendBatch` (o comando
     * agendado `emails:send`).
     */
    public function decideDue(CarbonImmutable $now): int
    {
        $decided = 0;

        $due = Newsletter::query()
            ->where('status', Newsletter::STATUS_SENDING)
            ->whereNotNull('subject_b')
            ->where('subject_b', '!=', '')
            ->whereNull('ab_decided_at')
            ->get();

        foreach ($due as $campaign) {
            if ($this->decide($campaign, $now)) {
                $decided++;
            }
        }

        return $decided;
    }

    /**
     * Decide esta campanha, se ja pode: a espera acabou e ja nao ha emails do
     * teste por sair (na fila ou a sair: com a noite ou o limite diario no
     * caminho, decidir cedo seria decidir sem cliques). So grava uma vez: o
     * UPDATE condicionado (`ab_decided_at` nulo) deixa passar uma corrida, e
     * quem chega depois nao muda o vencedor. Devolve true se foi esta
     * chamada que decidiu.
     */
    public function decide(Newsletter $newsletter, CarbonImmutable $now): bool
    {
        // Lido da base: o modelo de quem chama pode ser mais velho.
        $campaign = Newsletter::query()->find($newsletter->id);

        if ($campaign === null
            || $campaign->status !== Newsletter::STATUS_SENDING
            || ! $campaign->hasAbTest()
            || $campaign->ab_decided_at !== null
            || $campaign->started_at === null
            || $campaign->started_at->addHours($this->waitHours($campaign))->greaterThan($now)) {
            return false;
        }

        $pending = OutboundEmail::query()
            ->where('source_type', OutboundEmail::SOURCE_NEWSLETTER)
            ->where('source_id', $campaign->id)
            ->whereIn('variant', [self::VARIANT_A, self::VARIANT_B])
            ->whereIn('status', [OutboundEmail::STATUS_QUEUED, OutboundEmail::STATUS_SENDING])
            ->exists();

        if ($pending) {
            return false;
        }

        $results = $this->results($campaign);
        $winner = $results[self::VARIANT_B]['rate'] > $results[self::VARIANT_A]['rate'] ? self::VARIANT_B : self::VARIANT_A;

        $decided = Newsletter::query()
            ->whereKey($campaign->id)
            ->where('status', Newsletter::STATUS_SENDING)
            ->whereNull('ab_decided_at')
            ->update(['ab_winner' => $winner, 'ab_decided_at' => $now, 'updated_at' => $now]);

        return $decided === 1;
    }
}
