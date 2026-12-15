<?php

namespace Tests\Feature\Stripe;

use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\ShippingSwitchOffers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\TestCase;

/**
 * Pagar os portes de uma proposta de envio por CTT (/portes/{token}): abrir
 * so mostra, pagar cria a sessao do Stripe com o valor congelado da proposta,
 * e o aviso do Stripe passa a encomenda de entrega em mao para CTT uma so vez.
 */
class ShippingSwitchPaymentTest extends TestCase
{
    use FakesDiscord;
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['access.store_open' => true]);
        $this->fakeStripe();
        $this->fakeDiscord();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $order
     */
    private function offer(array $attributes = [], array $order = []): ShippingSwitchOffer
    {
        $order = Order::factory()->paid()->create([
            'delivery_method' => 'hand',
            'shipping_method_name' => Order::HAND_DELIVERY_METHOD_NAME,
            'subtotal_cents' => 3000,
            'shipping_cents' => 0,
            'total_cents' => 3000,
            'email' => 'cliente@example.com',
            'phone' => '912345678',
            'shipping_address' => ['line1' => 'Rua Secreta 1', 'city' => 'Gaia'],
            ...$order,
        ]);

        return ShippingSwitchOffer::factory()->for($order)->create($attributes);
    }

    private function link(ShippingSwitchOffer $offer): string
    {
        return '/portes/'.$offer->token;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function paidSession(ShippingSwitchOffer $offer, array $overrides = []): array
    {
        return [
            'id' => 'cs_test_'.Str::random(10),
            'object' => 'checkout.session',
            'client_reference_id' => 'portes-'.$offer->id,
            'metadata' => ['shipping_switch_offer_id' => (string) $offer->id],
            'payment_status' => 'paid',
            'amount_total' => $offer->amount_cents,
            'payment_intent' => 'pi_portes',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $object
     * @return array<string, mixed>
     */
    private function event(string $type, array $object): array
    {
        return ['id' => 'evt_'.Str::random(16), 'object' => 'event', 'type' => $type, 'data' => ['object' => $object]];
    }

    /**
     * @param  array<string, mixed>  $event
     * @return TestResponse<Response>
     */
    private function send(array $event): TestResponse
    {
        $body = (string) json_encode($event);
        $timestamp = now()->getTimestamp();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", self::stripeWebhookSecret());

        return $this->call('POST', '/webhooks/stripe', [], [], [], [
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }

    public function test_opening_the_link_creates_nothing_in_stripe(): void
    {
        $offer = $this->offer();

        $response = $this->get($this->link($offer));

        $response->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/shipping-switch')
                ->where('state', 'payable')
                ->where('orderNumber', $offer->order->order_number)
                ->where('amountCents', 450));

        $this->assertSame([], $this->stripeCalls);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('Rua Secreta', (string) $response->getContent());
        $this->assertStringNotContainsString('cliente@example.com', (string) $response->getContent());
        $this->assertStringNotContainsString('912345678', (string) $response->getContent());
    }

    public function test_the_localized_link_opens_too(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
        $offer = $this->offer();

        $this->get('/fr/portes/'.$offer->token)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'payable'));
        $this->get('/xx/portes/'.$offer->token)->assertNotFound();
    }

    public function test_a_wrong_token_or_stripe_disabled_is_a_404(): void
    {
        $offer = $this->offer();

        $this->get('/portes/'.str_repeat('a', 64))->assertNotFound();
        $this->get('/portes/curto')->assertNotFound();

        config(['stripe.enabled' => false]);
        $this->get($this->link($offer))->assertNotFound();
        $this->post($this->link($offer))->assertNotFound();
    }

    public function test_paying_creates_a_session_for_the_postage_only(): void
    {
        $offer = $this->offer();

        $response = $this->post($this->link($offer));

        $offer->refresh();
        $session = $this->stripe['sessions'][$offer->stripe_session_id];
        $response->assertRedirect($session['url']);

        $request = $session['request'];
        $this->assertCount(1, $request['line_items']);
        $this->assertSame('450', $request['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('1', $request['line_items'][0]['quantity']);
        $this->assertSame(['multibanco'], $request['excluded_payment_method_types']);
        $this->assertSame('portes-'.$offer->id, $request['client_reference_id']);
        $this->assertSame((string) $offer->id, $request['metadata']['shipping_switch_offer_id']);
        $this->assertArrayNotHasKey('shipping_options', $request);
        $this->assertArrayNotHasKey('discounts', $request);
        $this->assertSame(450, $session['amount_total']);
        $this->assertSame('portes-'.$offer->id.'-'.substr(sha1($offer->token), 0, 12).'-session-1', $this->stripeCallsTo('POST', 'checkout/sessions')[0]['idempotency']);
    }

    public function test_the_amount_is_the_frozen_one_even_if_the_config_changes(): void
    {
        $offer = $this->offer(['amount_cents' => 450]);
        config(['shop.shipping.national_cents' => 900]);

        $this->post($this->link($offer));

        $session = $this->stripe['sessions'][$offer->refresh()->stripe_session_id];
        $this->assertSame(450, $session['amount_total']);
    }

    public function test_paying_twice_reuses_nothing_open_and_expires_the_previous_session(): void
    {
        $offer = $this->offer();

        $this->post($this->link($offer));
        $first = $offer->refresh()->stripe_session_id;
        $this->post($this->link($offer));
        $second = $offer->refresh()->stripe_session_id;

        $this->assertNotSame($first, $second);
        $this->assertSame('expired', $this->stripe['sessions'][$first]['status']);
        $this->assertSame('open', $this->stripe['sessions'][$second]['status']);
        $keys = array_map(fn (array $call): ?string => $call['idempotency'], $this->stripeCallsTo('POST', 'checkout/sessions'));
        $this->assertCount(2, array_unique($keys));
    }

    public function test_a_session_already_submitted_does_not_open_another(): void
    {
        $offer = $this->offer();

        $this->post($this->link($offer));
        $session = $offer->refresh()->stripe_session_id;
        $this->stripe['sessions'][$session]['status'] = 'complete';

        $this->post($this->link($offer))->assertRedirect(url($this->link($offer)).'?pago=1');

        $this->assertCount(1, $this->stripeCallsTo('POST', 'checkout/sessions'));
    }

    public function test_a_withdrawn_offer_link_is_unavailable(): void
    {
        $offer = $this->offer();
        $offer->update(['status' => ShippingSwitchOffer::WITHDRAWN, 'withdrawn_at' => now()]);

        $this->get($this->link($offer))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('state', 'unavailable'));
        $this->post($this->link($offer))->assertRedirect($this->link($offer));

        $this->assertSame([], $this->stripeCalls);
    }

    public function test_an_offer_on_a_delivered_order_is_unavailable(): void
    {
        $offer = $this->offer(order: ['status' => 'delivered']);

        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page->where('state', 'unavailable'));
        $this->post($this->link($offer));

        $this->assertSame([], $this->stripeCalls);
    }

    public function test_a_paid_offer_shows_as_paid(): void
    {
        $offer = $this->offer(['status' => ShippingSwitchOffer::PAID, 'paid_at' => now()]);

        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page->where('state', 'paid'));
        $this->post($this->link($offer));

        $this->assertSame([], $this->stripeCalls);
    }

    public function test_a_paid_offer_on_an_order_closed_later_says_only_that_it_is_paid(): void
    {
        $offer = $this->offer(['status' => ShippingSwitchOffer::PAID, 'paid_at' => now()], ['status' => 'cancelled']);

        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page->where('state', 'paid_closed'));

        $offer->order->update(['status' => 'in_production']);
        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page->where('state', 'paid'));
    }

    public function test_paying_a_dead_offer_tells_the_customer_it_will_be_refunded(): void
    {
        $offer = $this->offer();
        $offer->update(['status' => ShippingSwitchOffer::WITHDRAWN, 'withdrawn_at' => now()]);

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'refund')
            ->where('amountCents', 450));
        $this->post($this->link($offer));
        $this->assertSame([], $this->stripeCallsTo('POST', 'checkout/sessions'));
    }

    public function test_once_the_late_payment_is_refunded_the_page_says_it_was_returned(): void
    {
        $offer = $this->offer();
        $offer->update(['status' => ShippingSwitchOffer::WITHDRAWN, 'withdrawn_at' => now()]);
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_portes', 'amount' => 450, 'amount_refunded' => 450, 'refunded' => true]))->assertNoContent();

        $this->assertNotNull($offer->refresh()->refunded_at);
        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page
            ->where('state', 'refunded')
            ->where('amountCents', 450));
    }

    public function test_paid_postage_refunded_after_the_order_closed_says_it_was_returned(): void
    {
        $offer = $this->offer(order: ['stripe_payment_intent_id' => 'pi_original']);
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();
        $offer->order->update(['status' => 'cancelled']);

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_portes', 'amount' => 450, 'amount_refunded' => 450, 'refunded' => true]))->assertNoContent();

        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page->where('state', 'refunded'));
    }

    public function test_a_partial_postage_refund_does_not_say_it_was_returned(): void
    {
        $offer = $this->offer();
        $offer->update(['status' => ShippingSwitchOffer::WITHDRAWN, 'withdrawn_at' => now()]);
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_portes', 'amount' => 450, 'amount_refunded' => 200, 'refunded' => false]))->assertNoContent();

        $this->assertNull($offer->refresh()->refunded_at);
        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page->where('state', 'refund'));
    }

    public function test_a_paid_offer_switches_the_order_to_ctt(): void
    {
        $offer = $this->offer();
        $order = $offer->order;
        $session = $this->paidSession($offer);

        $this->send($this->event('checkout.session.completed', $session))->assertNoContent();

        $order->refresh();
        $this->assertSame('post', $order->delivery_method);
        $this->assertSame(450, $order->shipping_cents);
        $this->assertSame(3450, $order->total_cents);
        $this->assertSame('CTT', $order->shipping_method_name);
        $this->assertSame('paid', $order->payment_status);

        $offer->refresh();
        $this->assertSame('paid', $offer->status);
        $this->assertNotNull($offer->paid_at);
        $this->assertSame('pi_portes', $offer->stripe_payment_intent_id);
        $this->assertSame($session['id'], $offer->stripe_session_id);

        $this->assertSame(1, $order->statusHistories()->where('note', 'Portes CTT pagos pelo cliente (4,50 €).')->count());
        $this->assertAlerted('encomendas', "Portes pagos — {$order->order_number}, segue por CTT");
    }

    public function test_the_order_payment_intent_is_not_touched(): void
    {
        $offer = $this->offer(order: ['stripe_payment_intent_id' => 'pi_original', 'stripe_session_id' => 'cs_original']);

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $order = $offer->order->refresh();
        $this->assertSame('pi_original', $order->stripe_payment_intent_id);
        $this->assertSame('cs_original', $order->stripe_session_id);
    }

    public function test_the_same_payment_twice_changes_the_order_once(): void
    {
        $offer = $this->offer();
        $session = $this->paidSession($offer);

        $this->send($this->event('checkout.session.completed', $session))->assertNoContent();
        // Outro aviso (outro id de evento) da mesma sessao paga.
        $this->send($this->event('checkout.session.async_payment_succeeded', $session))->assertNoContent();
        // E o mesmo aviso repetido.
        $event = $this->event('checkout.session.completed', $session);
        $this->send($event)->assertNoContent();
        $this->send($event)->assertNoContent();

        $order = $offer->order->refresh();
        $this->assertSame(3450, $order->total_cents);
        $this->assertSame(450, $order->shipping_cents);
        $this->assertSame(1, $order->statusHistories()->where('note', 'like', 'Portes CTT pagos%')->count());
        $this->assertSame(0, $order->statusHistories()->where('note', 'like', '%Atenção%')->count());
        $this->assertCount(1, array_filter($this->alertTitles('encomendas'), fn (string $title): bool => str_contains($title, 'Portes pagos')));
    }

    public function test_a_second_session_paid_on_a_paid_offer_changes_nothing_but_warns(): void
    {
        $offer = $this->offer();

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer, ['payment_intent' => 'pi_segundo'])))->assertNoContent();

        $order = $offer->order->refresh();
        $this->assertSame(3450, $order->total_cents);
        $this->assertSame(450, $order->shipping_cents);
        $this->assertSame(1, $order->statusHistories()->where('note', 'like', '%reembolsa%')->count());
        $this->assertSame('pi_portes', $offer->refresh()->stripe_payment_intent_id);
    }

    public function test_paying_after_the_order_was_delivered_changes_nothing(): void
    {
        $offer = $this->offer(order: ['status' => 'delivered']);
        $order = $offer->order;

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $order->refresh();
        $this->assertSame(3000, $order->total_cents);
        $this->assertSame(0, $order->shipping_cents);
        $this->assertSame('hand', $order->delivery_method);
        $this->assertSame('delivered', $order->status);
        $this->assertSame('offered', $offer->refresh()->status);
        $this->assertSame(1, $order->statusHistories()->where('note', 'like', '%reembolsa%')->count());
        $this->assertSame([], array_filter($this->alertTitles('encomendas'), fn (string $title): bool => str_contains($title, 'Portes pagos')));
    }

    public function test_paying_a_withdrawn_offer_changes_nothing(): void
    {
        $offer = $this->offer();
        $offer->update(['status' => ShippingSwitchOffer::WITHDRAWN, 'withdrawn_at' => now()]);
        $order = $offer->order;

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $order->refresh();
        $this->assertSame(3000, $order->total_cents);
        $this->assertSame('hand', $order->delivery_method);
        $this->assertSame('withdrawn', $offer->refresh()->status);
        $this->assertSame(1, $order->statusHistories()->where('note', 'like', '%reembolsa%')->count());
    }

    public function test_the_offer_amount_is_what_is_recorded_even_if_stripe_says_another(): void
    {
        $offer = $this->offer();

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer, ['amount_total' => 900])))->assertNoContent();

        $order = $offer->order->refresh();
        $this->assertSame(3450, $order->total_cents);
        $this->assertSame(450, $order->shipping_cents);
        $this->assertSame(1, $order->statusHistories()->where('note', 'like', '%foram pagos 9,00 €%')->count());
    }

    public function test_an_unpaid_session_changes_nothing(): void
    {
        $offer = $this->offer();

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer, ['payment_status' => 'unpaid'])))->assertNoContent();

        $this->assertSame('hand', $offer->order->refresh()->delivery_method);
        $this->assertSame('offered', $offer->refresh()->status);
    }

    public function test_a_reference_without_matching_metadata_is_ignored(): void
    {
        $offer = $this->offer();

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer, ['metadata' => []])))->assertNoContent();
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer, ['client_reference_id' => 'portes-'.($offer->id + 1)])))->assertNoContent();

        $this->assertSame('hand', $offer->order->refresh()->delivery_method);
        $this->assertSame('offered', $offer->refresh()->status);
    }

    public function test_refunding_the_postage_leaves_a_note_only(): void
    {
        $offer = $this->offer(order: ['stripe_payment_intent_id' => 'pi_original']);
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();
        $order = $offer->order->refresh();

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_portes', 'amount' => 450, 'amount_refunded' => 450, 'refunded' => true]))->assertNoContent();

        $order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame('paid', $order->status);
        $this->assertSame(3450, $order->total_cents);
        $this->assertSame(1, $order->statusHistories()->where('note', 'like', 'Portes reembolsados no Stripe: 4,50 €%')->count());
    }

    public function test_a_late_payment_that_is_refunded_is_noted_on_the_order(): void
    {
        $offer = $this->offer(order: ['status' => 'delivered']);
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_portes', 'amount' => 450, 'amount_refunded' => 450, 'refunded' => true]))->assertNoContent();

        $order = $offer->order->refresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertSame(1, $order->statusHistories()->where('note', 'like', 'Portes reembolsados no Stripe%')->count());
    }

    public function test_a_paid_order_still_refunds_as_before(): void
    {
        $offer = $this->offer(order: ['stripe_payment_intent_id' => 'pi_original']);
        $order = $offer->order;

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_original', 'amount' => 3000, 'amount_refunded' => 3000, 'refunded' => true]))->assertNoContent();

        $this->assertSame('refunded', $order->refresh()->payment_status);
        $this->assertSame(0, $order->statusHistories()->where('note', 'like', 'Portes reembolsados%')->count());
    }

    public function test_refunding_the_order_reminds_the_owner_of_the_separate_postage(): void
    {
        $offer = $this->offer(order: ['stripe_payment_intent_id' => 'pi_original']);
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();
        $order = $offer->order->refresh();

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_original', 'amount' => 3000, 'amount_refunded' => 3000, 'refunded' => true]))->assertNoContent();

        $this->assertSame('refunded', $order->refresh()->payment_status);
        $this->assertSame(1, $order->statusHistories()
            ->where('note', 'Atenção: os portes CTT (4,50 €) foram pagos à parte — reembolsa-os também no Stripe.')
            ->count());
    }

    public function test_a_partial_refund_of_the_order_does_not_mention_the_postage(): void
    {
        $offer = $this->offer(order: ['stripe_payment_intent_id' => 'pi_original']);
        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $this->send($this->event('charge.refunded', ['payment_intent' => 'pi_original', 'amount' => 3000, 'amount_refunded' => 1000, 'refunded' => false]))->assertNoContent();

        $this->assertSame(0, $offer->order->statusHistories()->where('note', 'like', 'Atenção: os portes CTT%')->count());
    }

    public function test_the_account_shows_the_open_offer(): void
    {
        $offer = $this->offer();
        $user = User::factory()->create();
        $offer->order->forceFill(['user_id' => $user->id])->save();
        $this->actingAs($user, 'customer');
        Auth::shouldUse('web');

        $this->get('/conta/encomendas/'.$offer->order->order_number)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.shippingOffer.url', rtrim((string) config('app.url'), '/').'/portes/'.$offer->token));

        $offer->update(['status' => ShippingSwitchOffer::WITHDRAWN, 'withdrawn_at' => now()]);

        $this->get('/conta/encomendas/'.$offer->order->order_number)
            ->assertInertia(fn (Assert $page) => $page->where('order.shippingOffer', null));
    }

    public function test_the_account_has_no_offer_link_for_a_closed_order(): void
    {
        $offer = $this->offer(order: ['status' => 'delivered']);
        $user = User::factory()->create();
        $offer->order->forceFill(['user_id' => $user->id])->save();
        $this->actingAs($user, 'customer');
        Auth::shouldUse('web');

        $this->get('/conta/encomendas/'.$offer->order->order_number)
            ->assertInertia(fn (Assert $page) => $page->where('order.shippingOffer', null));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function orderStatuses(): array
    {
        return [
            'paid' => ['paid', 'hand', 'payable'],
            'in production' => ['in_production', 'hand', 'payable'],
            'ready to ship' => ['ready_to_ship', 'hand', 'payable'],
            'shipped' => ['shipped', 'hand', 'unavailable'],
            'delivered' => ['delivered', 'hand', 'unavailable'],
            'cancelled' => ['cancelled', 'hand', 'unavailable'],
            'refunded' => ['refunded', 'hand', 'unavailable'],
            'already post' => ['paid', 'post', 'unavailable'],
        ];
    }

    #[DataProvider('orderStatuses')]
    public function test_the_page_the_session_the_webhook_and_the_account_agree(string $status, string $delivery, string $state): void
    {
        $offer = $this->offer(order: ['status' => $status, 'delivery_method' => $delivery]);
        $user = User::factory()->create();
        $offer->order->forceFill(['user_id' => $user->id])->save();

        $this->get($this->link($offer))->assertInertia(fn (Assert $page) => $page->where('state', $state));

        $this->post($this->link($offer));
        $this->assertCount($state === 'payable' ? 1 : 0, $this->stripeCallsTo('POST', 'checkout/sessions'));

        $this->actingAs($user, 'customer');
        Auth::shouldUse('web');
        $this->get('/conta/encomendas/'.$offer->order->order_number)
            ->assertInertia(fn (Assert $page) => $state === 'payable'
                ? $page->where('order.shippingOffer.url', fn (string $url): bool => str_contains($url, $offer->token))
                : $page->where('order.shippingOffer', null));

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();
        $this->assertSame($state === 'payable' ? 'paid' : 'offered', $offer->refresh()->status);
        $this->assertSame($state === 'payable' ? 3450 : 3000, $offer->order->refresh()->total_cents);
    }

    public function test_withdrawing_expires_the_open_postage_session(): void
    {
        $offer = $this->offer();
        $this->post($this->link($offer));
        $session = $offer->refresh()->stripe_session_id;

        app(OrderService::class)->transitionOrder($offer->order->refresh(), 'delivered', User::factory()->admin()->create());

        $this->assertSame('withdrawn', $offer->refresh()->status);
        $this->assertSame('expired', $this->stripe['sessions'][$session]['status']);
        $this->assertCount(1, $this->stripeCallsTo('POST', "checkout/sessions/{$session}/expire"));
    }

    public function test_withdrawing_a_submitted_session_expires_nothing(): void
    {
        $offer = $this->offer();
        $this->post($this->link($offer));
        $offer->refresh()->update(['stripe_payment_intent_id' => 'pi_submetido']);

        app(ShippingSwitchOffers::class)->withdraw($offer, null);

        $this->assertSame('withdrawn', $offer->refresh()->status);
        $this->assertSame([], $this->stripeCallsTo('POST', 'checkout/sessions/*/expire'));
    }

    public function test_a_stripe_failure_does_not_stop_the_withdrawal(): void
    {
        Sleep::fake();
        $offer = $this->offer();
        $this->post($this->link($offer));
        $session = $offer->refresh()->stripe_session_id;
        // O Stripe nao responde: a leitura da sessao falha sempre.
        $this->stripeLostResponses[] = "checkout/sessions/{$session}";

        $order = app(OrderService::class)->transitionOrder($offer->order->refresh(), 'cancelled', User::factory()->admin()->create());

        $this->assertSame('cancelled', $order->status);
        $this->assertSame('withdrawn', $offer->refresh()->status);
        $this->assertSame('open', $this->stripe['sessions'][$session]['status']);
    }

    public function test_a_missing_order_is_reported_not_a_500(): void
    {
        $offer = $this->offer();
        Schema::disableForeignKeyConstraints();
        Order::query()->whereKey($offer->order_id)->delete();
        Schema::enableForeignKeyConstraints();

        $this->send($this->event('checkout.session.completed', $this->paidSession($offer)))->assertNoContent();

        $this->assertSame('offered', $offer->refresh()->status);
    }
}
