<?php

namespace App\Services;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Support\PromoCodeValidation as Validation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Diz se um codigo serve para esta compra e quanto desconta. So le: o uso so se
 * regista quando a encomenda fica paga (PromoCodeRedeemer).
 *
 * Ate la, os usos em curso contam como usos: as compras abertas noutro
 * carrinho e as encomendas por pagar que levam o codigo. Sem isso cada
 * checkout aberto ou referencia Multibanco por pagar passava a validacao, e o
 * codigo de uma so vez dava para quantas compras se pagassem depois (visto no
 * pen testing de 2026-11-27).
 *
 * Nao acumula por construcao: uma encomenda so tem lugar para um codigo.
 */
class PromoCodeValidator
{
    /**
     * @param  array<string, mixed>  $context  order_id ou cart_id, para o log.
     * @param  int|null  $ignoreCartId  o carrinho que esta a pagar: as compras
     *                                  abertas dele expiram-se a seguir, nao sao outro uso.
     */
    public function validate(string $code, int $subtotalCents, ?string $email, array $context = [], ?int $ignoreCartId = null): Validation
    {
        $code = PromoCode::normalizeCode($code);
        $result = $this->check($code, $subtotalCents, PromoCode::normalizeEmail($email), $ignoreCartId);

        Log::channel('api')->info('Validacao de codigo de desconto.', [
            'code' => $code,
            ...$context,
            'result' => $result->valid ? 'valid' : 'refused',
            'reason' => $result->reason,
        ]);

        return $result;
    }

    private function check(string $code, int $subtotalCents, ?string $email, ?int $ignoreCartId): Validation
    {
        $promoCode = PromoCode::query()->where('code', $code)->first();

        if ($promoCode === null) {
            return Validation::refused(Validation::NOT_FOUND, 'Este código não existe.');
        }

        $refusal = $this->refusal($promoCode, $subtotalCents, $email, $ignoreCartId);

        return $refusal ?? Validation::accepted($promoCode, $promoCode->discountFor($subtotalCents));
    }

    /**
     * Um codigo para toda a gente (o que a newsletter anuncia): existe, nao e
     * pessoal nem automatico, e hoje serve (ativo, em vigor, com usos). Nao
     * olha ao subtotal nem ao email, que so a compra conhece, e nao regista
     * nada. Valido, o desconto vem a 0.
     */
    public function forEveryone(string $code): Validation
    {
        $promoCode = PromoCode::query()->where('code', PromoCode::normalizeCode($code))->first();

        if ($promoCode === null) {
            return Validation::refused(Validation::NOT_FOUND, 'Este código não existe.');
        }

        if ($promoCode->email !== null || $promoCode->isAutomatic()) {
            return Validation::refused(Validation::PERSONAL, 'Este código é pessoal: a newsletter só leva códigos públicos.', $promoCode);
        }

        return $this->unavailable($promoCode, null) ?? Validation::accepted($promoCode, 0);
    }

    private function refusal(PromoCode $promoCode, int $subtotalCents, ?string $email, ?int $ignoreCartId): ?Validation
    {
        $unavailable = $this->unavailable($promoCode, $ignoreCartId);

        if ($unavailable !== null) {
            return $unavailable;
        }

        if ($subtotalCents < $promoCode->min_subtotal_cents) {
            return Validation::refused(Validation::BELOW_MINIMUM, sprintf(
                'Este código só se aplica a partir de %s €.',
                number_format($promoCode->min_subtotal_cents / 100, 2, ',', ' '),
            ), $promoCode);
        }

        if (($promoCode->email !== null || $promoCode->single_use_per_email) && $email === null) {
            return Validation::refused(Validation::EMAIL_REQUIRED, 'Este código precisa do email do cliente.', $promoCode);
        }

        if ($promoCode->email !== null && $promoCode->email !== $email) {
            return Validation::refused(Validation::WRONG_EMAIL, 'Este código é pessoal e pertence a outro email.', $promoCode);
        }

        if ($promoCode->single_use_per_email && $this->usedBy($promoCode, (string) $email, $ignoreCartId)) {
            return Validation::refused(Validation::ALREADY_USED, 'Este email já usou este código.', $promoCode);
        }

        return null;
    }

