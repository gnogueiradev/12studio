<?php

namespace App\Events;

use App\Models\OrderItem;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Um item mudou de estado de producao (`OrderService::setItemProductionStatus`).
 * Sai depois do commit, como o `OrderStatusChanged`.
 */
class OrderItemProductionChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public OrderItem $item,
        public string $from,
        public string $to,
    ) {}
}
