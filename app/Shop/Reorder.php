<?php

namespace App\Shop;

use App\Models\Cart;
use App\Models\Order;
use App\Models\Variant;
use Illuminate\Validation\ValidationException;

/**
 * "Comprar outra vez": volta a pôr no carrinho o que uma encomenda levou — as
 * mesmas variantes, quantidades e personalizações. O preço é o de hoje (quem
 * cota é o CartQuoter) e a regra do que se vende é a de sempre (Buyable, pelo
 * CartService): o que já não se compra fica de fora e devolve-se o nome, para
 * a conta avisar em vez de falhar calada.
 *
 * A reposição das linhas (`lines`) serve também o link do pagamento
 * abandonado, que repõe as de um checkout.
 */
class Reorder
{
    public function __construct(
        private CartService $carts,
    ) {}

    /**
     * @return array{cart: ?Cart, skipped: list<string>} o carrinho (o que veio,
     *                                                   ou o criado; null se nada entrou) e os nomes do que ficou de fora
     */
    public function into(?Cart $cart, Order $order): array
    {
        $lines = [];

        // O brinde nao se volta a encomendar como peca paga.
        foreach ($order->items()->whereNull('gift_campaign_id')->with('variant.product')->get() as $item) {
            $lines[] = [
                'variant_id' => $item->variant_id,
                'variant' => $item->variant,
                'qty' => $item->qty,
                'personalization' => $item->personalization,
                'name' => $item->product_name,
            ];
        }

        return $this->lines($cart, $lines);
    }

    /**
     * Junta as linhas ao carrinho, uma a uma. Uma variante que ja nao existe
     * ou que ja nao se vende fica de fora, pelo nome. Quem ja tem a variante
     * carregada passa-a em `variant` (poupa a consulta).
     *
     * Devolve o carrinho (o que veio, ou o criado; null se nada entrou) e os
     * nomes do que ficou de fora.
     *
     * @param  iterable<array{variant_id: int|null, qty: int, personalization: array<string, mixed>|null, name: string, variant?: Variant|null}>  $lines
     * @return array{cart: ?Cart, skipped: list<string>}
     */
    public function lines(?Cart $cart, iterable $lines): array
    {
        $skipped = [];

        foreach ($lines as $line) {
            $variant = array_key_exists('variant', $line)
                ? $line['variant']
                : ($line['variant_id'] === null ? null : Variant::query()->with('product')->find($line['variant_id']));

            if (! $variant instanceof Variant) {
                $skipped[] = $line['name'];

                continue;
            }

            try {
                $cart = $this->carts->add($cart, $variant, $line['qty'], $line['personalization'] ?? []);
            } catch (ValidationException) {
                $skipped[] = $line['name'];
            }
        }

        return ['cart' => $cart, 'skipped' => $skipped];
    }
}
