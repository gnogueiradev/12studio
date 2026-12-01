<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Services\StoreSettings;
use App\Shop\CartCookie;
use App\Shop\CartService;
use App\Shop\Reorder;
use App\Support\LocalizedUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * O link do email do pagamento abandonado (`store.cart.recover-checkout`):
 * junta ao carrinho do cookie (ou a um novo) as linhas do checkout, aos
 * precos de hoje, e vai para o carrinho. A rota e assinada e nao precisa de
 * sessao; o URL so leva o id do checkout.
 *
 * - o que ja nao se vende fica de fora, com um aviso pelo nome;
 * - uma linha que o carrinho ja tem (o mesmo browser, ou o link aberto duas
 *   vezes) fica como esta: nunca duplica;
 * - um checkout que ja nao existe (prune) ou ja tem encomenda da o carrinho
 *   com um aviso, nunca um erro.
 *
 * O aviso e o carrinho vem no idioma do checkout.
 */
class CartRecoveryController extends Controller
{
    public function __construct(
        private CartService $carts,
        private Reorder $reorder,
        private StoreSettings $store,
    ) {}

    public function __invoke(Request $request, int $checkout): RedirectResponse
    {
        $found = Checkout::query()->whereKey($checkout)->whereNull('order_id')->first();
        $locale = $this->localeOf($found);

        $cart = $this->carts->fromRequest($request);
        $response = $this->private(redirect(LocalizedUrl::path('/carrinho', $locale)));

        if ($found === null) {
            $this->toast(trans('store.cart.recover_gone', [], $locale), 'info');

            return $response;
        }

        ['cart' => $cart, 'skipped' => $skipped] = $this->reorder->lines($cart, $this->missingLines($cart, $found));

        if ($skipped !== []) {
            $this->toast(trans('store.cart.recover_skipped', ['names' => implode(', ', $skipped)], $locale), 'warning');
        }

        return $cart === null ? $response : $response->withCookie(CartCookie::make($request, $cart));
    }

    /**
     * As linhas do checkout que o carrinho ainda nao tem (a mesma variante
     * com a mesma personalizacao).
     *
     * @return list<array{variant_id: int|null, qty: int, personalization: array<string, mixed>|null, name: string}>
     */
    private function missingLines(?Cart $cart, Checkout $checkout): array
    {
        $existing = $cart === null ? [] : $cart->items()
            ->get(['variant_id', 'personalization_hash'])
            ->map(fn (CartItem $item): string => $item->variant_id.':'.$item->personalization_hash)
            ->all();

        $lines = [];

        foreach ($checkout->items_snapshot as $line) {
            $variantId = is_numeric($line['variant_id'] ?? null) ? (int) $line['variant_id'] : null;
            $personalization = is_array($line['personalization'] ?? null) ? $line['personalization'] : null;

            if ($variantId !== null && in_array($variantId.':'.CartItem::hashFor(array_map('strval', $personalization ?? [])), $existing, true)) {
                continue;
            }

            $lines[] = [
                'variant_id' => $variantId,
                'qty' => max(1, (int) ($line['qty'] ?? 1)),
                'personalization' => $personalization,
                'name' => (string) ($line['product_name'] ?? ''),
            ];
        }

        return $lines;
    }

    /** O idioma do checkout, se a loja ainda o tiver; senao, o de omissao. */
    private function localeOf(?Checkout $checkout): string
    {
        $locale = $checkout?->locale;

        return is_string($locale) && $this->store->hasLocale($locale)
            ? $locale
            : (string) config('locales.default');
    }

    private function private(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
