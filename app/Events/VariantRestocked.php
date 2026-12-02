<?php

namespace App\Events;

use App\Models\Variant;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * O disponivel de uma variante (`stock - reserved_stock`) passou de 0 (ou
 * menos) para mais de 0 numa so escrita (`StockService::increment`). Sai
 * depois do commit: uma reposicao desfeita nunca chega aos listeners (o
 * "Avisa-me quando voltar").
 */
class VariantRestocked implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public Variant $variant,
    ) {}
}
