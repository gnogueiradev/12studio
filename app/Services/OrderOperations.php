<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductionBatch;
use App\Support\Micros;
use Illuminate\Database\Eloquent\Builder;

class OrderOperations
{
    /** @return Builder<Order> */
    public function deadlineQueue(): Builder
    {
        return Order::query()->whereNotNull('promised_ship_on')
            ->whereIn('status', ['pending_payment', 'paid', 'in_production', 'ready_to_ship'])
            ->orderBy('promised_ship_on')->orderBy('id');
    }

    /**
     * Quantas encomendas estao em atraso ou em risco, para o painel. O atraso
     * conta-se na BD; so as que ainda estao dentro do prazo carregam os
     * artigos, e so com os lotes por concluir (os unicos que o deadline() le).
     */
    public function warningCount(): int
    {
        $today = now((string) config('email.timezone'))->toDateString();
        $late = $this->deadlineQueue()->whereDate('promised_ship_on', '<', $today)->count();

        $risk = $this->deadlineQueue()->whereDate('promised_ship_on', '>=', $today)
            ->with(['items.productionBatches' => fn ($batches) => $batches->whereNull('completed_at')])
            ->get()
            ->filter(fn (Order $order): bool => $this->deadline($order)['state'] === 'risk')
            ->count();

        return $late + $risk;
    }

    /** @return array{state: string, plannedFinish: string|null} */
    public function deadline(Order $order): array
    {
        $promise = $order->promised_ship_on;
        if ($promise === null || in_array($order->status, ['cancelled', 'refunded'], true)) {
            return ['state' => 'none', 'plannedFinish' => null];
        }

        $zone = (string) config('email.timezone');
        $day = $promise->format('Y-m-d');
        if (in_array($order->status, ['shipped', 'delivered'], true)) {
            $shipment = $order->shipped_at?->copy()->setTimezone($zone)->toDateString();

            return [
                'state' => $shipment === null ? 'none' : ($shipment > $day ? 'late' : 'on_track'),
                'plannedFinish' => null,
            ];
        }

        $today = now($zone)->toDateString();
        if ($day < $today) {
            return ['state' => 'late', 'plannedFinish' => null];
        }

        $order->loadMissing('items.productionBatches');
        $finish = null;
        $missing = false;
        foreach ($order->items as $item) {
            if ($item->isReady()) {
                continue;
            }

            $planned = $item->productionBatches->firstWhere('completed_at', null);
            if ($planned === null || $planned->estimated_minutes === null) {
                $missing = true;

                continue;
            }

            $end = $planned->scheduled_at->copy()->addMinutes($planned->estimated_minutes)->setTimezone($zone);
            if ($finish === null || $end->gt($finish)) {
                $finish = $end;
            }
        }

        return [
            'state' => match (true) {
                ($finish !== null && $finish->toDateString() > $day) || ($missing && $day === $today) => 'risk',
                $missing => 'unplanned',
                default => 'on_track',
            },
            'plannedFinish' => $finish?->format('Y-m-d H:i'),
        ];
    }

    /** @return array<string, mixed> */
    public function margin(Order $order): array
    {
        $order->loadMissing('items.productionBatches.items');
        $estimated = 0;
        $actual = 0;
        $estimatedKnown = true;
        $actualKnown = true;

        foreach ($order->items as $item) {
            if (! $item->requiresProduction()) {
                continue;
            }
            $batches = $item->productionBatches->sortBy('id');
            $first = $batches->first();
            $initialCost = $first?->costCents($first->estimated_minutes, $first->estimated_grams);
            $estimatedKnown = $estimatedKnown && $initialCost !== null;
            if ($first !== null && $initialCost !== null) {
                $estimated += $this->share($first, $item, $initialCost);
            }
            $actualKnown = $actualKnown && $first !== null && $item->isReady();

            foreach ($batches as $batch) {
                $cost = $batch->costCents($batch->actual_minutes, $batch->actual_grams);
                $actualKnown = $actualKnown && $cost !== null;
                $actual += $cost === null ? 0 : $this->share($batch, $item, $cost);
            }
        }

        $costs = [$order->shipping_cost_cents, $order->payment_fee_cents, $order->other_cost_cents];
        $knownCosts = ! in_array(null, $costs, true);
        $extra = array_sum($costs);
        $amountKnown = ! in_array($order->payment_status, ['partially_refunded', 'refunded'], true);

        return [
            'estimatedProductionCents' => $estimatedKnown ? $estimated : null,
            'actualProductionCents' => $actualKnown ? $actual : null,
            'estimatedBalanceCents' => $estimatedKnown && $knownCosts && $amountKnown ? $order->total_cents - $estimated - $extra : null,
            'actualBalanceCents' => $actualKnown && $knownCosts && $order->payment_status === 'paid' ? $order->total_cents - $actual - $extra : null,
        ];
    }

    private function share(ProductionBatch $batch, OrderItem $item, int $cents): int
    {
        $items = $batch->items->sortBy('id');
        $pieceCount = $items->sum('qty');
        if ($pieceCount === 0) {
            return 0;
        }

        // Diferenças cumulativas distribuem todos os cêntimos, mesmo com arredondamento.
        $before = $items->takeUntil(fn (OrderItem $line): bool => $line->is($item))->sum('qty');

        return Micros::divRound($cents * ($before + $item->qty), $pieceCount)
            - Micros::divRound($cents * $before, $pieceCount);
    }
}
