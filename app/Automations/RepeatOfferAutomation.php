<?php

namespace App\Automations;

use App\Customers\CustomerBase;
use App\Customers\RepeatOffers;
use App\Email\EmailFamily;
use App\Mail\RepeatOfferMail;
use App\Mail\RepeatOfferReminderMail;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\RepeatOffer;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;
use RuntimeException;

/**
 * As ofertas para voltar a comprar (App\Customers\RepeatOffers), pelo motor:
 *
 * - passo 1, a oferta: uns dias depois do envio, o codigo pessoal;
 * - passo 2, o lembrete: uns dias antes de o codigo expirar.
 *
 * O sujeito e a encomenda nos dois passos. O interruptor e o das definicoes
 * da montra (`StoreSettings::offers()['enabled']`): uma so verdade, ligue-se
 * na montra ou nas automacoes. Os codigos e as `repeat_offers` de antes do
 * motor continuam a impedir uma segunda oferta (o `due()` olha para eles).
 */
class RepeatOfferAutomation extends Automation
{
    public const KEY = 'repeat_offer';

    public const STEP_OFFER = 1;

    public const STEP_REMINDER = 2;

    public function __construct(
        private StoreSettings $storeSettings,
        private SettingService $settings,
        private RepeatOffers $offers,
    ) {}

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Oferta para voltar a comprar';
    }

    public function description(): string
    {
        return 'Um código pessoal de desconto uns dias depois do envio, e um lembrete antes de ele expirar, a quem comprou na loja sem recusar ofertas.';
    }

    public function templateKeys(): array
    {
        return ['repeat_offer', 'repeat_offer_reminder'];
    }

    public function templateKey(int $step): string
    {
        return $step === self::STEP_REMINDER ? 'repeat_offer_reminder' : 'repeat_offer';
    }

    public function due(CarbonImmutable $now): iterable
    {
        foreach ($this->offers->due($now) as $order) {
            // A base e a da conta (o gate pergunta pelo endereco): um email
            // da encomenda que nao e o de um cliente da base nunca sairia, e
            // o codigo ficava por usar.
            if (! CustomerBase::includes((string) $order->email)) {
                continue;
            }

            yield new AutomationCandidate('order', $order->id, self::STEP_OFFER, (string) $order->email, EmailFamily::CUSTOMER, $now);
        }

        foreach ($this->offers->remindersDue($now) as $offer) {
            if (! $this->offerWentOut($offer) || ! CustomerBase::includes($offer->email)) {
                continue;
            }

            yield new AutomationCandidate('order', $offer->order_id, self::STEP_REMINDER, $offer->email, EmailFamily::CUSTOMER, $now);
        }
    }

    /**
     * No passo 1, o codigo e a oferta (com as definicoes de agora); no passo
     * 2, a marca do lembrete. Se outra corrida ja o marcou, lanca: a
     * transacao desfaz a corrida e a linha, e nao sai nada.
     */
    public function scheduled(AutomationRun $run): void
    {
        if ($run->step === self::STEP_REMINDER) {
            if (! $this->offers->markReminded($run->subject_id)) {
                throw new RuntimeException("O lembrete da oferta da encomenda #{$run->subject_id} ja estava marcado.");
            }

            return;
        }

        $this->offers->createOffer(Order::query()->findOrFail($run->subject_id));
    }

    public function stillApplies(AutomationRun $run): bool
    {
        return $this->offers->stillApplies($run->subject_id, $run->step === self::STEP_REMINDER);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $order = Order::query()->findOrFail($run->subject_id);
        $offer = RepeatOffer::query()->where('order_id', $order->id)->firstOrFail();
        $promoCode = $offer->promoCode()->firstOrFail();
        $unsubscribeUrl = $this->offers->unsubscribeUrl($order->user()->firstOrFail(), $locale);

        return $this->inLocale($run->step === self::STEP_REMINDER
            ? new RepeatOfferReminderMail($promoCode, $order->order_number, $unsubscribeUrl)
            : new RepeatOfferMail($promoCode, $order->order_number, $unsubscribeUrl), $locale);
    }

    public function externalEnabled(): ?bool
    {
        return $this->storeSettings->offers()['enabled'];
    }

    /** Grava so o `enabled`: as outras definicoes das ofertas ficam como estao. */
    public function setExternalEnabled(bool $on): void
    {
        $saved = $this->settings->get(StoreSettings::KEY_OFFERS);
        $saved = is_array($saved) ? $saved : [];

        $this->settings->set(StoreSettings::KEY_OFFERS, [...$saved, 'enabled' => $on]);
    }

    /**
     * Uma oferta agendada pelo motor so tem lembrete se o email dela saiu (ou
     * pode ter saido, `unknown`): lembrar um codigo que nunca chegou e
     * ruido. As de antes do motor, sem corrida, sairam todas.
     */
    private function offerWentOut(RepeatOffer $offer): bool
    {
        $run = AutomationRun::query()
            ->where('automation', self::KEY)
            ->where('subject_type', 'order')
            ->where('subject_id', $offer->order_id)
            ->where('step', self::STEP_OFFER)
            ->first();

        if ($run === null) {
            return true;
        }

        return in_array($run->outboundEmail()->value('status'), [OutboundEmail::STATUS_SENT, OutboundEmail::STATUS_UNKNOWN], true);
    }
}
