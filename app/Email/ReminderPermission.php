<?php

namespace App\Email;

use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\ReminderOptOut;
use App\Shop\CartEmail;

/**
 * O aval do lembrete unico do carrinho abandonado (`EmailFamily::REMINDER`):
 * a rede de seguranca legal do OutboxGate. Recusa sempre que o consentimento
 * nao esteja provado. Por esta ordem:
 *
 * 1. "nao quero mais lembretes" (`ReminderOptOut`): recusa sempre;
 * 2. a caixa marcada no passo 1: o carrinho tem um consentimento `granted`
 *    deste email em vigor (`CartEmail::consentFor`; um `withdrawn` depois,
 *    incluindo as recusas antigas, desliga-o). Se o endereco foi apagado
 *    (RGPD, `Suppressions::erasedAt`), so conta um consentimento `verified` e
 *    posterior ao apagamento.
 *
 * Nada mais conta: a rota (b) (lembrete a quem nao recusou) saiu, e o
 * `carts.reminder_mode` e o Setting antigo do interruptor ja nao se leem.
 */
class ReminderPermission
{
    public function __construct(
        private CartEmail $carts,
        private Suppressions $suppressions,
    ) {}

    /**
     * O aval para o email de uma corrida: o sujeito da corrida (um carrinho,
     * ou o carrinho de um checkout) decide. Sem corrida, ou com um sujeito
     * sem carrinho, nunca.
     */
    public function allows(string $email, ?AutomationRun $run): bool
    {
        $cart = $run === null ? null : $this->cartOf($run);

        return $cart !== null && $this->allowsForCart($email, $cart, $run);
    }

    /**
     * O aval para um carrinho que ja se conhece. Um lembrete so por compra:
     * se ja houve outro (`$except` e a corrida que pergunta) que chegou, ou
     * pode chegar, a pessoa, por este carrinho, recusa.
     */
    public function allowsForCart(string $email, Cart $cart, ?AutomationRun $except = null): bool
    {
        if (ReminderOptOut::blocks($email) || $this->alreadyReminded($email, $cart, $except)) {
            return false;
        }

        $consent = $this->carts->consentFor($cart, $email);

        if ($consent === null) {
            return false;
        }

        $erasedAt = $this->suppressions->erasedAt($email);

        return $erasedAt === null || ($consent->verified && $consent->created_at->greaterThan($erasedAt));
    }

    /**
     * Ja ha uma corrida `reminder` deste email sobre este carrinho (o proprio
     * ou um checkout dele), que nao ficou por saltar nem por falhar.
     */
    public function alreadyReminded(string $email, Cart $cart, ?AutomationRun $except): bool
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            return false;
        }

        return AutomationRun::query()
            ->where('family', EmailFamily::REMINDER)
            ->where('email', $normalized)
            ->whereNull('skip_reason')
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->where(fn ($query) => $query
                ->where(fn ($own) => $own->where('subject_type', 'cart')->where('subject_id', $cart->id))
                ->orWhere(fn ($checkout) => $checkout->where('subject_type', 'checkout')
                    ->whereIn('subject_id', Checkout::query()->where('cart_id', $cart->id)->select('id'))))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('outbound_emails')
                ->whereColumn('outbound_emails.automation_run_id', 'automation_runs.id')
                ->whereIn('outbound_emails.status', [OutboundEmail::STATUS_SKIPPED, OutboundEmail::STATUS_FAILED]))
            ->exists();
    }

    private function cartOf(AutomationRun $run): ?Cart
    {
        if ($run->subject_type === 'cart') {
            return Cart::query()->whereKey($run->subject_id)->first();
        }

        if ($run->subject_type === 'checkout') {
            $cartId = Checkout::query()->whereKey($run->subject_id)->value('cart_id');

            return $cartId === null ? null : Cart::query()->whereKey($cartId)->first();
        }

        return null;
    }
}
