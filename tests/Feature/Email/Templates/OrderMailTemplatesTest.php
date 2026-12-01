<?php

namespace Tests\Feature\Email\Templates;

use App\Mail\OrderConfirmationMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Mail\OrderShippedMail;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Os tres emails das encomendas leem o assunto, a introducao e o fecho do
 * template. Sem gravacoes, saem como hoje (os instantaneos em
 * tests/Fixtures/mail/orders).
 */
class OrderMailTemplatesTest extends TestCase
{
    use ComparesMailFixtures;
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
        Mail::fake();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->fixMailEnvironment();
    }

    /**
     * Dados fixos, sem aspas nem apostrofos (o `e()` do template codifica o `'`
     * de outra maneira que o Blade com o CommonMark).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = []): Order
    {
        $order = Order::factory()->create([
            'order_number' => '2026-0042',
            'customer_name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'status' => 'pending_payment',
            'payment_status' => 'pending',
            'payment_method' => 'bank_transfer',
            'subtotal_cents' => 4500,
            'promo_code' => 'VERAO10',
            'discount_cents' => 450,
            'shipping_cents' => 350,
            'total_cents' => 4400,
            'shipping_method_name' => 'CTT Expresso',
            'stripe_payment_intent_id' => null,
            ...$overrides,
        ]);

        OrderItem::factory()->for($order)->create([
            'product_name' => 'Vaso Geométrico',
            'variant_label' => 'Grande',
            'unit_price_cents' => 1500,
            'qty' => 2,
            'line_total_cents' => 3000,
        ]);
        OrderItem::factory()->for($order)->create([
            'product_name' => 'Marcador de livro',
            'variant_label' => null,
            'unit_price_cents' => 1500,
            'qty' => 1,
            'line_total_cents' => 1500,
        ]);

        return $order;
    }

    /** Os instantaneos usam todos o mesmo numero de encomenda. */
    private function clearOrders(): void
    {
        OrderItem::query()->delete();
        Order::query()->delete();
    }

    private function multibancoOrder(): Order
    {
        return $this->order([
            'payment_method' => 'stripe',
            'stripe_payment_intent_id' => 'pi_mb',
            'shipping_address' => ['name' => 'Ana Silva', 'line1' => 'Rua das Flores 1', 'postalCode' => '4000-123', 'city' => 'Porto', 'country' => 'PT'],
            'multibanco_reference' => [
                'entity' => '12345',
                'reference' => '123456789',
                // 2 de dezembro, 10:49 em Lisboa.
                'expires_at' => Carbon::parse('2026-12-02 10:49:00')->getTimestamp(),
                'voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
            ],
        ]);
    }

    private function paidOrder(): Order
    {
        return $this->order(['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now()]);
    }

    private function shippedOrder(): Order
    {
        return $this->order([
            'status' => 'shipped',
            'payment_status' => 'paid',
            'paid_at' => now(),
            'tracking_number' => 'RR123456789PT',
            'tracking_url' => 'https://tracking.example/RR123456789PT',
        ]);
    }

    public function test_without_saves_html_prose_and_text_are_unchanged(): void
    {
        $this->assertMatchesMailFixture(new OrderConfirmationMail($this->order()), 'orders/confirmation');
        $this->clearOrders();
        $this->assertMatchesMailFixture(new OrderConfirmationMail($this->multibancoOrder()), 'orders/confirmation-multibanco');
        $this->clearOrders();
        $this->assertMatchesMailFixture(new OrderPaymentReceivedMail($this->paidOrder()), 'orders/payment-received');
        $this->clearOrders();
        $this->assertMatchesMailFixture(new OrderShippedMail($this->shippedOrder()), 'orders/shipped');

        // O ramo Multibanco nunca chamou o Stripe: a referencia ja estava guardada.
        $this->assertSame([], $this->stripeCalls);
    }
}