    /** O que vale para qualquer compra: ativo, em vigor e com usos por gastar. */
    private function unavailable(PromoCode $promoCode, ?int $ignoreCartId): ?Validation
    {
        if (! $promoCode->is_active) {
            return Validation::refused(Validation::INACTIVE, 'Este código não está ativo.', $promoCode);
        }

        if ($promoCode->starts_at?->isFuture()) {
            return Validation::refused(Validation::NOT_STARTED, 'Este código ainda não está em vigor.', $promoCode);
        }

        if ($promoCode->expires_at?->isPast()) {
            return Validation::refused(Validation::EXPIRED, 'Este código já expirou.', $promoCode);
        }

        if ($promoCode->max_uses !== null
            && $promoCode->uses_count + $this->unpaidOrders($promoCode)->count() + $this->openCheckouts($promoCode, $ignoreCartId)->count() >= $promoCode->max_uses) {
            return Validation::refused(Validation::EXHAUSTED, 'Este código já foi usado o número máximo de vezes.', $promoCode);
        }

        return null;
    }

    /**
     * Um uso pago, uma encomenda por pagar ou uma compra aberta noutro
     * carrinho, com este email.
     *
     * Os emails em curso comparam-se em PHP, com a mesma normalizacao dos
     * usos pagos: o lower() do SQLite so baixa ASCII, e "ÁNA@" e "ána@"
     * passavam por dois emails. Sao poucas linhas (as de um so codigo).
     */
    private function usedBy(PromoCode $promoCode, string $email, ?int $ignoreCartId): bool
    {
        // Pela caixa de correio (PromoCode::inboxOf): "ana+1@" e
        // "a.n.a@gmail.com" chegam a mesma caixa e levavam o desconto "um por
        // email" outra vez (reverificacao de 2026-11-28).
        $inbox = PromoCode::inboxOf($email);
        $same = fn (?string $other): bool => PromoCode::inboxOf($other) === $inbox;

        // So os do mesmo dominio (o gmail.com e o googlemail.com sao o mesmo):
        // um codigo de campanha pode ter muitos usos.
        $domain = Str::after((string) $inbox, '@');
        $domains = $domain === 'gmail.com' ? ['gmail.com', 'googlemail.com'] : [$domain];

        return PromoCodeRedemption::query()
            ->where('promo_code_id', $promoCode->getKey())
            ->where(function (Builder $query) use ($domains): void {
                foreach ($domains as $candidate) {
                    $query->orWhere('email', 'like', '%@'.$candidate);
                }
            })
            ->pluck('email')
            ->contains(fn (?string $other): bool => $same($other))
            || $this->unpaidOrders($promoCode)->pluck('email')->contains(fn (?string $other): bool => $same($other))
            || $this->openCheckouts($promoCode, $ignoreCartId)->get(['customer'])
                ->contains(fn (Checkout $checkout): bool => $same($checkout->customer['email'] ?? null));
    }

    /**
     * Encomendas com o codigo que ainda se podem pagar. As pagas ja estao no
     * uses_count e nas redemptions; as canceladas ja nao se pagam. Uma
     * referencia Multibanco que expirou deixa a encomenda por pagar (o link
     * continua a servir), por isso conta ate a encomenda ser cancelada.
     *
     * @return Builder<Order>
     */
    private function unpaidOrders(PromoCode $promoCode): Builder
    {
        return Order::query()
            ->where('promo_code_id', $promoCode->getKey())
            ->where('payment_status', 'pending')
            ->whereNotIn('status', ['cancelled', 'refunded']);
    }

    /**
     * Compras da loja ainda abertas (a sessao do Stripe pode vir a ser paga)
     * fora do carrinho que esta a pagar. As completas ja tem encomenda.
     *
     * Conta-se pelo prazo da sessao e nao so pelo estado: nada passa a compra
     * a "expired" quando a sessao do Stripe caduca, e ela ficava "open" ate
     * ao prune (30 dias). Uma pagina do Stripe fechada gastava o codigo de
     * boas-vindas, e carrinhos abandonados esgotavam um codigo publico.
     *
     * @return Builder<Checkout>
     */
    private function openCheckouts(PromoCode $promoCode, ?int $ignoreCartId): Builder
    {
        return Checkout::query()
            ->where('promo_code_id', $promoCode->getKey())
            ->where('status', 'open')
            // Enquanto a sessao se pode pagar. Nos codigos limitados ela fica
            // com o minimo do Stripe, 30 minutos (StripeCheckout).
            ->where('expires_at', '>', now())
            ->when($ignoreCartId !== null, fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereNull('cart_id')->orWhere('cart_id', '!=', $ignoreCartId),
            ));
    }
}
