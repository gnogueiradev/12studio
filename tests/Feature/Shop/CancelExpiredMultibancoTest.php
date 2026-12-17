<?php

namespace Tests\Feature\Shop;

use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Variant;
use App\Services\OrderService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-11-27 (decidido pelo dono): uma referencia
 * Multibanco que nunca se paga deixava a encomenda da loja por pagar para
 * sempre, com o stock preso e o uso do codigo de desconto reservado. Uma vez
 * por dia cancelam-se as que ja nao se podem pagar: repoe o stock, expira a
 * sessao do Stripe e avisa no Discord (a transicao de sempre).
 */
class CancelExpiredMultibancoTest extends TestCase
{
    use RefreshDatabase;

    private function storeOrder(array $attributes = []): Order
    {
        $order = Order::factory()->create(['sales_channel' => 'website', 'payment_method' => 'multibanco', ...$attributes]);
        Checkout::factory()->create(['order_id' => $order->id, 'status' => 'completed']);

        return $order;
    }

    private function reference(int $expiresAt): array
    {
        return ['entity' => '12345', 'reference' => '123456789', 'expires_at' => $expiresAt, 'voucher_url' => null];
    }

    public function test_a_store_order_whose_reference_expired_over_a_day_ago_is_cancelled_and_restocked(): void
    {
        $variant = Variant::factory()->stock(3)->create();
        $order = $this->storeOrder(['multibanco_reference' => $this->reference(now()->subDays(2)->getTimestamp())]);
        OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'qty' => 2, 'fulfillment_mode' => 'in_stock']);

        $this->artisan('orders:cancel-expired-multibanco')->assertSuccessful();

        $order->refresh();
        $this->assertSame('cancelled', $order->status);
        $this->assertSame('pending', $order->payment_status);
        $this->assertSame(5, $variant->fresh()?->stock);
        $this->assertTrue($order->statusHistories()->where('note', 'like', '%Multibanco%')->exists());
    }

    public function test_a_store_order_without_a_reference_is_cancelled_once_too_old(): void
    {
        // Sem referencia nenhuma guardada conta a idade. (A que o aviso do
        // Stripe da como falhada fica, vencida: ver o CheckoutWebhookTest.)
        $old = $this->storeOrder(['multibanco_reference' => null, 'created_at' => now()->subDays(15)]);
        // Uma referencia que nao se chegou a gravar (o Stripe nao respondeu)
        // pode estar viva ate ao prazo dela: so passados 14 dias.
        $recent = $this->storeOrder(['multibanco_reference' => null, 'created_at' => now()->subDays(10)]);

        $this->artisan('orders:cancel-expired-multibanco')->assertSuccessful();

        $this->assertSame('cancelled', $old->fresh()?->status);
        $this->assertSame('pending_payment', $recent->fresh()?->status);
    }

    public function test_what_can_still_be_paid_or_is_not_from_the_store_stays(): void
    {
        $live = $this->storeOrder(['multibanco_reference' => $this->reference(now()->addDay()->getTimestamp())]);
        $justExpired = $this->storeOrder(['multibanco_reference' => $this->reference(now()->subHours(6)->getTimestamp())]);
        $paid = $this->storeOrder(['multibanco_reference' => $this->reference(now()->subDays(5)->getTimestamp())]);
        $paid->forceFill(['payment_status' => 'paid', 'status' => 'in_production'])->save();
        // Encomenda a mao, por transferencia: nao e da loja, o dono trata dela.
        $manual = Order::factory()->create(['sales_channel' => 'website', 'created_at' => now()->subDays(30)]);

        $this->artisan('orders:cancel-expired-multibanco')->assertSuccessful();

        $this->assertSame('pending_payment', $live->fresh()?->status);
        $this->assertSame('pending_payment', $justExpired->fresh()?->status);
        $this->assertSame('in_production', $paid->fresh()?->status);
        $this->assertSame('pending_payment', $manual->fresh()?->status);
    }

    public function test_it_runs_every_day(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'orders:cancel-expired-multibanco'));

        $this->assertNotNull($event);
        // De manha em Lisboa: o email "encomenda cancelada" nao chega de madrugada.
        $this->assertSame('5 9 * * *', $event->expression);
        $this->assertSame('Europe/Lisbon', $event->timezone);
        $this->assertTrue($event->withoutOverlapping);
    }

    public function test_a_stale_copy_never_cancels_an_order_paid_in_the_meantime(): void
    {
        // Pen testing de 2026-12-09: o comando (ou o botao "Cancelar") le a
        // encomenda antes da transacao. Se o pagamento do Multibanco chegar
        // pelo webhook entre a leitura e a escrita, a copia antiga passava
        // nas regras e a encomenda paga ficava cancelada, com o stock reposto.
        $variant = Variant::factory()->stock(3)->create();
        $order = $this->storeOrder(['multibanco_reference' => $this->reference(now()->subDays(2)->getTimestamp())]);
        OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'qty' => 2, 'fulfillment_mode' => 'in_stock']);

        $stale = Order::query()->findOrFail($order->id);
        Order::query()->whereKey($order->id)->update(['payment_status' => 'paid', 'status' => 'paid', 'paid_at' => now()]);

        try {
            app(OrderService::class)->transitionOrder($stale, 'cancelled');
            $this->fail('A copia antiga cancelou uma encomenda paga.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('mudou entretanto', $exception->getMessage());
        }

        $this->assertSame('paid', $order->refresh()->status);
        $this->assertSame(3, $variant->refresh()->stock);

        $this->expectException(RuntimeException::class);
        app(OrderService::class)->setPaymentStatus(Order::query()->findOrFail($order->id)->forceFill(['payment_status' => 'pending'])->syncOriginal(), 'failed');
    }
}
