<?php

namespace App\Email;

use App\Customers\CustomerBase;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use Carbon\CarbonImmutable;

/**
 * As regras de cada email da caixa de saida, perguntadas na hora de sair (e
 * nunca so ao entrar na fila: a pessoa pode ter saido entretanto). Por esta
 * ordem:
 *
 * 1. supressao (`Suppressions::blocks`, com a regra de cada familia): salta;
 * 2. base legal: `marketing` precisa de uma inscricao confirmada agora, e
 *    `customer` da base de `CustomerBase`. Salta;
 * 3. horas de silencio (`email.quiet_hours`, em `email.timezone`): espera
 *    pelas 09:00 seguintes;
 * 4. a newsletter cede a vez: uma linha da newsletter cujo endereco tem hoje
 *    um email de automacao `marketing` ou `customer` por sair espera pelas
 *    09:00 do dia seguinte;
 * 5. limite diario (`email.daily_cap`), um so para `marketing` e `customer`
 *    juntos, por endereco e por dia de Lisboa (contam os `sent`, `sending` e
 *    `unknown`): espera pelas 09:00 do dia seguinte.
 *
 * `request` e `transactional` so passam pela supressao: nao esperam nem
 * contam para o limite. Saltar e de vez; esperar nunca perde o email.
 */
class OutboxGate
{
    /** As familias que esperam pelas horas e contam para o limite. */
    private const PACED = [EmailFamily::MARKETING, EmailFamily::CUSTOMER];

    public function __construct(private Suppressions $suppressions) {}

    public function check(OutboundEmail $email, CarbonImmutable $now): GateDecision
    {
        if ($this->suppressions->blocks($email->email, $email->family)) {
            return GateDecision::skip(GateDecision::REASON_SUPPRESSED);
        }

        if ($email->family === EmailFamily::MARKETING && ! $this->hasConsent($email)) {
            return GateDecision::skip(GateDecision::REASON_NO_CONSENT);
        }

        if ($email->family === EmailFamily::CUSTOMER && ! CustomerBase::includes($email->email)) {
            return GateDecision::skip(GateDecision::REASON_NO_CUSTOMER_BASE);
        }

        if (! in_array($email->family, self::PACED, true)) {
            return GateDecision::send();
        }

        $local = $now->setTimezone((string) config('email.timezone'));
        [$opens, $closes] = array_map('intval', (array) config('email.quiet_hours'));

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

        if ($this->sentOn($email, $today) >= (int) config('email.daily_cap')) {
            return GateDecision::defer($this->toApp($today->addDay()->setTime($opens, 0)), GateDecision::REASON_DAILY_CAP);
        }

        return GateDecision::send();
    }

    /**
     * Pela inscricao da linha; sem ela, pela do endereco. Lida agora, nunca
     * da relacao ja carregada.
     */
    private function hasConsent(OutboundEmail $email): bool
    {
        $query = NewsletterSubscription::query()->where('status', NewsletterSubscription::STATUS_CONFIRMED);

        if ($email->newsletter_subscription_id !== null) {
            return $query->whereKey($email->newsletter_subscription_id)->exists();
        }

        $normalized = PromoCode::normalizeEmail($email->email);

        return $normalized !== null && $query->where('email', $normalized)->exists();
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
