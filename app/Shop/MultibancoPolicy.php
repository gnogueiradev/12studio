<?php

namespace App\Shop;

use App\Models\Checkout;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * Se uma compra da loja pode ser paga por Multibanco (revisao de seguranca
 * de 2026-12-10, decidido pelo dono).
 *
 * O Multibanco e o unico pagamento que deixa uma encomenda por pagar: ela
 * nasce quando a referencia e gerada, tira o stock da prateleira (e da Etsy)
 * e so se cancela um dia depois de a referencia expirar, uns 8 dias. Com 30
 * linhas de 20 unidades, uma pessoa esgotava a loja sem pagar nada. Por isso
 * o Multibanco so se oferece:
 *
 * - com ate `shop.multibanco.max_units_per_variant` unidades de cada variante
 *   com stock (as feitas por encomenda nao prendem nada);
 * - enquanto a loja inteira tiver menos de `shop.multibanco.max_unpaid_orders`
 *   encomendas por pagar, contando as sessoes do Stripe abertas que o
 *   oferecem (abrir dezenas e so depois gerar as referencias passava ao lado);
 * - enquanto quem compra (o IP, e a /48 em IPv6) ainda tem lugar no teto de
 *   encomendas por pagar (CheckoutService::MAX_UNPAID_PER_IP).
 *
 * Fora disso a compra faz-se na mesma, so com os pagamentos imediatos
 * (cartao, MB WAY): sem pagar, nao ha encomenda nem stock preso.
 */
final class MultibancoPolicy
{
    /** Mais unidades de uma variante com stock do que o Multibanco deixa prender. */
    public const UNITS = 'units';

    /** A loja ja tem o teto de encomendas por pagar. */
    public const SHOP = 'shop';

    /** Quem compra ja tem o teto de encomendas por pagar. */
    public const BUYER = 'buyer';

    /**
     * A razao para nao oferecer o Multibanco, ou null se se oferece.
     *
     * @param  iterable<array<string, mixed>>  $lines  as linhas do retrato (variant_id, qty, fulfillment_mode)
     */
    public function refusal(iterable $lines, ?string $ipHash, ?string $wideHash, ?int $cartId): ?string
    {
        if ($this->tooManyUnits($lines)) {
            return self::UNITS;
        }

        $shopUnpaid = $this->unpaidQuery()->count() + $this->openQuery($cartId, multibancoOnly: true)->count();

        if ($shopUnpaid >= (int) config('shop.multibanco.max_unpaid_orders', 30)) {
            return self::SHOP;
        }

        foreach ([['ip_hash', $ipHash, CheckoutService::MAX_UNPAID_PER_IP], ['ip_wide_hash', $wideHash, CheckoutService::MAX_UNPAID_PER_WIDE]] as [$column, $hash, $max]) {
            // So as sessoes que oferecem o Multibanco podem vir a ser
            // encomendas por pagar: o teto e de facto o que diz (eram 5 e na
            // pratica 9, abrindo as sessoes todas antes de gerar as
            // referencias). As outras pagam-se ou expiram.
            if ($hash !== null && $this->unpaid($column, $hash) + $this->open($column, $hash, $cartId, multibancoOnly: true) >= $max) {
                return self::BUYER;
            }
        }

        return null;
    }

    /**
     * O texto para o cliente no /finalizar, ou null quando o Multibanco se
     * oferece.
     */
    public static function message(?string $refusal): ?string
    {
        if ($refusal === null) {
            return null;
        }

        $message = trans('store.checkout.multibanco_off.'.$refusal, [
            'max' => (int) config('shop.multibanco.max_units_per_variant', 3),
        ]);

        return is_string($message) ? $message : null;
    }

    /**
     * As linhas do carrinho na forma do retrato, a partir do CartPresenter.
     *
     * @param  array<int, array<string, mixed>>  $presented
     * @return list<array{variant_id: mixed, qty: mixed, fulfillment_mode: mixed}>
     */
    public static function linesOf(array $presented): array
    {
        return array_values(array_map(fn (array $line): array => [
            'variant_id' => $line['variantId'] ?? null,
            'qty' => $line['qty'] ?? 0,
            'fulfillment_mode' => $line['mode'] ?? null,
        ], $presented));
    }

    /**
     * @param  iterable<array<string, mixed>>  $lines
     */
    private function tooManyUnits(iterable $lines): bool
    {
        $max = (int) config('shop.multibanco.max_units_per_variant', 3);
        $units = [];

        // A mesma variante em varias linhas (personalizacoes diferentes) tira
        // do mesmo stock: soma-se.
        foreach ($lines as $line) {
            if (($line['fulfillment_mode'] ?? null) !== 'in_stock' || ! is_numeric($line['variant_id'] ?? null)) {
                continue;
            }

            $variant = (int) $line['variant_id'];
            $units[$variant] = ($units[$variant] ?? 0) + (int) ($line['qty'] ?? 0);

            if ($units[$variant] > $max) {
                return true;
            }
        }

        return false;
    }

    /** Encomendas da loja por pagar de quem tem este HMAC do IP. */
    public function unpaid(string $column, string $hash): int
    {
        return $this->unpaidQuery()->where("checkouts.{$column}", $hash)->count();
    }

    /**
     * Sessoes do Stripe ainda abertas noutros carrinhos de quem tem este
     * HMAC do IP. `$multibancoOnly`: so as que oferecem o Multibanco (as de
     * antes desta coluna, nulas, ofereciam).
     */
    public function open(string $column, string $hash, ?int $exceptCartId, bool $multibancoOnly = false): int
    {
        return $this->openQuery($exceptCartId, $multibancoOnly)->where($column, $hash)->count();
    }

    /** @return Builder<Order> */
    private function unpaidQuery(): Builder
    {
        return Order::query()
            ->where('orders.status', 'pending_payment')
            ->where('orders.payment_status', 'pending')
            ->join('checkouts', 'checkouts.order_id', '=', 'orders.id');
    }

    /** @return Builder<Checkout> */
    private function openQuery(?int $exceptCartId, bool $multibancoOnly): Builder
    {
        return Checkout::query()
            ->where('status', 'open')
            ->whereNull('order_id')
            ->where('expires_at', '>', now())
            ->when($exceptCartId !== null, fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereNull('cart_id')->orWhere('cart_id', '!=', $exceptCartId),
            ))
            ->when($multibancoOnly, fn (Builder $query) => $query->where(
                fn (Builder $query) => $query->whereNull('multibanco')->orWhere('multibanco', true),
            ));
    }
}
