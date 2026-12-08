<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ReconcileStripePayments;
use App\Stripe\StripeClient;
use App\Stripe\StripeReconciliation;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class StripeReconciliationController extends Controller
{
    public function index(StripeClient $stripe, StripeReconciliation $reconciliation): Response
    {
        return Inertia::render('admin/encomendas/reconciliacao-stripe', [
            'enabled' => $stripe->isEnabled(),
            'testMode' => $stripe->usesTestKey(),
            'windowDays' => StripeReconciliation::DAYS,
            'report' => $stripe->isEnabled() ? $reconciliation->report() : null,
        ]);
    }

    public function refresh(StripeClient $stripe): RedirectResponse
    {
        abort_unless($stripe->isEnabled(), 404);

        ReconcileStripePayments::dispatch();
        $this->toast('Verificação pedida. Atualiza a página depois de a fila a processar.');

        return back();
    }
}
