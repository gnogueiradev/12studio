<?php

namespace App\Console\Commands;

use App\Models\Checkout;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Cancela as encomendas da loja cuja referencia Multibanco ja nao se pode
 * pagar (revisao de seguranca de 2026-11-27, decidido pelo dono). Antes
 * ficavam por pagar para sempre: o stock preso e o uso do codigo de desconto
 * reservado ate alguem as cancelar a mao.
 *
 * So as da loja (nasceram de um checkout): as registadas a mao, por
 * transferencia ou em dinheiro, sao do dono. O cancelamento e o de sempre
 * (OrderService::transitionOrder): repoe o stock, expira a sessao do Stripe e
 * avisa no Discord. Um pagamento que ainda chegue depois fica registado com o
 * aviso de reembolsar, como qualquer pagamento de uma encomenda fechada.
 */
class CancelExpiredMultibancoCommand extends Command
{
    protected $signature = 'orders:cancel-expired-multibanco';

    protected $description = 'Cancela as encomendas da loja com a referencia Multibanco expirada e repoe o stock';

    public function handle(OrderService $orders): int
    {
        $graceSeconds = (int) config('shop.multibanco.grace_hours', 24) * 3600;
        $withoutReferenceDays = (int) config('shop.multibanco.cancel_without_reference_days', 10);
        $now = now()->getTimestamp();
        $cancelled = 0;

        $candidates = Order::query()
            ->where('status', 'pending_payment')
            ->where('payment_status', 'pending')
            ->whereIn('id', Checkout::query()->whereNotNull('order_id')->select('order_id'))
            ->get();

        foreach ($candidates as $order) {
            $reference = $order->multibanco_reference;
            $expiresAt = is_array($reference) ? (int) ($reference['expires_at'] ?? 0) : null;

            $expired = $expiresAt !== null
                ? $expiresAt > 0 && $expiresAt + $graceSeconds < $now
                : $order->created_at !== null && $order->created_at->lessThan(now()->subDays($withoutReferenceDays));

            if (! $expired) {
                continue;
            }

            try {
                $orders->transitionOrder($order, 'cancelled', null, 'Cancelada sozinha: a referência Multibanco expirou sem pagamento. Stock reposto.');
                $cancelled++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        $this->info("Encomendas canceladas: {$cancelled}.");

        return self::SUCCESS;
    }
}
