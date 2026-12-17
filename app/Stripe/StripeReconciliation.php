<?php

namespace App\Stripe;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use App\Models\StripeReconciliationReport;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class StripeReconciliation
{
    public const DAYS = 7;

    public function __construct(private StripeClient $stripe) {}

    /** @return array<string, mixed>|null */
    public function report(): ?array
    {
        return StripeReconciliationReport::query()->find($this->scope())?->report;
    }

    public function run(): void
    {
        if (! $this->stripe->isEnabled()) {
            return;
        }

        $scope = $this->scope();
        $lock = Cache::lock('stripe.reconciliation.'.$scope, 120);
        if (! $lock->get()) {
            return;
        }

        $log = Log::channel('api');
        $context = ['mode' => $this->stripe->keyMode(), 'window_days' => self::DAYS];
        $log->info('Reconciliação Stripe iniciada.', $context);

        try {
            $until = now();
            $charges = $this->recentCharges($until->copy()->subDays(self::DAYS)->getTimestamp(), $until->getTimestamp());

            $rows = [];
            foreach ($charges as $charge) {
                $difference = $this->compare($charge);
                if ($difference !== null) {
                    $rows[] = $difference;
                }
            }

            $this->save($scope, [
                'checkedAt' => $until->toIso8601String(),
                'checkedCount' => count($charges),
                'rows' => $rows,
                'failedAt' => null,
            ]);
            $log->info('Reconciliação Stripe concluída.', $context + ['checked_count' => count($charges), 'difference_count' => count($rows)]);
        } catch (Throwable $exception) {
            // Uma resposta incompleta nunca substitui a última leitura boa.
            $this->save($scope, [...($this->report() ?? []), 'failedAt' => now()->toIso8601String()]);
            $log->error('Reconciliação Stripe falhou.', $context + [
                'exception_type' => $exception::class,
                'exception_code' => $exception->getCode(),
                'stripe_status' => $exception instanceof StripeException ? $exception->status : null,
                'stripe_code' => $exception instanceof StripeException ? $exception->stripeCode : null,
            ]);

            throw $exception instanceof StripeException ? $exception->withoutPersonalData([]) : $exception;
        } finally {
            $lock->release();
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function recentCharges(int $from, int $until): array
    {
        $query = [
            'types' => ['charge.succeeded', 'charge.captured', 'charge.refunded'],
            'created' => ['gte' => $from, 'lte' => $until],
            'limit' => 100,
        ];
        $charges = [];
        $cursor = null;
        $deadline = microtime(true) + 65;
        $readBudget = max(1, (int) config('stripe.timeout', 15)) * 3 + 3;

        // Os reembolsos aparecem pela data do evento, mesmo em cobranças antigas.
        for ($page = 0; $page < 20; $page++) {
            if ($page > 0 && microtime(true) + $readBudget > $deadline) {
                break;
            }

            $response = $this->stripe->get('events', $query + ['starting_after' => $cursor]);
            $events = $response['data'] ?? null;
            if (! is_array($events) || ! is_bool($response['has_more'] ?? null)) {
                throw new RuntimeException('Resposta incompleta na reconciliação Stripe.');
            }

            foreach ($events as $event) {
                $charge = $event['data']['object'] ?? null;
                if (! is_array($charge) || ! is_bool($charge['captured'] ?? null)) {
                    throw new RuntimeException('Evento Stripe sem os dados da cobrança.');
                }
                if (! $charge['captured']) {
                    continue;
                }
                if (! is_string($charge['id'] ?? null) || ! is_int($charge['amount_captured'] ?? null)
                    || ! is_int($charge['amount_refunded'] ?? null) || ! is_string($charge['currency'] ?? null)) {
                    throw new RuntimeException('Cobrança incompleta na reconciliação Stripe.');
                }

                // Os valores são cumulativos. Dois eventos no mesmo segundo podem vir em qualquer ordem.
                $previous = $charges[$charge['id']] ?? null;
                if ($previous === null || $charge['amount_refunded'] > $previous['amount_refunded']) {
                    $charges[$charge['id']] = $charge;
                }
            }

            if (! $response['has_more']) {
                return $charges;
            }

            $last = end($events);
            $next = $last['id'] ?? null;
            if (! is_string($next) || $next === $cursor) {
                break;
            }
            $cursor = $next;
        }

        throw new RuntimeException('A lista de eventos Stripe não pôde ser consultada até ao fim.');
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>|null
     */
    private function compare(array $charge): ?array
    {
        $intent = $charge['payment_intent'] ?? null;
        $amount = $charge['amount_captured'];
        $refund = $charge['amount_refunded'];
        $foreign = $charge['metadata'] ?? [];

        // Os portes de uma proposta de envio por CTT sao um pagamento a parte:
        // o PaymentIntent fica na proposta, nao na encomenda.
        $offer = is_string($intent)
            ? ShippingSwitchOffer::query()->with('order')->where('stripe_payment_intent_id', $intent)->first()
            : null;

        if ($offer !== null) {
            return $this->row($charge, $offer->order, $this->offerIssues($charge, $offer));
        }

        $order = is_string($intent)
            ? Order::query()->where('stripe_payment_intent_id', $intent)->first()
            : null;

        if ($order === null && is_array($foreign)) {
            $order = $this->relatedOrder($foreign);
        }

        $issues = [];
        if ($order === null) {
            $issues[] = 'Sem encomenda associada';
        } else {
            // Os portes pagos depois (proposta de CTT) somam-se ao total da
            // encomenda, mas entram noutro pagamento: este so traz o resto.
            $postage = (int) $order->shippingSwitchOffers()
                ->where('status', ShippingSwitchOffer::PAID)
                ->where(fn ($query) => $query->whereNull('stripe_payment_intent_id')->orWhere('stripe_payment_intent_id', '!=', (string) $intent))
                ->sum('amount_cents');

            if ($order->stripe_payment_intent_id !== null && $intent !== $order->stripe_payment_intent_id) {
                $issues[] = 'Cobrança diferente da registada na encomenda';
            }
            if ($amount !== $order->total_cents - $postage || strtoupper($charge['currency']) !== strtoupper($order->currency)) {
                $issues[] = 'Valor ou moeda diferentes';
            }

            $expected = match (true) {
                $refund > 0 && $refund >= $amount => 'refunded',
                $refund > 0 => 'partially_refunded',
                default => 'paid',
            };

            if ($order->payment_status !== $expected) {
                $issues[] = $refund > 0 || in_array($order->payment_status, ['refunded', 'partially_refunded'], true)
                    ? 'Estado do reembolso diferente'
                    : 'Pagamento por confirmar na encomenda';
            }
        }

        return $this->row($charge, $order, $issues);
    }

    /**
     * O pagamento dos portes contra a proposta: o valor, a moeda (sempre
     * euros) e se o reembolso por inteiro ficou registado nela.
     *
     * @param  array<string, mixed>  $charge
     * @return list<string>
     */
    private function offerIssues(array $charge, ShippingSwitchOffer $offer): array
    {
        $issues = [];
        $amount = $charge['amount_captured'];
        $refund = $charge['amount_refunded'];

        if ($amount !== $offer->amount_cents || strtoupper($charge['currency']) !== 'EUR') {
            $issues[] = 'Valor ou moeda diferentes';
        }

        if ($offer->status !== ShippingSwitchOffer::PAID) {
            $issues[] = 'Pagamento por confirmar na encomenda';
        } elseif (($refund > 0 && $refund >= $amount) !== ($offer->refunded_at !== null)) {
            $issues[] = 'Estado do reembolso diferente';
        }

        return $issues;
    }

    /**
     * @param  array<string, mixed>  $charge
     * @param  list<string>  $issues
     * @return array<string, mixed>|null
     */
    private function row(array $charge, ?Order $order, array $issues): ?array
    {
        if ($issues === []) {
            return null;
        }

        $intent = $charge['payment_intent'] ?? null;
        $amount = $charge['amount_captured'];
        $refund = $charge['amount_refunded'];
        $stripePath = $this->stripe->usesTestKey() ? 'test/' : '';
        $reference = is_string($intent) && preg_match('/^pi_[A-Za-z0-9_]+$/D', $intent) === 1 ? $intent : $charge['id'];

        return [
            'chargeId' => $charge['id'],
            'orderId' => $order?->id,
            'orderNumber' => $order?->order_number,
            'orderTotalCents' => $order?->total_cents,
            'orderCurrency' => $order?->currency,
            'capturedCents' => $amount,
            'refundedCents' => $refund,
            'currency' => strtoupper($charge['currency']),
            'issues' => $issues,
            'stripeUrl' => 'https://dashboard.stripe.com/'.$stripePath.'payments/'.rawurlencode($reference),
        ];
    }

    /** @param  array<string, mixed>  $metadata */
    private function relatedOrder(array $metadata): ?Order
    {
        $checkout = $metadata['checkout_id'] ?? null;
        if (is_string($checkout) && ctype_digit($checkout)) {
            return Checkout::query()->with('order')->find((int) $checkout)?->order;
        }

        $id = $metadata['order_id'] ?? null;
        $number = $metadata['order_number'] ?? null;

        return is_string($id) && ctype_digit($id) && is_string($number)
            ? Order::query()->where('order_number', $number)->find((int) $id)
            : null;
    }

    /** @param  array<string, mixed>  $report */
    private function save(string $scope, array $report): void
    {
        StripeReconciliationReport::query()->updateOrCreate(['scope' => $scope], ['report' => $report]);
    }

    private function scope(): string
    {
        // Uma conta ou chave nova nunca herda o relatório de outra.
        return hash('sha256', (string) config('stripe.api_url').'|'.(string) config('stripe.secret'));
    }
}
