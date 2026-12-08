<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderOperations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class OrderOperationsController extends Controller
{
    public function deadlines(OrderOperations $operations): Response
    {
        $orders = $operations->deadlineQueue()->with('items.productionBatches')->paginate(30);

        return Inertia::render('admin/encomendas/prazos', [
            'orders' => $orders->through(fn (Order $order): array => [
                'id' => $order->id,
                'number' => $order->order_number,
                'status' => $order->status,
                'promisedOn' => $order->promised_ship_on?->format('Y-m-d'),
                ...$operations->deadline($order),
            ]),
        ]);
    }

    public function update(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'promised_ship_on' => ['present', 'nullable', 'date_format:Y-m-d'],
            'shipping_cost_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:99999999'],
            'payment_fee_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:99999999'],
            'other_cost_cents' => ['present', 'nullable', 'integer', 'min:0', 'max:99999999'],
        ]);
        $order->update($data);
        Log::info('Prazo e custos da encomenda atualizados.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey()]);
        $this->toast('Dados operacionais guardados.');

        return back();
    }

    public function invoice(Request $request, Order $order): RedirectResponse
    {
        $data = $request->validate([
            'invoice_provider' => ['required', 'string', 'max:30'],
            'invoice_number' => ['required', 'string', 'max:60'],
            'invoice_external_id' => ['nullable', 'string', 'max:100'],
            'invoice_url' => ['nullable', 'url:https', 'max:255'],
            'invoiced_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
        ]);

        DB::transaction(function () use ($order, $data): void {
            $order = Order::query()->lockForUpdate()->findOrFail($order->id);
            if ($order->invoice_number === null && $order->paid_at === null && ! $order->isPaid()) {
                throw ValidationException::withMessages(['invoice_number' => 'A encomenda precisa de um pagamento registado.']);
            }

            // Guarda a referência de um documento efetivamente emitido fora do 12studio.
            $order->update([
                'invoice_provider' => $data['invoice_provider'],
                'invoice_number' => $data['invoice_number'],
                'invoice_external_id' => $data['invoice_external_id'] ?? null,
                'invoice_url' => $data['invoice_url'] ?? null,
                'invoiced_at' => $data['invoiced_on'],
            ]);
        });

        Log::info('Referência de faturação guardada.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey()]);
        $this->toast('Referência da fatura guardada.');

        return back();
    }

    public function invoiceData(Request $request, Order $order): JsonResponse
    {
        abort_unless($order->paid_at !== null || $order->isPaid(), 409);

        Log::info('Dados para faturação exportados.', ['order_id' => $order->id, 'user_id' => $request->user()?->getKey()]);

        return response()->json([
            'order_reference' => $order->order_number,
            'paid_on' => $order->paid_at?->toDateString(),
            'currency' => $order->currency,
            'customer' => ['name' => $order->customer_name, 'nif' => $order->nif, 'email' => $order->email, 'billing_address' => $order->billing_address],
            'items' => $order->items()->get(['product_name', 'variant_label', 'sku', 'qty', 'unit_price_cents', 'line_total_cents', 'vat_rate']),
            'shipping_cents' => $order->shipping_cents,
            'discount_cents' => $order->discount_cents,
            'adjustment_cents' => $order->adjustment_cents,
            'total_cents' => $order->total_cents,
        ])->header('Cache-Control', 'no-store, private')
            ->header('Content-Disposition', 'attachment; filename="dados-faturacao-'.$order->id.'.json"');
    }
}
