<?php

namespace App\Alerts;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Shop\Personalization\PersonalizationDisplay;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * #encomendas, e a parte de producao das encomendas em #stock-producao.
 *
 * Dos clientes nao sai nada: nem nome, nem email, telefone, NIF, morada ou
 * seguimento. O Discord e um terceiro fora da UE, sem contrato de tratamento
 * de dados (decisao do dono, 2026-11-19, ao escrever a politica de
 * privacidade). Vai o numero, as pecas, o total e o link para a encomenda no
 * backoffice — e la que estao os dados.
 */
class OrderAlerts
{
    public function __construct(
        private AlertSender $sender,
    ) {}

    public function created(Order $order, ?User $by): void
    {
        $this->guard(function () use ($order, $by): void {
            $message = DiscordMessage::make("🛒 Nova encomenda {$order->order_number}", DiscordMessage::SUCCESS)
                ->description($this->itemLines($order))
                ->field('Canal', Labels::of(Labels::SALES_CHANNELS, $order->sales_channel))
                ->field('Referência externa', $order->external_order_reference)
                ->field('Total', $this->money($order->total_cents))
                ->field('Pagamento', $this->paymentLabel($order))
                ->field('Envio', $order->isHandDelivery() ? Order::HAND_DELIVERY_METHOD_NAME : null)
                // So o nome do meio, nunca o telefone nem o email.
                ->field('Contacto', $order->isHandDelivery() ? Labels::of(Labels::CONTACT_PREFERENCES, $order->contact_preference) : null)
                ->field('Registada por', $this->sender->actor($by))
                ->field('Nota', $order->admin_note, inline: false);

            $this->send(AlertChannel::ORDERS, $message, $order);
        });
    }

    /**
     * Pago, parcialmente reembolsado ou de volta a pendente. O falhado e o
     * reembolsado chegam pela transicao que provocam (cancelada/reembolsada),
     * com o motivo — nao em duplicado aqui.
     */
    public function paymentChanged(Order $order, string $previous, ?User $by, ?string $note): void
    {
        if (in_array($order->payment_status, ['failed', 'refunded'], true)) {
            return;
        }

        $this->guard(function () use ($order, $previous, $by, $note): void {
            $level = $order->payment_status === 'paid' ? DiscordMessage::SUCCESS : DiscordMessage::WARNING;
            $title = $order->payment_status === 'paid'
                ? "💶 Pagamento registado — {$order->order_number}"
                : "💶 Pagamento de {$order->order_number}: ".Labels::of(Labels::PAYMENT_STATUSES, $order->payment_status);

            $message = DiscordMessage::make($title, $level)
                ->field('Total', $this->money($order->total_cents))
                ->field('Antes', Labels::of(Labels::PAYMENT_STATUSES, $previous))
                ->field('Método', Labels::of(Labels::PAYMENT_METHODS, $order->payment_method))
                ->field('Por', $this->sender->actor($by))
                ->field('Nota', $note, inline: false);

            $this->send(AlertChannel::ORDERS, $message, $order);
        });
    }

    /**
     * O cliente pagou os portes de uma proposta: a entrega em mao passou a
     * envio por CTT e a encomenda segue como as outras. Sem dados do cliente.
     */
    public function shippingSwitchPaid(Order $order): void
    {
        $this->guard(function () use ($order): void {
            $message = DiscordMessage::make("💶 Portes pagos — {$order->order_number}, segue por CTT", DiscordMessage::SUCCESS)
                ->field('Total', $this->money($order->total_cents))
                ->field('Portes', $this->money($order->shipping_cents));

            $this->send(AlertChannel::ORDERS, $message, $order);
        });
    }

    public function adjusted(Order $order, int $previousTotal, ?User $by): void
    {
        $this->guard(function () use ($order, $previousTotal, $by): void {
            $message = DiscordMessage::make("✏️ Total ajustado — {$order->order_number}", DiscordMessage::INFO)
                ->field('Antes', $this->money($previousTotal))
                ->field('Agora', $this->money($order->total_cents))
                ->field('Motivo', $order->adjustment_reason, inline: false)
                ->field('Por', $this->sender->actor($by));

            $this->send(AlertChannel::ORDERS, $message, $order);
        });
    }

