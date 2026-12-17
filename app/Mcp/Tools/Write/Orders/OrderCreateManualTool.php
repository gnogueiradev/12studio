<?php

namespace App\Mcp\Tools\Write\Orders;

use App\Email\Locale\MailLocale;
use App\Http\Requests\Order\StoreManualOrderRequest;
use App\Mail\OrderConfirmationMail;
use App\Mcp\CurrentToken;
use App\Mcp\FormRequestRunner;
use App\Mcp\McpFormat;
use App\Mcp\Presenters\OrderPresenter;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\WriteTool;
use App\Models\Order;
use App\Models\User;
use App\Models\Variant;
use App\Services\OrderService;
use App\Services\OrderTotalsCalculator;
use App\Shop\ShippingZones;
use App\Support\LisbonTime;
use App\Support\Money;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Mail;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use RuntimeException;

#[Name('order_create_manual')]
#[Title('Registar encomenda manual')]
#[Description('Regista uma venda feita fora da loja online (Vinted, Instagram ou em mão). Cada artigo é uma variante (variant_id) e uma quantidade; o preço é o do catálogo, a menos que indiques outro com o motivo. Os artigos em stock descontam o stock logo. O email do cliente é obrigatório fora das vendas em mão. Por omissão NÃO envia email ao cliente (send_confirmation: true para enviar). A resposta mostra os contactos mascarados. Registar já paga ("payment_status": "paid") funciona em dois passos: a primeira chamada não regista nada e devolve o resumo (artigos, portes, total) e uma "confirmacao"; mostra-o ao dono e só repete a chamada, igual e com essa "confirmacao", se ele disser claramente que recebeu o dinheiro. Pendente (por omissão) regista numa chamada.')]
#[IsDestructive(false)]
class OrderCreateManualTool extends WriteTool
{
    /** Campos do pedido do backoffice que a ferramenta aceita. */
    private const FIELDS = [
        'customer_name', 'email', 'phone', 'nif', 'sales_channel',
        'external_order_reference', 'payment_method', 'payment_status',
        'shipping_price', 'shipping_method_name', 'line1', 'line2',
        'postal_code', 'city', 'country', 'admin_note', 'items',
    ];

    public function __construct(
        private FormRequestRunner $runner,
        private OrderService $orders,
        private ConfirmationTokens $confirmations,
        private OrderTotalsCalculator $totals,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'customer_name' => $schema->string()->max(120)->required(),
            'email' => $schema->string()->max(255)->description('Obrigatório exceto no canal "manual" (venda em mão).'),
            'phone' => $schema->string()->max(30),
            'nif' => $schema->string()->max(20),
            'sales_channel' => $schema->string()->enum(Order::MANUAL_SALES_CHANNELS)->required(),
            'external_order_reference' => $schema->string()->max(100)->description('Referência no canal (ex. número da venda na Vinted).'),
            'payment_method' => $schema->string()->enum(Order::MANUAL_PAYMENT_METHODS)->required(),
            'payment_status' => $schema->string()->enum(['pending', 'paid'])->description('pending (por omissão) ou paid.'),
            'shipping_price' => $schema->string()->description('Portes em euros (por omissão "0"), ou "zona" para os portes da zona da morada (country e postal_code): Portugal e Espanha como os nacionais, com portes grátis acima do limite; resto da UE e fora da UE pelo valor da zona. Uma zona sem valor definido recusa "zona": os portes combinam-se com o cliente e indicam-se em euros.'),
            'shipping_method_name' => $schema->string()->max(120),
            'line1' => $schema->string()->max(190)->description('Morada de envio.'),
            'line2' => $schema->string()->max(190),
            'postal_code' => $schema->string()->description('1234-567'),
            'city' => $schema->string()->max(80),
            'country' => $schema->string()->description('Código de 2 letras (PT por omissão).'),
            'admin_note' => $schema->string()->max(2000)->description('Nota interna.'),
            'items' => $schema->array()->min(1)->items($schema->object([
                'variant_id' => $schema->integer()->required(),
                'qty' => $schema->integer()->min(1)->max(999)->required(),
                'unit_price' => $schema->string()->description('Só se for diferente do catálogo (em euros).'),
                'price_override_reason' => $schema->string()->max(200)->description('Obrigatório quando o preço difere do catálogo.'),
            ]))->required(),
            'send_confirmation' => $schema->boolean()->description('Enviar email de confirmação ao cliente (por omissão, não).'),
            'confirmacao' => $schema->string()->max(100)->description('Só no segundo passo de registar já paga: a "confirmacao" da primeira resposta, depois de o dono dizer que recebeu o dinheiro.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $input = [
            'payment_status' => 'pending',
            'shipping_price' => '0',
            ...Arr::only($request->all(), self::FIELDS),
        ];

        $input['items'] = $this->withCatalogPrices((array) ($input['items'] ?? []));

        if (is_string($input['shipping_price']) && strtolower(trim($input['shipping_price'])) === 'zona') {
            $zone = ShippingZones::zone(self::text($input['country'] ?? null), self::text($input['postal_code'] ?? null));
            $shipping = $this->totals->suggestedShippingTo(
                $this->itemsSubtotal($input['items']),
                self::text($input['country'] ?? null),
                self::text($input['postal_code'] ?? null),
            );

            if ($shipping === null) {
                return Response::error('A zona "'.ShippingZones::label($zone).'" não tem portes definidos: combina-os com o cliente e indica shipping_price em euros. Nada foi registado.');
            }

            $input['shipping_price'] = Money::toDecimal($shipping);
        }

        $data = $this->runner->validate(StoreManualOrderRequest::class, $input, $user);

        // Nascer paga e o mesmo que marcar paga depois: a encomenda segue para
        // producao e conta como receita. O mesmo sim do order_set_payment_status.
        if (($data['payment_status'] ?? 'pending') === 'paid') {
            $fingerprint = $this->fingerprint($data, $request->boolean('send_confirmation'), $user);
            $confirmation = $request->get('confirmacao');

            if (! is_string($confirmation) || $confirmation === '') {
                return $this->ask($data, $fingerprint);
            }

            if (! $this->confirmations->consume(OrderSetPaymentStatusTool::CONFIRMATION_PURPOSE, $confirmation, $fingerprint)) {
                return Response::error(OrderSetPaymentStatusTool::EXPIRED_MESSAGE);
            }
        }

        try {
            $order = $this->orders->createManual($data, $user);
        } catch (RuntimeException $exception) {
            return Response::error($exception->getMessage().' Nada foi registado.');
        }

        $sent = false;

        if ($request->boolean('send_confirmation') && $order->email !== null) {
            // Em maos: sem lingua guardada, portugues (nem a da conta com este email conta).
            Mail::to($order->email)->locale(MailLocale::effective(null))->send(new OrderConfirmationMail($order));
            $sent = true;
        }

        $order->load(['items', 'statusHistories', 'tags']);

        $this->changes = [
            'created' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'total_cents' => $order->total_cents,
                'confirmation_sent' => $sent,
            ],
        ];

