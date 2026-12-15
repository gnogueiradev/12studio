<?php

namespace App\Http\Controllers;

use App\Models\ShippingSwitchOffer;
use App\Shop\ShippingSwitchOffers;
use App\Store\Seo;
use App\Stripe\StripeCheckout;
use App\Stripe\StripeClient;
use App\Stripe\StripeException;
use App\Support\LocalizedUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Os portes de uma proposta de envio por CTT: /portes/{token}, o link que o
 * dono manda quando nao consegue combinar a entrega em mao.
 *
 * Como o /pagar: abrir o link nao cria nada no Stripe (os mensageiros abrem-no
 * sozinhos para a pre-visualizacao), a sessao so nasce no botao, e a pagina
 * nunca mostra morada, email nem telefone. O valor e sempre o da proposta
 * (amount_cents), congelado quando o dono a fez; nada do que vem do browser
 * entra na cobranca.
 */
class ShippingSwitchPaymentController extends Controller
{
    /** Estados em que o "vamos enviar pelos CTT" ja nao e verdade. */
    private const PAST_SENDING = ['shipped', 'delivered', 'cancelled', 'refunded'];

    public function show(Request $request, StripeClient $stripe, string $token): SymfonyResponse
    {
        $offer = $this->offer($stripe, $token);

        $response = Inertia::render('store/shipping-switch', [
            'state' => $this->state($offer),
            'orderNumber' => $offer->order->order_number,
            'amountCents' => $offer->amount_cents,
            'returning' => $request->boolean('pago'),
        ])->withViewData(['seo' => Seo::make(
            path: '/portes/'.$token,
            title: trans('store.shipping_switch.title'),
            index: false,
        )])->toResponse($request);

        // Quem tem o link tem a encomenda: nem motores de busca, nem caches,
        // nem Referer para os links de fora.
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    public function pay(StripeClient $stripe, StripeCheckout $checkout, string $token): SymfonyResponse|RedirectResponse
    {
        $offer = $this->offer($stripe, $token);
        $page = url(LocalizedUrl::path('/portes/'.$token));

        if ($this->state($offer) !== 'payable') {
            return redirect($page);
        }

        try {
            $url = $checkout->startForShippingSwitch($offer, $page);
        } catch (StripeException $exception) {
            // O cliente nao precisa de saber o que o Stripe disse; o dono sim.
            report($exception);

            return redirect($page)->withErrors(['payment' => trans('store.shipping_switch.error')]);
        }

        if ($url === StripeCheckout::PROCESSING) {
            return redirect($page.'?pago=1');
        }

        return Inertia::location($url);
    }

    private function offer(StripeClient $stripe, string $token): ShippingSwitchOffer
    {
        abort_unless($stripe->isEnabled(), 404);

        return ShippingSwitchOffer::query()->with('order')->where('token', $token)->firstOrFail();
    }

    /**
     * paid: os portes ja estao pagos (paid_closed quando a encomenda ja seguiu
     * ou fechou depois: sem o "vamos enviar"). unavailable: a proposta foi
     * retirada, ou a encomenda ja nao esta em entrega em mao por fechar;
     * refund quando o cliente chegou a pagar essa proposta morta (o aviso do
     * Stripe guardou o pagamento nela sem a dar por paga). payable: o botao.
     * refunded ganha a todos: os portes ja voltaram ao cliente por inteiro.
     */
    private function state(ShippingSwitchOffer $offer): string
    {
        return match (true) {
            $offer->refunded_at !== null => 'refunded',
            $offer->status === ShippingSwitchOffer::PAID => in_array($offer->order->status, self::PAST_SENDING, true) ? 'paid_closed' : 'paid',
            ShippingSwitchOffers::payable($offer, $offer->order) => 'payable',
            $offer->stripe_payment_intent_id !== null => 'refund',
            default => 'unavailable',
        };
    }
}