    /**
     * So as transicoes que dizem alguma coisa. `paid` e `in_production`
     * nascem do pagamento registado (ja avisado); `ready_to_ship` vai para a
     * producao.
     */
    public function transitioned(Order $order, string $from, string $to, ?User $by, ?string $note, bool $forced): void
    {
        $this->guard(function () use ($order, $from, $to, $by, $note, $forced): void {
            if ($forced) {
                $message = DiscordMessage::make("⚠️ Avançada sem pagamento — {$order->order_number}", DiscordMessage::WARNING)
                    ->description('A encomenda avançou com o pagamento por regularizar.')
                    ->field('Total', $this->money($order->total_cents))
                    ->field('De → para', Labels::of(Labels::ORDER_STATUSES, $from).' → '.Labels::of(Labels::ORDER_STATUSES, $to))
                    ->field('Por', $this->sender->actor($by))
                    ->field('Nota', $note, inline: false);

                $this->send(AlertChannel::ORDERS, $message, $order);

                return;
            }

            [$channel, $title, $level] = match ($to) {
                'ready_to_ship' => [AlertChannel::STOCK, "📦 Pronta a enviar — {$order->order_number}", DiscordMessage::SUCCESS],
                'shipped' => [AlertChannel::ORDERS, "🚚 Enviada — {$order->order_number}", DiscordMessage::INFO],
                'delivered' => [AlertChannel::ORDERS, "✅ Entregue — {$order->order_number}", DiscordMessage::SUCCESS],
                'cancelled' => [AlertChannel::ORDERS, "❌ Cancelada — {$order->order_number}", DiscordMessage::DANGER],
                'refunded' => [AlertChannel::ORDERS, "↩️ Reembolsada — {$order->order_number}", DiscordMessage::DANGER],
                default => [null, null, null],
            };

            if ($channel === null) {
                return;
            }

            $message = DiscordMessage::make($title, $level)
                ->field('Total', $this->money($order->total_cents))
                ->field('Antes', Labels::of(Labels::ORDER_STATUSES, $from))
                ->field('Por', $this->sender->actor($by))
                ->field('Motivo', $note, inline: false);

            // O seguimento tambem nao sai: com o numero, o site da
            // transportadora diz para onde a encomenda foi.
            if ($to === 'shipped') {
                $message->field('Envio', $order->shipping_method_name)
                    ->field('Email de envio', match (true) {
                        // Na Etsy quem avisa o comprador e a Etsy.
                        $order->isFromEtsy() => 'Não se aplica — a Etsy avisa o comprador',
                        // A entrega em mao combina-se com o cliente: nao sai o aviso de envio.
                        $order->isHandDelivery() => 'Não se aplica — entrega em mão',
                        $order->email === null => 'Sem email — cliente não foi avisado',
                        default => 'Enviado ao cliente',
                    }, inline: false);
            }

            if ($to === 'cancelled') {
                $message->field('Stock', 'Reposto o que tinha saído da prateleira', inline: false);
            }

            if ($to === 'ready_to_ship') {
                $message->description($this->itemLines($order));
            }

            $this->send($channel, $message, $order);
        });
    }

    public function itemProductionChanged(OrderItem $item, string $from, string $to, ?User $by, ?string $note): void
    {
        $this->guard(function () use ($item, $from, $to, $by, $note): void {
            $order = $item->order;
            $backwards = array_search($to, array_keys(Labels::PRODUCTION_STATUSES), true)
                < array_search($from, array_keys(Labels::PRODUCTION_STATUSES), true);

            $icon = match ($to) {
                'printing' => '🖨️',
                'quality_check' => '🔍',
                'ready' => '✅',
                default => '⏳',
            };

            $message = DiscordMessage::make(
                ($backwards ? '↩️ ' : $icon.' ').$this->itemName($item).' — '.Labels::of(Labels::PRODUCTION_STATUSES, $to),
                $backwards ? DiscordMessage::WARNING : DiscordMessage::INFO,
            )
                ->field('Encomenda', $order->order_number)
                ->field('Antes', Labels::of(Labels::PRODUCTION_STATUSES, $from))
                ->field('Quantidade', (string) $item->qty)
                ->field('Por', $this->sender->actor($by))
                ->field('Nota', $note, inline: false);

            $this->send(AlertChannel::STOCK, $message, $order);
        });
    }

    public function stalePayment(Order $order, int $days): void
    {
        $this->guard(function () use ($order, $days): void {
            $message = DiscordMessage::make("⏰ Há {$days} dias à espera de pagamento — {$order->order_number}", DiscordMessage::WARNING)
                ->field('Total', $this->money($order->total_cents))
                ->field('Canal', Labels::of(Labels::SALES_CHANNELS, $order->sales_channel))
                ->field('Criada', $order->created_at?->format('Y-m-d H:i'));

            $this->send(AlertChannel::ORDERS, $message, $order);
        });
    }

