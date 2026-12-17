<?php

namespace Tests\Feature\Stripe;

use App\Jobs\ReconcileStripePayments;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use App\Models\User;
use App\Stripe\StripeReconciliation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class StripeReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_compares_recent_charges_and_refunds_without_modifying_orders(): void
    {
        $order = Order::factory()->create(['total_cents' => 4000, 'stripe_payment_intent_id' => 'pi_pending']);
        $refund = Order::factory()->paid()->create(['total_cents' => 4000, 'stripe_payment_intent_id' => 'pi_refund']);
        $checkoutOrder = Order::factory()->paid()->create(['total_cents' => 4000, 'stripe_payment_intent_id' => 'pi_ok']);
        $checkout = Checkout::factory()->for($checkoutOrder)->create();
        $this->setting();

        Http::fake(['stripe.test/v1/events*' => function (Request $request) use ($checkout) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->assertSame('GET', $request->method());
            $this->assertContains('charge.refunded', $query['types']);
            $second = ($query['starting_after'] ?? null) === 'evt_refund';

            return Http::response([
                'has_more' => ! $second,
                'data' => $second ? [
                    $this->event('evt_original', 'ch_refund', 'pi_refund', 4000),
                    $this->event('evt_checkout', 'ch_ok', 'pi_ok', 4000, metadata: ['checkout_id' => (string) $checkout->id]),
                ] : [
                    $this->event('evt_pending', 'ch_pending', 'pi_pending', 3800),
                    $this->event('evt_missing', 'ch_missing', 'pi_missing', 4000),
                    $this->event('evt_refund', 'ch_refund', 'pi_refund', 4000, 4000),
                ],
            ]);
        }]);

        app(StripeReconciliation::class)->run();

        $this->actingAs(User::factory()->admin()->create())->get(route('admin.encomendas.reconciliacao.show'))
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('admin/encomendas/reconciliacao-stripe')
            ->where('testMode', true)->where('report.checkedCount', 4)->has('report.rows', 3)
            ->where('report.rows.0.orderId', $order->id)->has('report.rows.0.issues', 2)
            ->where('report.rows.1.orderId', null)
            ->where('report.rows.2.orderId', $refund->id)
            ->where('report.rows.2.refundedCents', 4000));

        $this->assertSame('pending', $order->refresh()->payment_status);
        $this->assertSame('paid', $refund->refresh()->payment_status);
    }

    public function test_ctt_postage_paid_apart_is_not_reported(): void
    {
        // Entrega em mao de 20 EUR passada a CTT: os portes (4,50) pagos noutro
        // pagamento, e somados ao total da encomenda.
        $order = Order::factory()->paid()->create(['total_cents' => 2450, 'stripe_payment_intent_id' => 'pi_order']);
        ShippingSwitchOffer::factory()->for($order)->create([
            'amount_cents' => 450, 'status' => ShippingSwitchOffer::PAID, 'stripe_payment_intent_id' => 'pi_postage', 'paid_at' => now(),
        ]);
        $wrong = Order::factory()->paid()->create(['total_cents' => 2450, 'stripe_payment_intent_id' => 'pi_wrong']);
        ShippingSwitchOffer::factory()->for($wrong)->create([
            'amount_cents' => 450, 'status' => ShippingSwitchOffer::PAID, 'stripe_payment_intent_id' => 'pi_wrong_postage', 'paid_at' => now(),
        ]);
        $this->setting();

        Http::fake(['stripe.test/v1/events*' => Http::response(['has_more' => false, 'data' => [
            $this->event('evt_order', 'ch_order', 'pi_order', 2000),
            $this->event('evt_postage', 'ch_postage', 'pi_postage', 450, metadata: ['shipping_switch_offer_id' => '1']),
            // Os portes cobrados a mais: continua a aparecer.
            $this->event('evt_wrong', 'ch_wrong', 'pi_wrong_postage', 500),
        ]])]);

        app(StripeReconciliation::class)->run();

        $report = app(StripeReconciliation::class)->report();
        $this->assertSame(3, $report['checkedCount']);
        $this->assertCount(1, $report['rows']);
        $this->assertSame($wrong->id, $report['rows'][0]['orderId']);
        $this->assertSame(['Valor ou moeda diferentes'], $report['rows'][0]['issues']);
    }

    public function test_an_invalid_response_keeps_the_last_results_and_non_admins_cannot_request_a_run(): void
    {
        $this->setting();
        Http::fake(['stripe.test/v1/events*' => Http::sequence()
            ->push(['has_more' => false, 'data' => []])
            ->push(['data' => null])]);

        $service = app(StripeReconciliation::class);
        $service->run();

        try {
            $service->run();
            $this->fail('A resposta inválida devia fazer falhar a verificação.');
        } catch (RuntimeException) {
            $this->assertSame(0, $service->report()['checkedCount']);
            $this->assertNotNull($service->report()['failedAt']);
        }

        Queue::fake();
        $this->actingAs(User::factory()->production()->create())->post(route('admin.encomendas.reconciliacao.refresh'))->assertForbidden();
        Queue::assertNothingPushed();

        $this->actingAs(User::factory()->admin()->create())->post(route('admin.encomendas.reconciliacao.refresh'))->assertRedirect();
        Queue::assertPushed(ReconcileStripePayments::class);
    }

    private function setting(): void
    {
        config([
            'stripe.enabled' => true,
            'inertia.ssr.enabled' => false,
            'stripe.secret' => 'sk_'.'test_reconciliation',
            'stripe.api_url' => 'https://stripe.test/v1',
        ]);
        Http::preventStrayRequests();
    }

    /** @param  array<string, string>  $metadata */
    private function event(string $event, string $charge, string $intent, int $amount, int $refund = 0, array $metadata = []): array
    {
        return ['id' => $event, 'data' => ['object' => [
            'id' => $charge,
            'payment_intent' => $intent,
            'captured' => true,
            'currency' => 'eur',
            'amount_captured' => $amount,
            'amount_refunded' => $refund,
            'metadata' => $metadata,
        ]]];
    }
}
