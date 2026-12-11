<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\RequestShippingAbroadRequest;
use App\Services\ConversationService;
use App\Shop\CartQuoter;
use App\Shop\CartService;
use App\Shop\Countries;
use App\Shop\QuoteLine;
use App\Support\LocalizedUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * "Moras fora de Portugal?" no /finalizar. A loja so vende para Portugal,
 * mas pode enviar para outro pais se o cliente pagar os portes: este pedido
 * abre uma conversa (tipo `shipping`) com o carrinho e a morada, e a loja
 * responde com um orcamento (Conversa → Criar rascunho → Emitir orcamento).
 *
 * O carrinho vem do cookie e e o CartQuoter que o le: so as linhas que se
 * podem comprar, com os precos de agora. Nada se cobra nem se reserva aqui.
 */
class ShippingAbroadController extends Controller
{
    public function __construct(
        private CartService $carts,
        private CartQuoter $quoter,
        private ConversationService $conversations,
    ) {}

    public function store(RequestShippingAbroadRequest $request): RedirectResponse
    {
        // Spam: a mesma resposta que um envio a serio, com um link que nao
        // leva a lado nenhum (como no ConversationController).
        if ($request->isSpam()) {
            return $this->opened(Str::random(ConversationService::TOKEN_LENGTH));
        }

        $customer = $request->customer();
        $cart = $this->carts->fromRequest($request);
        $lines = $cart === null ? [] : array_values(array_filter(
            $this->quoter->quote($cart, $customer['email'])->lines,
            fn (QuoteLine $line): bool => $line->problem === null,
        ));

        if ($lines === []) {
            throw ValidationException::withMessages(['cart' => trans('store.checkout.errors.cart')]);
        }

        $country = (string) $request->validated('country');
        $locale = app()->getLocale();
        $message = trim((string) $request->validated('message'));

        [, $token] = $this->conversations->open([
            'type' => 'shipping',
            'name' => $customer['name'],
            'email' => $customer['email'],
            'phone' => $customer['phone'],
            'locale' => $locale,
            'message' => $message !== '' ? $message : trans('store.checkout.abroad.default_message', [
                'country' => Countries::name($country, $locale),
            ]),
            'details' => [
                'country' => $country,
                'address' => $request->address(),
                'items' => array_map(fn (QuoteLine $line): array => [
                    'variant_id' => $line->variant->id,
                    'product_name' => $line->productName,
                    'variant_label' => $line->variantLabel,
                    'sku' => $line->sku,
                    'qty' => $line->qty,
                    'unit_cents' => $line->unitCents + $line->surchargeCents,
                    'surcharge_cents' => $line->surchargeCents,
                    'vat_rate' => $line->vatRate,
                    'mode' => $line->mode,
                    'personalization' => $line->personalization,
                ], $lines),
                'subtotal_cents' => array_sum(array_map(fn (QuoteLine $line): int => $line->lineCents, $lines)),
            ],
        ], ip: $request->ip());

        return $this->opened($token);
    }

    private function opened(string $token): RedirectResponse
    {
        Inertia::flash('conversation', ['url' => LocalizedUrl::path('/conversa/'.$token)]);

        return back();
    }
}
