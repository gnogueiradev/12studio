<?php

namespace App\Newsletter;

use App\Models\Cart;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use App\Shop\CartEmail;

/**
 * A caixa de novidades, ofertas e lembretes do passo 1 do finalizar.
 *
 * No "Pagar", a escolha passa do carrinho para o checkout (`optedIn`, gravado
 * em `checkouts.newsletter_opt_in`): conta o estado da caixa no ultimo passo
 * 1, para que desmarcar depois de marcar seja respeitado. So depois de pagar
 * (`afterPayment`, chamado pelo OrderService na passagem para paga) o email
 * da encomenda entra na newsletter, com todos os temas:
 *
 * - com a sessao iniciada e o email da conta igual ao da encomenda, fica
 *   confirmado logo e a conta volta a aceitar ofertas (`marketing_opt_out_at`);
 * - senao sai o email de confirmacao: qualquer pessoa pode escrever o email
 *   de outra no finalizar, e um email nao provado nunca levanta recusas.
 *
 * A caixa por marcar nao muda nada. Uma recusa feita depois do "Pagar" (o
 * Multibanco pode ser pago dias depois), de ofertas ou da newsletter, pelo
 * link de um email ou na conta, e a mais recente e fica: com qualquer uma, a
 * outra tambem nao se levanta.
 */
class CheckoutSignup
{
    /**
     * A primeira versao do texto da caixa que pede novidades e ofertas. A 1
     * (uma pagina aberta antes do deploy) so autorizava o lembrete do
     * carrinho e nunca inscreve.
     *
     * Nao e CartReminderConsent::TEXT_VERSION (a versao do texto de agora, a
     * que a pagina mostra e com que a caixa volta marcada): hoje sao iguais,
     * mas um texto novo (3) sobe a outra e esta fica, porque um tique da 2
     * continua a pedir novidades e ofertas. Mudar uma obriga a rever a outra.
     */
    public const MARKETING_TEXT_VERSION = 2;

    public function __construct(
        private readonly Subscriptions $subscriptions,
        private readonly CartEmail $cartEmail,
    ) {}

    /**
     * A caixa estava marcada para este email no ultimo passo 1 do carrinho,
     * com o texto de marketing.
     */
    public function optedIn(Cart $cart, string $email): bool
    {
        $consent = $this->cartEmail->consentFor($cart, $email);

        return $consent !== null && $consent->text_version >= self::MARKETING_TEXT_VERSION;
    }

    /**
     * A encomenda acabou de ficar paga. So as compras da loja com a caixa
     * marcada no checkout.
     */
    public function afterPayment(Order $order): void
    {
        $checkout = Checkout::query()->where('order_id', $order->getKey())->first();

        if ($checkout === null || $checkout->newsletter_opt_in !== true) {
            return;
        }

        $email = PromoCode::normalizeEmail((string) $order->email);

        if ($email === null) {
            return;
        }

        $account = $checkout->user_id === null ? null : User::query()->find($checkout->user_id);
        $verified = $account !== null && ! $account->isStaff() && PromoCode::normalizeEmail($account->email) === $email;

        // Uma recusa depois do "Pagar", seja qual for (sair da newsletter, ou
        // recusar as ofertas na conta), e a mais recente e ganha: nem a
        // newsletter nem as ofertas da conta.
        if ($this->leftSince($email, $checkout) || $this->refusedSince($account, $checkout)) {
            return;
        }

        if ($verified) {
            $this->subscriptions->subscribeVerified($email, NewsletterSubscription::SOURCE_CHECKOUT, $account, null, $checkout->locale);
        } else {
            $this->subscriptions->request($email, NewsletterSubscription::SOURCE_CHECKOUT, null, null, $checkout->locale);
        }

        // So a recusa de ofertas de antes do "Pagar". forceFill: a recusa nao
        // esta no #[Fillable] da conta.
        if ($verified && $account->marketing_opt_out_at?->lessThanOrEqualTo($checkout->created_at) === true) {
            $account->forceFill(['marketing_opt_out_at' => null])->save();
        }
    }

    /**
     * A conta de cliente com sessao no "Pagar" recusou as ofertas depois
     * dele: essa escolha e a mais recente. A conta da equipa nao conta.
     */
    private function refusedSince(?User $account, Checkout $checkout): bool
    {
        return $account !== null
            && ! $account->isStaff()
            && $checkout->created_at !== null
            && $account->marketing_opt_out_at?->isAfter($checkout->created_at) === true;
    }

    /** Saiu da newsletter depois do "Pagar": essa escolha e a mais recente. */
    private function leftSince(string $email, Checkout $checkout): bool
    {
        $subscription = NewsletterSubscription::query()->where('email', $email)->first();

        return $subscription?->status === NewsletterSubscription::STATUS_UNSUBSCRIBED
            && $subscription->unsubscribed_at !== null
            && $checkout->created_at !== null
            && $subscription->unsubscribed_at->isAfter($checkout->created_at);
    }
}
