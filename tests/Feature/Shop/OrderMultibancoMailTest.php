<?php

namespace Tests\Feature\Shop;

use App\Mail\OrderConfirmationMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Models\Order;
use App\Stripe\MultibancoReference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * A pagina do Stripe onde o cliente ve a referencia Multibanco nao tem
 * caminho de volta para a loja: o email e o sitio onde a reencontra. E quando
 * o pagamento chega, dias depois, o cliente tem de o saber.
 */
class OrderMultibancoMailTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
        Carbon::setTestNow('2026-11-25 10:00:00');
    }

    private function pending(array $overrides = []): Order
    {
        return Order::factory()->create([
            'order_number' => '2026-0042',
            'customer_name' => 'Ana Silva',
            'payment_status' => 'pending',
            'status' => 'pending_payment',
            'total_cents' => 1650,
            'stripe_payment_intent_id' => 'pi_mb',
            ...$overrides,
        ]);
    }

    /** @return array<string, mixed> */
    private function reference(int $expiresAt): array
    {
        return [
            'entity' => '12345',
            'reference' => '123456789',
            'expires_at' => $expiresAt,
            'voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
        ];
    }

    public function test_an_unpaid_multibanco_order_carries_the_reference(): void
    {
        // 2 de dezembro, 10:49 em Lisboa (UTC no inverno).
        $order = $this->pending(['multibanco_reference' => $this->reference(Carbon::parse('2026-12-02 10:49:00')->getTimestamp())]);

        $mail = new OrderConfirmationMail($order);
        $html = $mail->render();

        $mail->assertHasSubject('Encomenda 2026-0042: falta o pagamento');
        $this->assertStringContainsString('Falta o pagamento por Multibanco', $html);
        $this->assertStringContainsString('12345', $html);
        $this->assertStringContainsString('123 456 789', $html);
        $this->assertStringContainsString('16,50 €', $html);
        $this->assertStringContainsString('2 de dezembro de 2026, 10:49', $html);
        $this->assertStringContainsString('https://payments.stripe.com/multibanco/voucher/test_abc', $html);
        // Ja estava guardada: o Stripe nao foi chamado.
        $this->assertSame([], $this->stripeCalls);
    }

    public function test_the_reference_says_where_the_order_goes_and_who_should_not_pay_it(): void
    {
        // Reverificacao de 2026-11-28: uma compra sem conta com o email de
        // outra pessoa mandava-lhe, do dominio da loja, uma referencia para
        // pagar — com o nome que quem comprou escreveu e sem dizer para onde
        // ia a encomenda. A vitima pagava a encomenda de outro.
        $order = $this->pending([
            'customer_name' => 'Promocao em evil.example',
            'shipping_address' => ['name' => 'X', 'line1' => 'Rua 1', 'postalCode' => '4000-123', 'city' => 'Porto', 'country' => 'PT'],
            'multibanco_reference' => $this->reference(Carbon::parse('2026-12-02 10:49:00')->getTimestamp()),
        ]);

        $html = (new OrderConfirmationMail($order))->render();

        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringContainsString('4000-123 Porto', $html);
        $this->assertStringContainsString('Se não fizeste esta encomenda', $html);
    }

    public function test_the_reference_is_asked_to_stripe_when_the_webhook_has_not_stored_it_yet(): void
    {
        $order = $this->pending();
        $this->stripePaymentIntent('pi_mb', ['next_action' => ['type' => 'multibanco_display_details', 'multibanco_display_details' => [
            'entity' => '12345',
            'reference' => '987654321',
            'expires_at' => now()->addDays(7)->getTimestamp(),
            'hosted_voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
        ]]]);

        $html = (new OrderConfirmationMail($order))->render();

        $this->assertStringContainsString('987 654 321', $html);
        $this->assertSame('987654321', $order->fresh()?->multibanco_reference['reference'] ?? null);
    }

    public function test_a_voucher_link_that_is_not_stripes_is_dropped(): void
    {
        $order = $this->pending();
        $this->stripePaymentIntent('pi_mb', ['next_action' => ['type' => 'multibanco_display_details', 'multibanco_display_details' => [
            'entity' => '12345',
            'reference' => '987654321',
            'expires_at' => now()->addDays(7)->getTimestamp(),
            'hosted_voucher_url' => 'https://example.com/phishing',
        ]]]);

        $html = (new OrderConfirmationMail($order))->render();

        $this->assertStringContainsString('987 654 321', $html);
        $this->assertStringNotContainsString('example.com', $html);
        $this->assertStringNotContainsString('Ver a referência', $html);
    }

    public function test_without_a_reference_it_says_what_it_said_before(): void
    {
        // Uma encomenda registada a mao, por pagar e sem Stripe.
        $order = $this->pending(['stripe_payment_intent_id' => null]);

        $mail = new OrderConfirmationMail($order);
        $html = $mail->render();

        $mail->assertHasSubject('Encomenda 2026-0042 confirmada');
        $this->assertStringContainsString('Assim que o pagamento estiver confirmado', $html);
        $this->assertStringNotContainsString('Multibanco', $html);
        $this->assertSame([], $this->stripeCalls);
    }

    public function test_stripe_failing_still_sends_the_email_without_the_reference(): void
    {
        Exceptions::fake();
        $order = $this->pending();

        $html = (new OrderConfirmationMail($order))->render();

        $this->assertStringContainsString('Assim que o pagamento estiver confirmado', $html);
        $this->assertNull($order->fresh()?->multibanco_reference);
        Exceptions::assertReportedCount(1);
    }

    public function test_an_expired_or_paid_reference_is_not_shown(): void
    {
        $expired = $this->pending(['multibanco_reference' => $this->reference(now()->subMinute()->getTimestamp())]);
        $paid = $this->pending([
            'order_number' => '2026-0043',
            'payment_status' => 'paid',
            'status' => 'ready_to_ship',
            'multibanco_reference' => $this->reference(now()->addDay()->getTimestamp()),
        ]);

        $this->assertNull(MultibancoReference::current($expired));
        $this->assertNull(MultibancoReference::current($paid));
        $this->assertStringNotContainsString('123 456 789', (new OrderConfirmationMail($paid))->render());
    }

    public function test_the_payment_received_email(): void
    {
        $order = $this->pending(['payment_status' => 'paid', 'status' => 'ready_to_ship']);

        $mail = new OrderPaymentReceivedMail($order);
        $html = $mail->render();

        $mail->assertHasSubject('Pagamento recebido: encomenda 2026-0042');
        $this->assertStringContainsString('Ana Silva', $html);
        $this->assertStringContainsString('16,50 €', $html);
    }
}