    public function staleProduction(Order $order, int $days): void
    {
        $this->guard(function () use ($order, $days): void {
            $message = DiscordMessage::make("⏰ Há {$days} dias em produção — {$order->order_number}", DiscordMessage::WARNING)
                ->description($this->itemLines($order))
                ->field('Total', $this->money($order->total_cents));

            $this->send(AlertChannel::STOCK, $message, $order);
        });
    }

    /**
     * Vendido sem haver na prateleira: numa venda da Etsy (ja paga la) ou
     * numa compra da loja online (paga, ou um Multibanco por pagar). A
     * encomenda entrou na mesma — a venda ja aconteceu — e alguem tem de
     * resolver: produzir, ou falar com o comprador.
     *
     * Quem cria a encomenda so a marca paga mais a frente, na mesma
     * transacao. Por isso a mensagem monta-se depois do commit, quando o
     * pagamento ja e o final; o envio fica na mesma ordem dos outros avisos.
     *
     * @param  array<int, string>  $skus
     */
    public function soldWithoutStock(Order $order, array $skus): void
    {
        DB::afterCommit(fn () => $this->guard(function () use ($order, $skus): void {
            $payment = ($order->fresh() ?? $order)->isPaid() ? 'e está paga' : 'com o pagamento pendente';

            $message = DiscordMessage::make("⚠️ Vendida sem stock — {$order->order_number}", DiscordMessage::DANGER)
                ->description("A venda já aconteceu {$payment}, mas o stock não chega para tudo. A encomenda entrou marcada; da prateleira saiu só o que havia.")
                ->field('Canal', Labels::of(Labels::SALES_CHANNELS, $order->sales_channel))
                ->field('Referências em falta', implode(', ', $skus), inline: false);

            $this->send(AlertChannel::ORDERS, $message, $order);
        }));
    }

    /**
     * Um recibo da Etsy que so uma pessoa resolve: uma linha que nao casou
     * com nenhuma variante, outra moeda, um cancelamento depois do envio.
     */
    public function etsyNeedsReview(int $receiptId, string $reason, ?Order $order = null): void
    {
        $this->guard(function () use ($receiptId, $reason, $order): void {
            $message = DiscordMessage::make(
                '🔎 Encomenda da Etsy por rever — '.($order === null ? "recibo {$receiptId}" : $order->order_number),
                DiscordMessage::WARNING,
            )
                ->description($reason)
                ->field('Recibo na Etsy', (string) $receiptId);

            $order === null
                ? $this->sender->send(AlertChannel::ORDERS, $message->url("https://www.etsy.com/your/orders/sold?order_id={$receiptId}"))
                : $this->send(AlertChannel::ORDERS, $message, $order);
        });
    }

    private function itemLines(Order $order): string
    {
        return $order->items()->with('variant.product')->get()
            ->map(fn (OrderItem $item): string => collect([
                "{$item->qty}× {$this->itemName($item)}",
                ...array_map(
                    fn (array $pair): string => '  ↳ '.DiscordMessage::plain($pair['label']).': '.DiscordMessage::plain(
                        // O que o cliente escreveu nao vai para o Discord (regra
                        // acima): so as opcoes, que o dono definiu.
                        $pair['type'] === 'choice'
                            ? Str::limit((string) preg_replace('/\s+/u', ' ', $pair['value']), 100)
                            : '(preenchido — ver no backoffice)',
                    ),
                    PersonalizationDisplay::typedPairs($item->variant?->product, $item->personalization ?? [], 'pt'),
                ),
            ])->implode("\n"))
            ->implode("\n");
    }

    private function itemName(OrderItem $item): string
    {
        return trim($item->product_name.($item->variant_label ? " ({$item->variant_label})" : ''));
    }

    private function paymentLabel(Order $order): string
    {
        $status = Labels::of(Labels::PAYMENT_STATUSES, $order->payment_status);
        $method = Labels::of(Labels::PAYMENT_METHODS, $order->payment_method);

        return $method === null ? (string) $status : "{$status} · {$method}";
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ').' €';
    }

    private function send(string $channel, DiscordMessage $message, Order $order): void
    {
        $this->sender->send($channel, $message->url(route('admin.encomendas.show', $order)));
    }

    /**
     * Montar a mensagem le a BD (itens, encomenda). Uma falha aqui nunca
     * sobe para a operacao que a disparou.
     */
    private function guard(callable $build): void
    {
        try {
            $build();
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
