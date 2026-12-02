<?php

namespace App\Events;

use App\Models\Order;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Uma encomenda mudou de estado (`OrderService`). Sai depois do commit: uma
 * transicao desfeita nunca chega aos listeners (o email do envio, as
 * automacoes).
 */
class OrderStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public Order $order,
        public string $from,
        public string $to,
    ) {}
}
