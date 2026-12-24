<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\AddToCartRequest;
use App\Http\Requests\Shop\ApplyPromoCodeRequest;
use App\Http\Requests\Shop\ChooseGiftRequest;
use App\Http\Requests\Shop\UpdateCartItemPersonalizationRequest;
use App\Http\Requests\Shop\UpdateCartItemRequest;
use App\Models\Cart;
use App\Models\Variant;
use App\Shop\CartCookie;
use App\Shop\CartPresenter;
use App\Shop\CartService;
use App\Shop\HandDelivery;
use App\Shop\PromoEmailProbes;
use App\Store\Seo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O carrinho de quem compra sem conta. O token vive num cookie; só o
 * "adicionar" cria o carrinho (e o cookie), e uma leitura nunca cria nada.
 * As escritas voltam à página de onde vieram, com o carrinho já feito conta
 * no flash `cart`.
 */
class CartController extends Controller
{
    public function __construct(
        private CartService $carts,
        private PromoEmailProbes $probes,
        private HandDelivery $handDelivery,
    ) {}

    public function show(Request $request): Response
    {
        // O carrinho e de cada visitante: nao e para os motores de busca.
        return Inertia::render('store/cart', [
            // Com sessao, as contas sao as do email da conta (codigo pessoal, escalao do brinde).
            'cart' => CartPresenter::make($this->current($request), Auth::guard('customer')->user()?->email),
            // Para a linha "Em Gaia? A entrega em mao e gratis".
            'handDeliveryOn' => $this->handDelivery->available(),
        ])->withViewData(['seo' => Seo::make(
            path: '/carrinho',
            title: trans('store.cart.title'),
            index: false,
        )]);
    }

    public function add(AddToCartRequest $request): RedirectResponse
    {
        $variant = Variant::query()->find($request->integer('variant_id'))
            ?? throw ValidationException::withMessages(['qty' => trans('store.cart.errors.not_buyable')]);

        $cart = $this->carts->add(
            $this->current($request),
            $variant,
            $request->integer('qty'),
            (array) $request->validated('personalization', []),
        );

        return CartCookie::saved($request, $cart);
    }

    public function update(UpdateCartItemRequest $request, int $item): RedirectResponse
    {
        $cart = $this->mine($request);

        $this->carts->setQty($cart, $cart->items()->findOrFail($item), $request->integer('qty'));

        return CartCookie::saved($request, $cart);
    }

    public function personalize(UpdateCartItemPersonalizationRequest $request, int $item): RedirectResponse
    {
        $cart = $this->mine($request);

        $this->carts->setPersonalization(
            $cart,
            $cart->items()->findOrFail($item),
            (array) $request->validated('personalization', []),
        );

        return CartCookie::saved($request, $cart);
    }

    public function remove(Request $request, int $item): RedirectResponse
    {
        $cart = $this->mine($request);

        $this->carts->remove($cart, $cart->items()->findOrFail($item));

        return CartCookie::saved($request, $cart);
    }

    public function promo(ApplyPromoCodeRequest $request): RedirectResponse
    {
        $cart = $this->mine($request);

        $this->carts->setPromoCode($cart, (string) $request->validated('promo_code'));

        return CartCookie::saved($request, $cart);
    }

    public function gift(ChooseGiftRequest $request): RedirectResponse
    {
        $cart = $this->mine($request);
        $variant = Variant::query()->find($request->integer('variant_id'))
            ?? throw ValidationException::withMessages(['gift' => trans('store.cart.gift.unavailable')]);

        // Com sessao vale o email da conta; senao, o que o checkout escreveu.
        $email = Auth::guard('customer')->user()->email ?? $request->validated('email');
        $email = is_string($email) && $email !== '' ? $email : null;

        // Com um codigo, o email do checkout diz se ja o usou: conta para o
        // mesmo teto de emails por visitante e por carrinho do
        // /finalizar/codigo (App\Shop\PromoEmailProbes). O email da conta e
        // sempre o mesmo, por isso nao conta.
        if ($email !== null && $cart->promo_code !== null && Auth::guard('customer')->guest()
            && ! $this->probes->allow($request, $cart->id, $email)) {
            throw ValidationException::withMessages(['email' => trans('store.checkout.errors.promo_emails')]);
        }

        $this->carts->setGift($cart, $variant, (array) $request->validated('personalization', []), $email);

        $response = CartCookie::saved($request, $cart);

        if ($email !== null) {
            Inertia::flash('cart', CartPresenter::make($cart, $email));
        }

        return $response;
    }

    public function removePromo(Request $request): RedirectResponse
    {
        $cart = $this->mine($request);

        $this->carts->setPromoCode($cart, null);

        return CartCookie::saved($request, $cart);
    }

    /** O carrinho do cookie, se houver; nunca cria. */
    private function current(Request $request): ?Cart
    {
        return $this->carts->fromRequest($request);
    }

    /** O carrinho do cookie para as escritas que só fazem sentido com um: sem ele, 404. */
    private function mine(Request $request): Cart
    {
        return $this->current($request) ?? abort(404);
    }
}
