<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class BatchDispatchController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('admin/encomendas/expedicao', [
            'orders' => $this->ready()->paginate(30)->through(fn (Order $order): array => [
                'id' => $order->id,
                'number' => $order->order_number,
                'customer' => $order->customer_name,
                'address' => $order->shipping_address,
                'tracking' => $order->tracking_number,
            ]),
        ]);
    }

    public function labels(Request $request): HttpResponse
    {
        $data = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:30'], 'ids.*' => ['integer', 'distinct']]);
        $orders = $this->ready()->whereKey($data['ids'])->get();
        abort_unless($orders->count() === count($data['ids']), 409, 'Pelo menos uma encomenda já saiu da expedição.');

        Log::info('Etiquetas de morada preparadas.', ['order_ids' => $orders->modelKeys(), 'user_id' => $request->user()?->getKey()]);

        return response()->view('admin.dispatch-labels', ['orders' => $orders], 200, ['Cache-Control' => 'no-store, private']);
    }

    public function ship(Request $request, OrderService $orders): RedirectResponse
    {
        $data = $request->validate([
            'shipments' => ['required', 'array', 'min:1', 'max:30'],
            'shipments.*.id' => ['required', 'integer', 'distinct'],
            'shipments.*.tracking' => ['required', 'string', 'max:100'],
        ]);
        $ids = array_column($data['shipments'], 'id');
        $user = $request->user();
        $context = ['order_ids' => $ids, 'user_id' => $user?->getKey()];
        Log::info('Expedição em lote iniciada.', $context);

        try {
            DB::transaction(function () use ($data, $ids, $orders, $user): void {
                $found = Order::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                foreach ($data['shipments'] as $line) {
                    $order = $found->get((int) $line['id']);
                    if ($order !== null && $order->status === 'shipped' && $order->tracking_number === $line['tracking']) {
                        continue;
                    }
                    if ($order === null || $order->status !== 'ready_to_ship' || ! $order->hasPayment() || $order->shipping_address === null) {
                        throw ValidationException::withMessages(['shipments' => 'Pelo menos uma encomenda já saiu da expedição. Atualiza a lista.']);
                    }
                    $orders->setTracking($order, [
                        'tracking_number' => $line['tracking'],
                        'tracking_url' => $order->tracking_number === $line['tracking'] ? $order->tracking_url : null,
                    ]);
                    $orders->transitionOrder($order, 'shipped', $user, 'Expedição em lote.');
                }
            });
        } catch (ValidationException $exception) {
            Log::warning('Expedição em lote recusada.', $context + ['errors' => $exception->errors()]);
            throw $exception;
        } catch (RuntimeException $exception) {
            Log::warning('Expedição em lote recusada.', $context + ['exception_type' => $exception::class]);
            throw ValidationException::withMessages(['shipments' => 'A expedição não foi concluída. Confirma o estado e pagamento das encomendas.']);
        }

        Log::info('Expedição em lote concluída.', $context);
        $this->toast('Expedição registada.');

        return back();
    }

    /** @return Builder<Order> */
    private function ready(): Builder
    {
        return Order::query()->where('status', 'ready_to_ship')->where('payment_status', 'paid')->whereNotNull('shipping_address')
            ->orderByRaw('CASE WHEN promised_ship_on IS NULL THEN 1 ELSE 0 END')->orderBy('promised_ship_on')->orderBy('id');
    }
}
