<?php

namespace App\Http\Controllers\Admin;

use App\Email\Locale\MailLocale;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Http\Requests\Order\PreviewOrderTotalsRequest;
use App\Http\Requests\Order\StoreManualOrderRequest;
use App\Http\Requests\Order\UpdateOrderAdjustmentRequest;
use App\Http\Requests\Order\UpdateOrderDetailsRequest;
use App\Http\Requests\Order\UpdateOrderPaymentRequest;
use App\Http\Requests\Order\UpdateOrderStatusRequest;
use App\Mail\OrderConfirmationMail;
use App\Models\EtsyConnection;
use App\Models\Order;
use App\Models\OrderDraft;
use App\Models\Tag;
use App\Services\OrderOperations;
use App\Services\OrderQuoteService;
use App\Services\OrderService;
use App\Services\OrderTotalsCalculator;
use App\Services\PromoCodeValidator;
use App\Services\TagService;
use App\Shop\ShippingZones;
use App\Stripe\StripeException;
use App\Stripe\StripePaymentLinkService;
use App\Support\LisbonTime;
use App\Support\ManualOrderOptions;
use App\Support\Money;
use App\Support\OrderPresenter;
use App\Support\QueryText;
use App\Support\SearchText;
use App\Support\ShortDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class OrderController extends Controller
{
    public function __construct(
        private OrderService $orderService,
        private TagService $tagService,
    ) {}

    public function index(Request $request): Response
    {
        $filters = [
            'search' => trim(QueryText::query($request, 'search', '')),
            'status' => QueryText::query($request, 'status', ''),
            'payment_status' => QueryText::query($request, 'payment_status', ''),
            'sales_channel' => QueryText::query($request, 'sales_channel', ''),
            'tag' => QueryText::query($request, 'tag', ''),
            // A fonte do link (utm_source: `fb`, `ig`, `instagram`...), para
            // saber que encomendas vieram de que anuncio.
            'utm_source' => QueryText::query($request, 'utm_source', ''),
            // Forma de entrega: `hand` (em mão) ou `post` (correio, que inclui as
            // encomendas antigas sem forma gravada). Outro valor = sem filtro.
            'delivery' => in_array($delivery = QueryText::query($request, 'delivery', ''), [Order::DELIVERY_HAND, Order::DELIVERY_POST], true)
                ? $delivery
                : '',
        ];

        // Base com todos os filtros MENOS o estado. As chips de estado contam
        // sobre esta: se a contagem respeitasse o proprio filtro de estado,
        // todas as chips exceto a ativa mostrariam zero e deixariam de servir
        // para navegar.
        $scoped = fn () => Order::query()
            ->when($filters['payment_status'] !== '', fn ($query) => $query->where('payment_status', $filters['payment_status']))
            ->when($filters['sales_channel'] !== '', fn ($query) => $query->where('sales_channel', $filters['sales_channel']))
            ->when($filters['utm_source'] !== '', fn ($query) => $query->where('utm_source', $filters['utm_source']))
            ->when($filters['delivery'] === Order::DELIVERY_HAND, fn ($query) => $query->where('delivery_method', Order::DELIVERY_HAND))
            ->when($filters['delivery'] === Order::DELIVERY_POST, fn ($query) => $query->where(
                fn ($inner) => $inner->whereNull('delivery_method')->orWhere('delivery_method', '!=', Order::DELIVERY_HAND),
            ))
            ->when($filters['search'] !== '', fn ($query) => $query->where(function ($inner) use ($filters): void {
                SearchText::whereLike($inner, 'order_number', $filters['search']);
                SearchText::orWhereLike($inner, 'customer_name', $filters['search']);
                SearchText::orWhereLike($inner, 'email', $filters['search']);
            }))
            // Dentro do $scoped, como a pesquisa: filtrar por etiqueta tem de
            // reduzir as contagens das chips de estado.
            ->when($filters['tag'] !== '', fn ($query) => $query->whereHas(
                'tags',
                fn ($tag) => $tag->where('slug', $filters['tag']),
            ));

        $statusCounts = $scoped()
            ->toBase()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status')
            ->map(fn ($count): int => (int) $count)
            ->all();

        $orders = $scoped()
            ->when($filters['status'] !== '', fn ($query) => $query->where('status', $filters['status']))
            // Os artigos servem o resumo da linha ("Vaso ondulado · 2 un.").
            // Substituem o withCount('items'): com a colecao carregada, tanto a
            // contagem como a soma das quantidades saem da mesma leitura.
            ->with([
                'items' => fn ($query) => $query->select('id', 'order_id', 'product_name', 'qty')->orderBy('id'),
                'tags',
            ])
            ->orderByDesc('created_at')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (Order $order): array => [
                'id' => $order->id,
                'orderNumber' => $order->order_number,
                'customerName' => $order->customer_name,
                'email' => $order->email,
                'status' => $order->status,
                'paymentStatus' => $order->payment_status,
                'deliveryMethod' => $order->isHandDelivery() ? Order::DELIVERY_HAND : Order::DELIVERY_POST,
                'salesChannel' => $order->sales_channel,
                'utmSource' => $order->utm_source,
                'utmCampaign' => $order->utm_campaign,
                'totalCents' => $order->total_cents,
                'stockIssue' => $order->stock_issue,
                'itemsCount' => $order->items->count(),
                'itemsSummary' => $order->items->first()?->product_name,
                'itemsQty' => (int) $order->items->sum('qty'),
                'tags' => $order->tags->pluck('name')->all(),
                'createdAt' => $order->created_at?->format('Y-m-d H:i'),
                'createdAtShort' => ShortDate::of($order->created_at),
            ]);

        return Inertia::render('admin/encomendas/index', [
            'orders' => $orders,
            'filters' => $filters,
            'statusCounts' => $statusCounts,
            'draftsCount' => OrderDraft::query()
                ->where('created_by_user_id', $request->user()?->getKey())
                ->count(),
            'tagOptions' => $this->tagService->optionsFor(Tag::SCOPE_ORDER),
            // So as fontes que alguma encomenda tem: as outras dariam zero.
            'utmSourceOptions' => Order::query()
                ->whereNotNull('utm_source')
                ->distinct()
                ->orderBy('utm_source')
                ->limit(50)
                ->pluck('utm_source')
                ->all(),
            // Ha loja da Etsy de onde importar? (O botao "Importar da Etsy".)
            'etsyConnected' => (bool) config('etsy.enabled') && EtsyConnection::query()->whereNull('broken_at')->exists(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/encomendas/create', ManualOrderOptions::props());
    }

    public function store(StoreManualOrderRequest $request, OrderQuoteService $quotes): RedirectResponse
    {
        $data = $request->validated();

        try {
            $order = $quotes->createOrder($data, $request->user());
        } catch (RuntimeException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return back()->withInput();
        }

        // A checkbox so aparece quando ha email, mas o pedido vem de fora e a
        // guarda tem de estar aqui: uma venda em maos nao tem para onde enviar.
        if ($request->boolean('send_confirmation') && $order->email !== null) {
            // Em maos: sem lingua guardada, portugues (nem a da conta com este email conta).
            Mail::to($order->email)->locale(MailLocale::effective(null))->send(new OrderConfirmationMail($order));
        }

        $this->toast("Encomenda {$order->order_number} criada.");

        return to_route('admin.encomendas.show', $order);
    }

    /**
     * As contas do formulario da encomenda manual, feitas pelo mesmo servico que
     * as grava. Os portes nunca mudam sozinhos: a sugestao vai a parte, porque
     * uma venda no Vinted ou em mao nao pode levar portes a forca.
     */
    public function totals(
        PreviewOrderTotalsRequest $request,
        OrderTotalsCalculator $calculator,
        PromoCodeValidator $validator,
    ): JsonResponse {
        $subtotal = $request->subtotalCents();
        $country = $request->string('country')->value();
        $postalCode = $request->string('postal_code')->value();
        $zone = ShippingZones::zone($country, $postalCode);

        $promo = $request->filled('promo_code')
            ? $validator->validate($request->string('promo_code')->value(), $subtotal, $request->string('email')->value(), ['source' => 'manual_order_preview'])
            : null;

        $totals = $calculator->calculate(
            $subtotal,
            $promo->discountCents ?? 0,
            Money::fromDecimal($request->string('shipping_price', '0')->value()),
        );

        return response()->json([
            'subtotalCents' => $totals->subtotalCents,
            'discountCents' => $totals->discountCents,
            'shippingCents' => $totals->shippingCents,
            'totalCents' => $totals->totalCents,
            // A sugestao segue a zona da morada; null e uma zona sem valor
            // definido (portes a combinar com o cliente).
            'suggestedShippingCents' => $calculator->suggestedShippingTo($subtotal, $country, $postalCode, $promo->discountCents ?? 0),
            'shippingZone' => ['code' => $zone, 'label' => ShippingZones::label($zone)],
            'promoError' => $promo?->message,
        ]);
    }

    /**
     * O botao "Gerar link de pagamento". Responde com o URL em vez de redirecionar:
     * so existe para o copiar agora, e gerar outra vez devolve o mesmo.
     */
    public function paymentLink(AdminActionRequest $request, Order $order, StripePaymentLinkService $links): JsonResponse
    {
        try {
            $link = $links->create($order);
        } catch (StripeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }

        return response()->json(['url' => $link->url, 'expiresAt' => $link->expiresAt]);
    }

    public function show(Order $order, OrderOperations $operations, OrderQuoteService $quotes): Response
    {
        $order->load('approvedQuote.attachments');
        $quote = $order->approvedQuote;

        return Inertia::render('admin/encomendas/show', [
            'order' => OrderPresenter::detail($order),
            'operations' => [
                'currency' => $order->currency,
                'promisedOn' => $order->promised_ship_on?->format('Y-m-d'),
                'shippingCostCents' => $order->shipping_cost_cents,
                'paymentFeeCents' => $order->payment_fee_cents,
                'otherCostCents' => $order->other_cost_cents,
                'margin' => $operations->margin($order),
                'deadline' => $operations->deadline($order),
                'billing' => [
                    'available' => $order->paid_at !== null || $order->isPaid(),
                    'provider' => $order->invoice_provider,
                    'number' => $order->invoice_number,
                    'externalId' => $order->invoice_external_id,
                    'url' => $order->invoice_url,
                    'date' => $order->invoiced_at?->format('Y-m-d'),
                    // O caminho do PDF nunca sai: so se ha um.
                    'hasPdf' => $order->invoice_path !== null,
                    'emailedAt' => $order->invoice_emailed_at?->toImmutable()->setTimezone((string) config('email.timezone'))->format('d/m/Y'),
                    'canNotify' => $order->canReceiveInvoiceEmail(),
                ],
            ],
            'approvedQuote' => $quote === null ? null : [
                'files' => $quotes->productionFiles($order),
                'scope' => $quote->scope,
                'acceptedAt' => LisbonTime::format($quote->accepted_at),
                'totalCents' => $quote->snapshot['totalCents'],
            ],
            'tagSuggestions' => $this->tagService->suggestions(Tag::SCOPE_ORDER),
        ]);
    }

    public function updateStatus(UpdateOrderStatusRequest $request, Order $order): RedirectResponse
    {
        $status = $request->string('status')->value();

        // O service trata "ja esta neste estado" como no-op, e bem: e o que
        // deixa as transicoes automaticas chamarem-no sem medo. Mas vindo do
        // admin, um pedido destes e um formulario desatualizado — responder
        // "Estado atualizado." sem nada ter mudado era mentir-lhe.
        if ($order->status === $status) {
            $this->toast('A encomenda já está nesse estado.', 'error');

            return back();
        }

        // O seguimento que vem com "Enviada" grava-se na mesma transacao: o
        // aviso ao cliente (depois do commit) ja o leva, e uma transicao
        // recusada nao deixa um numero numa encomenda que nao seguiu. So as
        // chaves que vierem: sem elas, fica o que ja estava gravado.
        $tracking = $status === 'shipped' && ! $order->isHandDelivery()
            ? $request->safe()->only(['tracking_number', 'tracking_url'])
            : [];

        try {
            DB::transaction(function () use ($request, $order, $status, $tracking): void {
                if ($tracking !== []) {
                    $this->orderService->setTracking($order, $tracking);
                }

                $this->orderService->transitionOrder(
                    $order,
                    $status,
                    $request->user(),
                    $request->input('note'),
                    $request->boolean('force'),
                );
            });
        } catch (RuntimeException $exception) {
            // O rollback desfez o numero na BD, mas nao no modelo em memoria.
            $order->refresh();
            $this->toast($exception->getMessage(), 'error');

            return back();
        }

        $this->toast('Estado atualizado.');

        return back();
    }

    public function updatePayment(UpdateOrderPaymentRequest $request, Order $order): RedirectResponse
    {
        if ($request->filled('payment_method')) {
            $order->update(['payment_method' => $request->string('payment_method')->value()]);
        }

        try {
            $this->orderService->setPaymentStatus(
                $order,
                $request->string('payment_status')->value(),
                $request->user(),
                $request->input('note'),
            );
        } catch (RuntimeException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return back();
        }

        $this->toast('Pagamento atualizado.');

        return back();
    }

    public function updateAdjustment(UpdateOrderAdjustmentRequest $request, Order $order): RedirectResponse
    {
        try {
            $this->orderService->setAdjustment(
                $order,
                Money::fromDecimal($request->string('adjustment_price')->value()),
                $request->input('adjustment_reason'),
                $request->user(),
            );
        } catch (RuntimeException $exception) {
            $this->toast($exception->getMessage(), 'error');

            return back();
        }

        $this->toast('Total atualizado.');

        return back();
    }

    public function updateDetails(UpdateOrderDetailsRequest $request, Order $order): RedirectResponse
    {
        $this->orderService->updateDetails($order, $request->validated());

        $this->toast('Encomenda atualizada.');

        return back();
    }
}
