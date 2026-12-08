<?php

namespace App\Jobs;

use App\Stripe\StripeReconciliation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

class ReconcileStripePayments implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 75;

    public int $uniqueFor = 120;

    public function handle(StripeReconciliation $reconciliation): void
    {
        $reconciliation->run();
    }
}
