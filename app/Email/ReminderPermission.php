<?php

namespace App\Email;

use App\Marketing\CartReminderSwitch;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\PromoCode;
use App\Models\ReminderOptOut;
use App\Shop\CartEmail;

/**
 * O aval do lembrete unico do carrinho abandonado (`EmailFamily::REMINDER`):
 * a rede de seguranca legal do OutboxGate. Recusa sempre que o consentimento
 * nao esteja provado. Por esta ordem:
 *
 * 1. "nao quero mais lembretes" (`ReminderOptOut`): recusa, seja qual for a
 *    rota;
 * 2. rota (a), a caixa marcada: o carrinho tem um consentimento `granted`
 *    deste email em vigor (`CartEmail::consentFor`). Se o endereco foi
 *    apagado (RGPD, `Suppressions::erasedAt`), so conta um consentimento
 *    `verified` e posterior ao apagamento;
 * 3. rota (b), o interruptor `marketing.cart_reminder_without_consent`: ligado,
 *    o endereco nunca foi apagado e a pessoa nao recusou neste carrinho
 *    (`CartEmail::refused`), e o endereco e o que o carrinho guarda agora
 *    (como na rota (a)). Um `unrefused` nao e consentimento: so deixa de
 *    haver recusa.
 *
 * O aval nao quer saber que caixa o checkout mostrou: aplica so a regra.
 */
class ReminderPermission
{
    public function __construct(
        private CartEmail $carts,
        private Suppressions $suppressions,
        private CartReminderSwitch $switch,
    ) {}

    /**
     * O aval para o email de uma corrida: o sujeito da corrida (um carrinho,
     * ou o carrinho de um checkout) decide. Sem corrida, ou com um sujeito
     * sem carrinho, nunca.
     */
    public function allows(string $email, ?AutomationRun $run): bool
    {
        $cart = $run === null ? null : $this->cartOf($run);

        return $cart !== null && $this->allowsForCart($email, $cart);
    }

    /** O aval para um carrinho que ja se conhece. */
    public function allowsForCart(string $email, Cart $cart): bool
    {
        if (ReminderOptOut::blocks($email)) {
            return false;
        }

        $erasedAt = $this->suppressions->erasedAt($email);
        $consent = $this->carts->consentFor($cart, $email);

        if ($consent !== null && ($erasedAt === null || ($consent->verified && $consent->created_at->greaterThan($erasedAt)))) {
            return true;
        }

        // Na rota (b) o endereco tem de ser o que o carrinho guarda agora: um
        // email corrigido depois (ou expirado) pode ser o de um estranho.
        $normalized = PromoCode::normalizeEmail($email);

        return $erasedAt === null
            && $normalized !== null
            && $cart->email === $normalized
            && $this->switch->enabled()
            && ! $this->carts->refused($cart, $email);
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
