<?php

namespace App\Email;

use App\Customers\CustomerBase;
use App\Models\AutomationRun;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Newsletter\NewsletterTopics;
use Carbon\CarbonImmutable;

/**
 * As regras de cada email da caixa de saida, perguntadas na hora de sair (e
 * nunca so ao entrar na fila: a pessoa pode ter saido entretanto). Por esta
 * ordem:
 *
 * 1. supressao (`Suppressions::blocks`, com a regra de cada familia): salta;
 * 2. base legal: `marketing` precisa de uma inscricao confirmada agora
 *    (`no_consent`) que aceite o tema da linha (`no_topic`; sem tema, o
 *    resumo mensal), e `customer` da base de `CustomerBase`. Salta;
 * 3. hora de inicio e fim (`SendingRules`, editavel no painel de marketing;
 *    por omissao 09:00-20:00) e no fuso `email.timezone`: espera pela hora de
 *    inicio seguinte;
 * 4. a newsletter cede a vez: uma linha da newsletter cujo endereco tem hoje
 *    um email de automacao `marketing` ou `customer` por sair espera pela
 *    hora de inicio do dia seguinte;
 * 5. limite diario (`SendingRules::dailyCap`, editavel no painel de marketing;
 *    por omissao 1), um so para `marketing` e `customer` juntos, por endereco
 *    e por dia de Lisboa (contam os `sent`, `sending` e `unknown`): espera pela
 *    hora de inicio do dia seguinte.
 *
 * `reminder` (o lembrete unico do carrinho): precisa do aval da
 * `ReminderPermission` (`no_consent`), que a supressao nao decide sozinha.
 * Espera pelas horas e conta para o limite como o `customer`.
 *
 * `request` e `transactional` so passam pela supressao: nao esperam nem
 * contam para o limite. Saltar e de vez; esperar nunca perde o email.
 */
class OutboxGate
{
    /** As familias que esperam pelas horas e contam para o limite. */
    private const PACED = [EmailFamily::MARKETING, EmailFamily::CUSTOMER, EmailFamily::REMINDER];

    public function __construct(private Suppressions $suppressions, private SendingRules $rules, private ReminderPermission $reminders) {}

    public function check(OutboundEmail $email, CarbonImmutable $now): GateDecision
    {
        if ($this->suppressions->blocks($email->email, $email->family)) {
            return GateDecision::skip(GateDecision::REASON_SUPPRESSED);
        }

        if ($email->family === EmailFamily::MARKETING) {
            $subscription = $this->consent($email);

            if ($subscription === null) {
                return GateDecision::skip(GateDecision::REASON_NO_CONSENT);
            }

            if (! $subscription->accepts($email->topic ?? NewsletterTopics::MONTHLY)) {
                return GateDecision::skip(GateDecision::REASON_NO_TOPIC);
            }
        }

        if ($email->family === EmailFamily::CUSTOMER && ! CustomerBase::includes($email->email)) {
            return GateDecision::skip(GateDecision::REASON_NO_CUSTOMER_BASE);
        }

        if ($email->family === EmailFamily::REMINDER && ! $this->reminders->allows($email->email, $this->run($email))) {
            return GateDecision::skip(GateDecision::REASON_NO_CONSENT);
        }

        if (! in_array($email->family, self::PACED, true)) {
            return GateDecision::send();
        }

        $local = $now->setTimezone($this->rules->timezone());
        $opens = $this->rules->opens();
        $closes = $this->rules->closes();

        if ($local->hour < $opens) {
            return GateDecision::defer($this->toApp($local->setTime($opens, 0)), GateDecision::REASON_QUIET_HOURS);
        }

        if ($local->hour >= $closes) {
            return GateDecision::defer($this->toApp($local->addDay()->setTime($opens, 0)), GateDecision::REASON_QUIET_HOURS);
        }

        $today = $local->startOfDay();

        if ($email->source_type === OutboundEmail::SOURCE_NEWSLETTER && $this->automationDueOn($email, $today)) {
            return GateDecision::defer($this->toApp($today->addDay()->setTime($opens, 0)), GateDecision::REASON_AUTOMATION_FIRST);
        }

        if ($this->sentOn($email, $today) >= $this->rules->dailyCap()) {
            return GateDecision::defer($this->toApp($today->addDay()->setTime($opens, 0)), GateDecision::REASON_DAILY_CAP);
        }

        return GateDecision::send();
    }

    /** A corrida da linha, lida agora; null sem corrida. */
    private function run(OutboundEmail $email): ?AutomationRun
    {
        return $email->automation_run_id === null ? null : AutomationRun::query()->find($email->automation_run_id);
    }

    /**
     * A inscricao confirmada da linha; sem ela, a do endereco. Lida agora,
     * nunca da relacao ja carregada. Null sem consentimento.
     */
    private function consent(OutboundEmail $email): ?NewsletterSubscription
    {
        $query = NewsletterSubscription::query()->where('status', NewsletterSubscription::STATUS_CONFIRMED);

        if ($email->newsletter_subscription_id !== null) {
            return $query->whereKey($email->newsletter_subscription_id)->first();
        }

        $normalized = PromoCode::normalizeEmail($email->email);

        return $normalized === null ? null : $query->where('email', $normalized)->first();
    }

    /**
     * Os `marketing` e `customer` deste endereco que sairam, estao a sair ou
     * podem ter saido (`unknown`) neste dia de Lisboa, tirando a propria
     * linha: antes um email perdido do que um repetido. Uma linha `sending`
     * ou `unknown` pode nao ter `sent_at`: conta pela reserva.
     */
    private function sentOn(OutboundEmail $email, CarbonImmutable $localDay): int
    {
        $addresses = array_values(array_unique(array_filter([$email->email, PromoCode::normalizeEmail($email->email)])));
        $from = $this->toApp($localDay)->format('Y-m-d H:i:s');
        $until = $this->toApp($localDay->addDay())->format('Y-m-d H:i:s');

        return OutboundEmail::query()
            ->whereKeyNot($email->id)
            ->whereIn('email', $addresses)
            ->whereIn('family', self::PACED)
            ->whereIn('status', [OutboundEmail::STATUS_SENT, OutboundEmail::STATUS_SENDING, OutboundEmail::STATUS_UNKNOWN])
            ->whereRaw('coalesce(sent_at, reserved_at) >= ?', [$from])
            ->whereRaw('coalesce(sent_at, reserved_at) < ?', [$until])
            ->count();
    }

    /**
     * Um email de automacao `marketing` ou `customer` deste endereco, na
     * fila, que sai ainda neste dia de Lisboa (sem hora marcada, ou antes do
     * fim do dia). A newsletter pode sair amanha; a automacao (o carrinho, o
     * cuidado com a peca) perde o sentido.
     */
    private function automationDueOn(OutboundEmail $email, CarbonImmutable $localDay): bool
    {
        $addresses = array_values(array_unique(array_filter([$email->email, PromoCode::normalizeEmail($email->email)])));
        $until = $this->toApp($localDay->addDay())->format('Y-m-d H:i:s');

        return OutboundEmail::query()
            ->whereKeyNot($email->id)
            ->whereIn('email', $addresses)
            ->where('source_type', OutboundEmail::SOURCE_AUTOMATION)
            ->whereIn('family', self::PACED)
            ->where('status', OutboundEmail::STATUS_QUEUED)
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<', $until))
            ->exists();
    }

    /** As datas guardam-se no fuso da aplicacao. */
    private function toApp(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->setTimezone((string) config('app.timezone'));
    }
}
