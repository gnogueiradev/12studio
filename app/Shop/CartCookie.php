<?php

namespace App\Shop;

use App\Models\Cart;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie as CookieJar;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * O cookie que leva o token do carrinho, partilhado por quem escreve num
 * carrinho (o CartController e o "comprar outra vez" da conta): um so sitio
 * para o nome, o prazo e as flags.
 */
final class CartCookie
{
    /**
     * Renovado a cada escrita: o prazo conta desde a última, como o prune dos
     * carrinhos.
     */
    public static function make(Request $request, Cart $cart): Cookie
    {
        return new Cookie(
            (string) config('shop.cart.cookie'),
            $cart->token,
            now()->addDays((int) config('shop.cart.days')),
            '/',
            null,
            (bool) (config('session.secure') ?? $request->isSecure()),
            true,
            false,
            Cookie::SAMESITE_LAX,
        );
    }

    /** Volta à página com o carrinho no flash e o cookie renovado. */
    public static function saved(Request $request, Cart $cart): RedirectResponse
    {
        Inertia::flash('cart', CartPresenter::make($cart));

        return back()->withCookie(self::make($request, $cart));
    }

    /**
     * A sessao de cliente acabou: o browser larga o carrinho, que fica com a
     * conta (e com o lembrete dela). O que se mexer depois nasce num carrinho
     * novo, de visitante; num computador partilhado, quem vem a seguir nao ve
     * nem mexe no da conta. Sai tambem deste pedido, que ainda pode escrever.
     */
    public static function forget(Request $request): void
    {
        $name = (string) config('shop.cart.cookie');

        $request->cookies->remove($name);
        CookieJar::queue(CookieJar::forget($name, '/'));
    }

    /**
     * A entrada na conta: sem carrinho com artigos neste browser, volta o
     * ultimo da conta. Um carrinho de visitante com artigos fica (passa a ser
     * do cliente na proxima escrita), um de outra conta sai sempre, e um
     * carrinho da equipa nunca tem dono.
     */
    public static function restore(Request $request, User $user): void
    {
        $current = app(CartService::class)->fromRequest($request);

        // O carrinho de outra conta (a sessao dela acabou por tempo, sem
        // "Sair", e o cookie de 30 dias ficou) nunca passa para esta: quem
        // entra nao ve o que o outro la pos, nem lho tira na proxima escrita.
        $foreign = $current !== null && $current->user_id !== null && (int) $current->user_id !== (int) $user->id;

        if (! $foreign && $current !== null && $current->items()->exists()) {
            return;
        }

        $cart = Cart::query()
            ->where('user_id', $user->id)
            ->whereHas('items')
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->first();

        if ($cart !== null) {
            CookieJar::queue(self::make($request, $cart));
        } elseif ($foreign) {
            self::forget($request);
        }
    }
}
