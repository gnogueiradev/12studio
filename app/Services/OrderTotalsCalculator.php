<?php

namespace App\Services;

use App\Shop\ShippingZones;
use App\Support\OrderTotals;

/**
 * As contas do total de uma encomenda, num so sitio: a loja e o backoffice
 * usam as mesmas.
 *
 *     total = subtotal - desconto + portes + ajuste
 *
 * O ajuste e o valor com sinal que o dono acerta depois de a encomenda existir.
 * Fica na conta porque e parte do total que o dashboard e a ficha de cliente
 * somam em SQL.
 */
class OrderTotalsCalculator
{
    /**
     * @param  int|null  $shippingCents  Os portes decididos a mao; null usa os sugeridos.
     */
    public function calculate(
        int $subtotalCents,
        int $discountCents = 0,
        ?int $shippingCents = null,
        int $adjustmentCents = 0,
    ): OrderTotals {
        $shipping = $shippingCents ?? $this->suggestedShipping($subtotalCents, $discountCents);

        return new OrderTotals(
            subtotalCents: $subtotalCents,
            discountCents: $discountCents,
            shippingCents: $shipping,
            adjustmentCents: $adjustmentCents,
            totalCents: $subtotalCents - $discountCents + $shipping + $adjustmentCents,
        );
    }

    /**
     * Os portes nacionais. O limite olha para o que o cliente paga pelas pecas,
     * ja com o desconto: um carrinho de 25 € com um codigo de 5 € paga 20 € e
     * paga portes.
     */
    public function suggestedShipping(int $subtotalCents, int $discountCents = 0): int
    {
        return $this->freeShippingLeft($subtotalCents, $discountCents) === 0
            ? 0
            : (int) config('shop.shipping.national_cents');
    }

    /**
     * Os portes sugeridos para a morada: Portugal e Espanha como os
     * nacionais (com os portes gratis, contados ja com o desconto), as outras
     * zonas pelo valor da zona, sem portes gratis. null: a zona nao tem valor
     * definido e os portes combinam-se com o cliente.
     */
    public function suggestedShippingTo(int $subtotalCents, ?string $country, ?string $postalCode = null, int $discountCents = 0): ?int
    {
        $zone = ShippingZones::zone($country, $postalCode);

        return ShippingZones::hasFreeShipping($zone)
            ? $this->suggestedShipping($subtotalCents, $discountCents)
            : ShippingZones::rateCents($zone);
    }

    /**
     * Quanto falta, ja com o desconto, para os portes gratis.
     */
    public function freeShippingLeft(int $subtotalCents, int $discountCents = 0): int
    {
        return max(0, (int) config('shop.shipping.free_above_cents') - max(0, $subtotalCents - $discountCents));
    }
}
