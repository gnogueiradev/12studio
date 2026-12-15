<?php

namespace App\Shop;

use App\Automations\AbandonedCartAutomation;
use App\Automations\Automations;
use App\Customers\CustomerBase;
use App\Marketing\CartReminderSwitch;
use App\Models\Cart;
use App\Models\NewsletterSubscription;
use App\Models\User;
use App\Newsletter\NewsletterTopics;

/**
 * O que o 1.o passo do /finalizar mostra sobre o lembrete do carrinho: se
 * oferece a caixa, em que modo e se vem marcada. Nada aqui grava.
 */
class ReminderOffer
{
    /** A caixa pede o lembrete (rota a). */
    public const OPT_IN = 'opt_in';

    /** A caixa recusa o lembrete (rota b, o interruptor ligado). */
    public const OPT_OUT = 'opt_out';

    public const MODES = [self::OPT_IN, self::OPT_OUT];

    public function __construct(
        private Automations $automations,
        private CartReminderSwitch $switch,
        private CartEmail $emails,
    ) {}

    /**
     * @return array{offered: bool, mode: string, checked: bool}
     */
    public function for(?Cart $cart, ?User $account, ?string $emailGiven = null): array
    {
        $mode = $this->switch->enabled() ? self::OPT_OUT : self::OPT_IN;

        return [
            'offered' => $this->offered($account),
            'mode' => $mode,
            'checked' => $this->checked($cart, $emailGiven, $mode),
        ];
    }

    private function offered(?User $account): bool
    {
        if (! $this->automations->enabled(AbandonedCartAutomation::KEY)) {
            return false;
        }

        if ($account === null) {
            return true;
        }

        // Quem recusou ofertas, ou ja recebe lembretes por outra via, nao ve a caixa.
        return $account->marketing_opt_out_at === null && ! $this->alreadyReceives($account->email);
    }

    private function alreadyReceives(string $email): bool
    {
        if (CustomerBase::includes($email)) {
            return true;
        }

        $subscription = NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->where('email', strtolower(trim($email)))
            ->first();

        return $subscription?->accepts(NewsletterTopics::REMINDERS) === true;
    }

    private function checked(?Cart $cart, ?string $emailGiven, string $mode): bool
    {
        if ($cart === null || $emailGiven === null) {
            return false;
        }

        return $mode === self::OPT_OUT
            ? $this->emails->refused($cart, $emailGiven)
            : $this->emails->consentFor($cart, $emailGiven) !== null;
    }
}