        return Response::structured([
            'message' => "Encomenda {$order->order_number} registada.".($sent ? ' Email de confirmação enviado ao cliente.' : ''),
            'order' => OrderPresenter::detail($order),
        ]);
    }

    /**
     * Sem preco indicado, o artigo leva o preco de catalogo da variante (o que
     * o cliente paga agora). Com preco diferente, o StoreManualOrderRequest
     * exige o motivo — a mesma regra do formulario.
     *
     * @param  array<int, mixed>  $items
     * @return array<int, mixed>
     */
    private function withCatalogPrices(array $items): array
    {
        $ids = collect($items)->pluck('variant_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
        $prices = Variant::query()->whereKey($ids)->pluck('price_cents', 'id');

        return array_map(function (mixed $item) use ($prices): mixed {
            if (! is_array($item)) {
                return $item;
            }

            $item = Arr::only($item, ['variant_id', 'qty', 'unit_price', 'price_override_reason']);

            if (! isset($item['unit_price']) && isset($prices[(int) ($item['variant_id'] ?? 0)])) {
                $item['unit_price'] = Money::toDecimal((int) $prices[(int) $item['variant_id']]);
            }

            return $item;
        }, $items);
    }

    /**
     * O subtotal dos artigos (ja com os precos de catalogo), para os portes
     * da zona. A validacao a serio vem depois, no StoreManualOrderRequest.
     *
     * @param  array<int, mixed>  $items
     */
    private function itemsSubtotal(array $items): int
    {
        $subtotal = 0;

        foreach ($items as $item) {
            if (is_array($item) && (is_string($item['unit_price'] ?? null) || is_numeric($item['unit_price'] ?? null))) {
                $subtotal += Money::fromDecimal((string) $item['unit_price']) * max(0, (int) ($item['qty'] ?? 0));
            }
        }

        return $subtotal;
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * O primeiro passo de registar ja paga: o que vai ser gravado, sem
     * contactos (o dono sabe a quem vendeu; o rasto nao precisa deles).
     *
     * @param  array<string, mixed>  $data
     */
    private function ask(array $data, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();

        /** @var array<int, array<string, mixed>> $items */
        $items = array_values((array) $data['items']);
        $variants = Variant::query()
            ->with('product')
            ->whereKey(collect($items)->pluck('variant_id')->filter()->all())
            ->get()
            ->keyBy('id');

        $subtotal = 0;
        $lines = [];

        foreach ($items as $item) {
            $unit = Money::fromDecimal((string) $item['unit_price']);
            $qty = (int) $item['qty'];
            $subtotal += $unit * $qty;
            $variant = $variants->get((int) ($item['variant_id'] ?? 0));

            $lines[] = [
                'variant_id' => $variant?->id,
                'sku' => $variant?->sku,
                'product' => $variant?->product?->name,
                'qty' => $qty,
                'unit_price' => McpFormat::money($unit),
            ];
        }

        $shipping = Money::fromDecimal((string) $data['shipping_price']);

        return Response::structured([
            'message' => 'Nada foi registado. Mostra isto ao dono: a encomenda nasce paga e avança sozinha para produção ou expedição. Só repete a chamada, igual e com esta "confirmacao", se ele disser claramente que recebeu o dinheiro.'
                .(empty($data['promo_code']) ? '' : ' O código promocional é aplicado ao gravar e pode baixar o total.'),
            'customer' => McpFormat::untrusted(McpFormat::shortName((string) $data['customer_name'])),
            'sales_channel' => $data['sales_channel'],
            'payment_method' => $data['payment_method'],
            'items' => $lines,
            'shipping' => McpFormat::money($shipping),
            'total' => McpFormat::money($subtotal + $shipping),
            'confirmacao' => $this->confirmations->issue(OrderSetPaymentStatusTool::CONFIRMATION_PURPOSE, $fingerprint),
            'expira_em' => LisbonTime::format($expires),
        ]);
    }

    /**
     * O sim vale para esta encomenda exatamente: os mesmos dados validados,
     * a mesma escolha de email, a mesma conta e o mesmo token. So o hash vai
     * para a cache.
     *
     * @param  array<string, mixed>  $data
     */
    private function fingerprint(array $data, bool $sendConfirmation, User $user): string
    {
        ksort($data);

        return hash('sha256', json_encode([
            'create' => $data,
            'send_confirmation' => $sendConfirmation,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }
}
