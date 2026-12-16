<?php

namespace App\Http\Controllers\Store;

use App\Customers\CustomerLoginLinks;
use App\Customers\LoginLinkBrowser;
use App\Http\Controllers\Controller;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\Variant;
use App\Newsletter\Subscriptions;
use App\Shop\LeadTime;
use App\Store\ProductDetail;
use App\Store\Seo;
use App\Stripe\MultibancoReference;
use App\Support\LocalizedUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A pagina onde o Stripe devolve o cliente (`success_url`). Chega muitas vezes
 * antes do aviso do Stripe, por isso diz "a confirmar" e a pagina atualiza-se
 * sozinha. So le: nao cria nada nem fala com o Stripe, e o link — que pode ser
 * partilhado ou guardado — nunca mostra dados pessoais.
 */
class PurchaseController extends Controller
{
    /** A folga, em minutos, para um aviso do Stripe atrasado antes de dar a sessao por perdida. */
    private const GRACE_MINUTES = 10;

    public function __construct(
        private CustomerLoginLinks $links,
        private Subscriptions $newsletter,
        private LeadTime $leadTime,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $checkout = Checkout::query()->with('order')->where('token', $token)->first();

        abort_if($checkout === null, 404);

        $state = $this->state($checkout);
        $withOrder = in_array($state, ['paid', 'awaiting_payment'], true);
        // Com encomenda, as contas e a forma de entrega sao as dela: a mao que
        // passou a CTT (portes pagos a parte) ja nao e o que a compra congelou.
        $source = $checkout->order ?? $checkout;
        $hand = $source->delivery_method === Order::DELIVERY_HAND;

        $response = Inertia::render('store/purchase', [
            'purchase' => [
                'state' => $state,
                'number' => $checkout->order?->order_number,
                'lines' => array_map(fn (array $line): array => [
                    'name' => (string) $line['product_name'],
                    'label' => $line['variant_label'] ?? null,
                    'qty' => (int) $line['qty'],
                    'lineCents' => (int) $line['line_total_cents'],
                    'isGift' => ($line['gift_campaign_id'] ?? null) !== null,
                ], $checkout->items_snapshot),
                'subtotalCents' => $source->subtotal_cents,
                'discountCents' => $source->discount_cents,
                'shippingCents' => $source->shipping_cents,
                'totalCents' => $source->total_cents,
                'leadDays' => $withOrder ? $this->leadDays($checkout) : null,
                'canSaveAccount' => $withOrder && $this->canSaveAccount($checkout),
                'delivery' => $hand ? 'hand' : 'post',
                'contactPreference' => $hand ? $this->contactPreference($checkout) : null,
                'multibanco' => $this->multibanco($checkout, $state),
                'canJoinNewsletter' => $this->canJoinNewsletter($checkout),
                // O PDF da fatura, quando o backoffice o carregou.
                'invoiceUrl' => $checkout->order !== null && $checkout->order->invoice_path !== null
                    ? route('invoice.download', $checkout->order->guest_access_token)
                    : null,
            ],
        ])->withViewData(['seo' => Seo::make(
            path: '/compra/'.$token,
            title: trans('store.purchase.title'),
            index: false,
        )])->toResponse($request);

        // Quem tem o link tem a compra: nada de Referer para os links da loja.
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        // Mostra a referencia Multibanco e o que se comprou: nada de ficar
        // em disco num computador partilhado (2.a ronda de 2026-12-10).
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }

