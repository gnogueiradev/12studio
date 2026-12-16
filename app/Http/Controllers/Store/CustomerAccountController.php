<?php

namespace App\Http\Controllers\Store;

use App\Customers\CustomerDirectory;
use App\Customers\CustomerSession;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shop\UpdateCustomerDetailsRequest;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PromoCode;
use App\Models\User;
use App\Newsletter\Subscriptions;
use App\Shop\CartCookie;
use App\Shop\CartService;
use App\Shop\Personalization\PersonalizationDisplay;
use App\Shop\Reorder;
use App\Shop\ShippingSwitchOffers;
use App\Store\Seo;
use App\Store\VerifiedReviews;
use App\Stripe\StripeClient;
use App\Support\LocalizedUrl;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A conta do cliente (guarda `customer`): as encomendas ligadas a ela, os
 * dados de entrega, o interruptor das ofertas e o "comprar outra vez".
 * Tudo sai sem indexar e sem Referer — são dados pessoais. Por isso também as
 * respostas das escritas vão para um caminho fixo e não para `back()`: sem
 * Referer, o `back()` não sabia voltar.
 */
class CustomerAccountController extends Controller
{
    public function __construct(
        private CustomerDirectory $customers,
        private CartService $carts,
        private Reorder $reorder,
        private Subscriptions $newsletter,
        private ShippingSwitchOffers $shippingOffers,
        private StripeClient $stripe,
    ) {}

    public function show(Request $request): Response
    {
        $user = $this->user();
        $address = $user->addresses()->where('is_default', true)->first();

        return $this->private(Inertia::render('store/account/index', [
            'account' => [
                // Vazio enquanto for so a parte do email antes do @.
                'name' => $user->givenName(),
                'email' => (string) $user->email,
                'phone' => (string) $user->phone,
                'nif' => (string) $user->nif,
                'line1' => (string) $address?->line1,
                'line2' => (string) $address?->line2,
                'postalCode' => (string) $address?->postal_code,
                'city' => (string) $address?->city,
                'offers' => $user->marketing_opt_out_at === null,
                'newsletter' => $this->newsletter->isSubscribed((string) $user->email),
            ],
            'orders' => Order::query()
                ->where('user_id', $user->id)
                ->latest()
                ->latest('id')
                ->get()
                ->map(fn (Order $order): array => [
                    'number' => $order->order_number,
                    'date' => $order->created_at?->toIso8601String(),
                    'totalCents' => $order->total_cents,
                    'status' => $order->status,
                    'delivery' => $order->isHandDelivery() ? 'hand' : 'post',
                    'tracking' => $this->tracking($order),
                ])
                ->all(),
        ])->withViewData(['seo' => Seo::make(path: '/conta', title: trans('store.account.title'), index: false)])
            ->toResponse($request));
    }

    /** Só as encomendas desta conta: de outra, 404 como se não existisse. */
    public function order(Request $request, string $number): Response
    {
        $order = $this->owned($number);

        return $this->private(Inertia::render('store/account/order', [
            'order' => [
                'number' => $order->order_number,
                'date' => $order->created_at?->toIso8601String(),
                'status' => $order->status,
                'delivery' => $order->isHandDelivery() ? 'hand' : 'post',
                'contactPreference' => $order->isHandDelivery() ? $order->contact_preference : null,
                'tracking' => $this->tracking($order),
                'shippingOffer' => $this->shippingOffer($order),
                'lines' => $order->items->map(fn (OrderItem $item): array => [
                    'name' => $item->product_name,
                    'label' => $item->variant_label,
                    'qty' => $item->qty,
                    'lineCents' => $item->line_total_cents,
                    'isGift' => $item->isGift(),
                    'personalization' => PersonalizationDisplay::pairs($item->variant?->product, $item->personalization ?? [], app()->getLocale()),
                ])->all(),
                'address' => $this->addressLines($order),
                'subtotalCents' => $order->subtotal_cents,
                'discountCents' => $order->discount_cents,
                'shippingCents' => $order->shipping_cents,
                'totalCents' => $order->total_cents,
                'canReorder' => $order->items->contains(fn (OrderItem $item): bool => $item->variant_id !== null),
                'reviewUrl' => VerifiedReviews::link($order, app()->getLocale()),
                // O PDF da fatura, quando o backoffice o carregou.
                'invoiceUrl' => $order->invoice_path === null ? null : route('invoice.download', $order->guest_access_token),
            ],
        ])->withViewData(['seo' => Seo::make(path: '/conta', title: trans('store.account.title'), index: false)])
            ->toResponse($request));
    }

    public function updateDetails(UpdateCustomerDetailsRequest $request): Response
    {
        $this->customers->saveDetails($this->user(), $request->customer(), $request->address());
        $this->toast(trans('store.account.details_saved'));

        return $this->private(redirect(LocalizedUrl::path('/conta')));
    }

    /** `enabled` é o interruptor tal como o cliente o vê: ligado = recebe ofertas. */
    public function updateOffers(Request $request): Response
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        // forceFill: a recusa não está no #[Fillable] da conta.
        $this->user()->forceFill(['marketing_opt_out_at' => $enabled ? null : now()])->save();
        $this->toast(trans($enabled ? 'store.account.offers_on' : 'store.account.offers_off'));

