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
 * Os links dos emails que voltam a encher o carrinho: o do pagamento
 * abandonado (`store.cart.recover-checkout`, as linhas de um checkout) e o do
 * carrinho abandonado (`store.cart.recover-cart`, as de um carrinho
 * guardado). Juntam ao carrinho do cookie (ou a um novo) essas linhas, aos
 * precos de hoje, e vao para o carrinho. As rotas sao assinadas e nao
 * precisam de sessao; o URL so leva o id.
 *
 * - o que ja nao se vende fica de fora, com um aviso pelo nome;
 * - uma linha que o carrinho ja tem (o mesmo browser, ou o link aberto duas
 *   vezes) fica como esta: nunca duplica;
 * - um checkout que ja nao existe (prune) ou ja tem encomenda, ou um
 *   carrinho que ja nao existe ou ficou vazio, da o carrinho com um aviso,
 *   nunca um erro;
 * - o carrinho guardado nunca passa a ser o do cookie: as linhas sao
 *   copiadas e o token dele nunca vai para o browser. Se o link e o do
 *   proprio carrinho do cookie, so se mostra o carrinho.
 *
 * O aviso e o carrinho vem no idioma do checkout; os do carrinho, no de
 * omissao (o carrinho nao guarda idioma).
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

        if ($found === null) {
            return $this->gone($locale);
        }

        return $this->refill($request, $this->carts->fromRequest($request), $this->checkoutLines($found), $locale);
    }

    public function cart(Request $request, int $cart): RedirectResponse
    {
        $locale = (string) config('locales.default');
        $saved = Cart::query()->find($cart);
        $current = $this->carts->fromRequest($request);

        // O link do proprio carrinho do cookie: ja tem tudo.
        if ($saved !== null && $current !== null && $saved->is($current)) {
            return $this->toCart($locale);
        }

        $lines = $saved === null ? [] : $this->cartLines($saved);

        if ($lines === []) {
            return $this->gone($locale);
        }

        return $this->refill($request, $current, $lines, $locale);
    }

    /**
     * Junta ao carrinho do cookie as linhas que ele ainda nao tem (a mesma
     * variante com a mesma personalizacao) e avisa do que ficou de fora.
     *
     * @param  list<array{variant_id: int|null, qty: int, personalization: array<string, mixed>|null, name: string}>  $lines
     */
    private function refill(Request $request, ?Cart $cart, array $lines, string $locale): RedirectResponse
    {
        ['cart' => $cart, 'skipped' => $skipped] = $this->reorder->lines($cart, $this->missingLines($cart, $lines));

        if ($skipped !== []) {
            $this->toast(trans('store.cart.recover_skipped', ['names' => implode(', ', $skipped)], $locale), 'warning');
        }

        $response = $this->toCart($locale);

        return $cart === null ? $response : $response->withCookie(CartCookie::make($request, $cart));
    }

    private function gone(string $locale): RedirectResponse
    {
        $this->toast(trans('store.cart.recover_gone', [], $locale), 'info');

        return $this->toCart($locale);
    }

    /**
     * @param  list<array{variant_id: int|null, qty: int, personalization: array<string, mixed>|null, name: string}>  $lines
     * @return list<array{variant_id: int|null, qty: int, personalization: array<string, mixed>|null, name: string}>
     */
    private function missingLines(?Cart $cart, array $lines): array
    {
        $existing = $cart === null ? [] : $cart->items()
            ->get(['variant_id', 'personalization_hash'])
            ->map(fn (CartItem $item): string => $item->variant_id.':'.$item->personalization_hash)
            ->all();

        return array_values(array_filter($lines, fn (array $line): bool => $line['variant_id'] === null
            || ! in_array($line['variant_id'].':'.CartItem::hashFor(array_map('strval', $line['personalization'] ?? [])), $existing, true)));
    }

    /**
     * As linhas do checkout.
     *
     * @return list<array{variant_id: int|null, qty: int, personalization: array<string, mixed>|null, name: string}>
     */
    private function checkoutLines(Checkout $checkout): array
    {
        $lines = [];

        foreach ($checkout->items_snapshot as $line) {
            // O brinde nao volta como peca paga: o carrinho torna a oferece-lo
            // se ainda chegar ao escalao.
            if (($line['gift_campaign_id'] ?? null) !== null) {
                continue;
            }

            $lines[] = [
                'variant_id' => is_numeric($line['variant_id'] ?? null) ? (int) $line['variant_id'] : null,
                'qty' => max(1, (int) ($line['qty'] ?? 1)),
                'personalization' => is_array($line['personalization'] ?? null) ? $line['personalization'] : null,
                'name' => (string) ($line['product_name'] ?? ''),
            ];
        }

        return $lines;
    }

    /**
     * As linhas do carrinho guardado, com o nome do produto para o aviso.
     *
     * @return list<array{variant_id: int|null, qty: int, personalization: array<string, mixed>|null, name: string}>
     */
    private function cartLines(Cart $cart): array
    {
        $lines = [];

        foreach ($cart->items()->with('variant.product')->get() as $item) {
            $lines[] = [
                'variant_id' => $item->variant_id,
                'qty' => max(1, $item->qty),
                'personalization' => $item->personalization,
                'name' => (string) $item->variant->product->name,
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

    /** O carrinho, sem indexar nem passar o link a quem vem a seguir. */
    private function toCart(string $locale): RedirectResponse
    {
        $response = redirect(LocalizedUrl::path('/carrinho', $locale));
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