    /**
     * "Guarda os teus dados": o link para escolher a palavra-passe (e criar a
     * conta, se ainda nao existir) vai para o email da compra, e
     * a resposta e sempre a mesma (equipa, conta desativada, o que for), para
     * quem tem o link da compra nao descobrir nada sobre esse email. Caminho
     * fixo e nao `back()`: a pagina nao manda Referer.
     */
    public function saveAccount(Request $request, string $token): RedirectResponse
    {
        $checkout = Checkout::query()->with('order')->where('token', $token)->first();

        abort_if($checkout?->order === null, 404);

        if ($this->canSaveAccount($checkout)) {
            $this->links->send($checkout->order->email, locale: app()->getLocale(), forPurchase: true);
            LoginLinkBrowser::remember($checkout->order->email);
        }

        $this->toast(trans('store.purchase.save_account_sent'));

        return redirect(LocalizedUrl::path('/compra/'.$token))
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * "Quero a newsletter": o email da compra fica por confirmar e recebe o
     * link (o email nao esta provado). A resposta e sempre a mesma, esteja a
     * pessoa inscrita ou nao, e o limite de pedidos esta na rota.
     */
    public function joinNewsletter(Request $request, string $token): RedirectResponse
    {
        $checkout = Checkout::query()->with('order')->where('token', $token)->first();

        abort_if($checkout?->order === null, 404);

        if ($this->canJoinNewsletter($checkout)) {
            $this->newsletter->request($checkout->order->email, NewsletterSubscription::SOURCE_PURCHASE, locale: app()->getLocale());
        }

        $this->toast(trans('store.newsletter.requested'));

        return redirect(LocalizedUrl::path('/compra/'.$token))
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    /**
     * So depois de pagar, com um email valido e que ainda nao recebe a
     * newsletter. Quem tem o link da compra fica a saber se esse email esta
     * inscrito, tal como o `canSaveAccount` so mostra o que serve. Nem a quem
     * marcou a caixa do passo 1 nesta compra: a inscricao (ou o email de
     * confirmacao) ja saiu com o pagamento (CheckoutSignup).
     */
    private function canJoinNewsletter(Checkout $checkout): bool
    {
        $email = PromoCode::normalizeEmail((string) $checkout->order?->email);

        return $email !== null
            && $checkout->newsletter_opt_in !== true
            && $this->state($checkout) === 'paid'
            && ! $this->newsletter->isSubscribed($email);
    }

    /**
     * Compra paga ou a espera de pagamento, com email e sem sessao de
     * cliente. Serve a oferta e o envio. O email da equipa nao se distingue
     * aqui (a pagina dizia a quem tem o link que aquele email e da equipa): o
     * CustomerLoginLinks::send e que nao lhe manda nada.
     */
    private function canSaveAccount(Checkout $checkout): bool
    {
        return PromoCode::normalizeEmail((string) $checkout->order?->email) !== null
            && in_array($this->state($checkout), ['paid', 'awaiting_payment'], true)
            && ! Auth::guard('customer')->check();
    }

    /**
     * A referencia Multibanco por pagar, a que o aviso do Stripe guardou. Nao
     * e um dado pessoal — com ela so se paga esta encomenda — e le-se da
     * encomenda, sem perguntar ao Stripe.
     *
     * @return array{entity: string, reference: string, expiresAt: string, voucherUrl: string|null}|null
     */
    private function multibanco(Checkout $checkout, string $state): ?array
    {
        $reference = $state === 'awaiting_payment' && $checkout->order !== null
            ? MultibancoReference::current($checkout->order)
            : null;

        return $reference === null ? null : [
            'entity' => $reference['entity'],
            'reference' => $reference['reference'],
            'expiresAt' => Carbon::createFromTimestamp($reference['expires_at'])->toIso8601String(),
            'voucherUrl' => $reference['voucher_url'],
        ];
    }

    /** A encomenda sabe-o; antes dela, o que a compra guardou. */
    private function contactPreference(Checkout $checkout): ?string
    {
        return $checkout->order !== null
            ? $checkout->order->contact_preference
            : ($checkout->customer['contact_preference'] ?? null);
    }

    /** Com encomenda manda ela; sem encomenda, o relogio da sessao do Stripe. */
    private function state(Checkout $checkout): string
    {
        $order = $checkout->order;

        if ($order !== null) {
            return match (true) {
                in_array($order->status, ['cancelled', 'refunded'], true), $order->payment_status === 'refunded' => 'closed',
                $order->isPaid(), $order->payment_status === 'partially_refunded' => 'paid',
                default => 'awaiting_payment',
            };
        }

        $lapsed = $checkout->status === 'open'
            && $checkout->expires_at !== null
            && $checkout->expires_at->lt(now()->subMinutes(self::GRACE_MINUTES));

        return $checkout->status === 'expired' || $lapsed ? 'expired' : 'confirming';
    }

    /**
     * O prazo mais longo entre o das pecas em stock e o das feitas por
     * encomenda. As por encomenda vao todas juntas ao LeadTime: os pratos de
     * todas as linhas arrumam-se nos mesmos dias, que a impressora e uma.
     * Null quando nenhuma linha promete nada.
     *
     * @return array{int, int}|null
     */
    private function leadDays(Checkout $checkout): ?array
    {
        $lines = $checkout->items_snapshot;
        $variantIds = array_filter(array_map(
            fn (array $line): mixed => ($line['fulfillment_mode'] ?? null) === 'made_to_order' ? ($line['variant_id'] ?? null) : null,
            $lines,
        ));
        $variants = Variant::query()->with('product')->whereIn('id', $variantIds)->get()->keyBy('id');

        $ready = false;
        $toMake = [];

        foreach ($lines as $line) {
            $mode = $line['fulfillment_mode'] ?? null;

            if ($mode === 'in_stock') {
                $ready = true;
            } elseif ($mode === 'made_to_order' && ($variant = $variants->get($line['variant_id'] ?? 0)) !== null) {
                $toMake[] = ['variant' => $variant, 'qty' => (int) ($line['qty'] ?? 1)];
            }
        }

        $made = $toMake === [] ? null : $this->leadTime->forLines($toMake);
        $longest = $ready ? ProductDetail::READY_DAYS : null;

        if ($made !== null && ($longest === null || $made[1] > $longest[1])) {
            $longest = $made;
        }

        return $longest;
    }
}