        return $this->private(redirect(LocalizedUrl::path('/conta')));
    }

    /**
     * A newsletter mensal, à parte das ofertas. A conta tem o email provado
     * (confirmou o registo, definiu a palavra-passe por link, ou entrou pelo
     * Google): ligar inscreve logo, sem confirmação.
     */
    public function updateNewsletter(Request $request): Response
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $user = $this->user();

        if ($enabled) {
            $this->newsletter->subscribeVerified((string) $user->email, NewsletterSubscription::SOURCE_ACCOUNT, $user, locale: app()->getLocale());
        } else {
            $subscription = NewsletterSubscription::query()
                ->where('email', PromoCode::normalizeEmail((string) $user->email))
                ->first();

            if ($subscription !== null) {
                $this->newsletter->unsubscribe($subscription);
            }
        }

        $this->toast(trans($enabled ? 'store.account.newsletter_on' : 'store.account.newsletter_off'));

        return $this->private(redirect(LocalizedUrl::path('/conta')));
    }

    /**
     * Mudar a palavra-passe: pede a atual. Quem não a sabe (entrou sempre com
     * o Google, ou era cliente de uma compra sem conta) usa o "Esqueci-me". O
     * `remember_token` roda: o "manter a sessão" dos outros aparelhos deixa de
     * servir.
     */
    public function updatePassword(Request $request): Response
    {
        $user = $this->user();

        $data = $request->validate([
            'current_password' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
        ], [], [
            'current_password' => trans('store.attributes.current_password'),
            'password' => trans('store.attributes.password'),
        ]);

        if (! Hash::check($data['current_password'], $user->password)) {
            return $this->private(redirect(LocalizedUrl::path('/conta'))
                ->withErrors(['current_password' => trans('store.account.password_current_wrong')]));
        }

        // "Manter a sessao" fica como estava neste browser.
        $guard = Auth::guard('customer');
        $remember = $guard instanceof SessionGuard && $request->cookies->has($guard->getRecallerName());

        $user->password = Hash::make($data['password']);
        $user->setRememberToken(Str::random(60));
        $user->save();
        // Links de "Esqueci-me" e registos por confirmar ficam sem valor: um
        // deles desfazia a palavra-passe que se acabou de escolher.
        $this->customers->endPendingLinks((string) $user->email);

        // Este browser continua dentro (com o cookie "lembrar" novo, se o
        // tinha); as outras sessoes saem na pagina seguinte.
        $guard->login($user, $remember);
        // Id de sessao novo, como em qualquer entrada: um id que tenha sido
        // apanhado antes da mudanca deixa de servir.
        $request->session()->regenerate();
        CustomerSession::mark($request, $user);
        $this->toast(trans('store.account.password_saved'));

        return $this->private(redirect(LocalizedUrl::path('/conta')));
    }

    /**
     * Põe no carrinho o que a encomenda levou, ao preço de hoje, e segue para
     * ele. O que já não se vende fica de fora e avisa-se pelo nome; se nada
     * entrou, não se cria carrinho nenhum.
     */
    public function reorder(Request $request, string $number): Response
    {
        $order = $this->owned($number);

        ['cart' => $cart, 'skipped' => $skipped] = $this->reorder->into($this->carts->fromRequest($request), $order);

        if ($cart === null) {
            $this->toast(trans('store.account.reorder_nothing'), 'error');

            return $this->private(redirect(LocalizedUrl::path('/conta/encomendas/'.$order->order_number)));
        }

        if ($skipped !== []) {
            $this->toast(trans('store.account.reorder_skipped', ['names' => implode(', ', $skipped)]), 'warning');
        }

        return $this->private(redirect(LocalizedUrl::path('/carrinho'))
            ->withCookie(CartCookie::make($request, $cart)));
    }

    /**
     * A proposta de envio por CTT em aberto: o botao da conta leva ao link de
     * pagamento dos portes. Nada se mostra numa encomenda ja fechada.
     *
     * @return array{url: string, amountCents: int}|null
     */
    private function shippingOffer(Order $order): ?array
    {
        // Sem o Stripe ligado o link da proposta dava 404.
        if (! $this->stripe->isEnabled()) {
            return null;
        }

        $offer = $order->openShippingSwitchOffer();

        return $offer === null || ! ShippingSwitchOffers::payable($offer, $order) ? null : ['url' => $this->shippingOffers->url($offer), 'amountCents' => $offer->amount_cents];
    }

    private function user(): User
    {
        $user = Auth::guard('customer')->user();

        return $user instanceof User ? $user : abort(404);
    }

    private function owned(string $number): Order
    {
        return Order::query()
            ->with('items.variant.product')
            ->where('user_id', $this->user()->id)
            ->where('order_number', $number)
            ->firstOrFail();
    }

    /**
     * O seguimento só se tem número ou endereço; o link só se for http(s): vem
     * do backoffice, e um `javascript:` nunca vai para um href.
     *
     * @return array{number: string|null, url: string|null}|null
     */
    private function tracking(Order $order): ?array
    {
        $url = $order->tracking_url !== null && preg_match('#^https?://#i', $order->tracking_url) === 1
            ? $order->tracking_url
            : null;

        if ($order->tracking_number === null && $url === null) {
            return null;
        }

        return ['number' => $order->tracking_number, 'url' => $url];
    }

    /**
     * A morada de envio em linhas, para ler.
     *
     * @return list<string>|null
     */
    private function addressLines(Order $order): ?array
    {
        $address = $order->shipping_address;

        if ($address === null) {
            return null;
        }

        return array_values(array_filter([
            $address['name'] ?? null,
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            trim(($address['postalCode'] ?? '').' '.($address['city'] ?? '')),
        ], fn (mixed $line): bool => is_string($line) && $line !== ''));
    }

    private function private(Response $response): Response
    {
        // Nem copia em cache do browser ou de um proxy (revisao de seguranca
        // de 2026-12-10): com o historico do Inertia encriptado (a rota leva
        // `inertia.encrypt`), o "Voltar" depois de sair nao mostra o NIF nem
        // a morada a quem usar o computador a seguir.
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
