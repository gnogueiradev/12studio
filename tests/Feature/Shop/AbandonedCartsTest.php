<?php

namespace Tests\Feature\Shop;

use App\Automations\AbandonedCartAutomation;
use App\Automations\AbandonedPaymentAutomation;
use App\Models\Automation as AutomationState;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Shop\AbandonedCarts;
use App\Shop\CartEmail;
use App\Shop\CartQuoter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A regra dos carrinhos abandonados: o que conta como abandono, o que ainda
 * decorre e o que a pessoa acabou por comprar.
 */
class AbandonedCartsTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-15 12:00:00');
        $this->travelTo($this->now);
    }

    /** @param array<string, mixed> $attributes */
    private function checkout(string $email, array $attributes = []): Checkout
    {
        return Checkout::factory()->create(array_merge([
            'customer' => ['name' => 'Ana Sousa', 'email' => $email, 'phone' => '910000000', 'nif' => null],
            'created_at' => $this->now->subDays(2),
            'expires_at' => $this->now->subDay(),
        ], $attributes));
    }

    private function cartFor(User $user, int $priceCents = 1500, int $idleMinutes = 120): Cart
    {
        $cart = Cart::factory()->create(['user_id' => $user->id]);
        CartItem::factory()->for($cart)->for(
            Variant::factory()->for(Product::factory()->create())->create(['price_cents' => $priceCents]),
        )->create(['qty' => 1]);

        $cart->forceFill(['updated_at' => $this->now->subMinutes($idleMinutes)])->saveQuietly();

        return $cart;
    }

    private function order(string $email, CarbonImmutable $at, string $kind = 'paid', ?int $userId = null): Order
    {
        $factory = Order::factory();
        $factory = $kind === 'paid' ? $factory->paid() : $factory;

        return $factory->create(['email' => $email, 'user_id' => $userId, 'created_at' => $at]);
    }

    /** @return list<string> */
    private function emails(string $tab, int $days = 30): array
    {
        return AbandonedCarts::rows($tab, $days, $this->now)->map(fn ($row) => $row->email)->all();
    }

    public function test_an_expired_open_checkout_is_abandoned_with_its_snapshot_lines(): void
    {
        $checkout = $this->checkout('ana@x.pt', ['promo_code' => 'BEMVINDO', 'multibanco' => true, 'total_cents' => 1950]);

        $rows = AbandonedCarts::rows('abandoned', 30, $this->now);

        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('checkout', $row->source);
        $this->assertSame($checkout->id, $row->id);
        $this->assertSame('ana@x.pt', $row->email);
        $this->assertSame('Ana Sousa', $row->name);
        $this->assertSame([['name' => 'Vaso', 'variant' => null, 'qty' => 1, 'lineCents' => 1500]], $row->lines);
        $this->assertSame(1950, $row->valueCents);
        $this->assertFalse($row->valueIsToday);
        $this->assertSame('BEMVINDO', $row->promoCode);
        $this->assertTrue($row->multibanco);
        $this->assertFalse($row->paymentFailed);
        $this->assertNull($row->recovery);
        $this->assertTrue($row->expiresAt->equalTo($this->now->subDay()));
        $this->assertSame([], AbandonedCarts::rows('running', 30, $this->now)->all());
    }

    public function test_a_checkout_still_inside_its_session_is_running_not_abandoned(): void
    {
        $this->checkout('ana@x.pt', ['created_at' => $this->now->subMinutes(10), 'expires_at' => $this->now->addMinutes(20)]);

        $this->assertSame([], $this->emails('abandoned'));
        $this->assertSame(['ana@x.pt'], $this->emails('running'));
    }

    public function test_a_replaced_checkout_and_a_paid_one_never_show(): void
    {
        // "Pagar" duas vezes e pagar à segunda: o primeiro fica `expired`, o segundo ganha encomenda.
        $order = $this->order('ana@x.pt', $this->now->subDay());
        $this->checkout('ana@x.pt', ['status' => 'expired']);
        $this->checkout('ana@x.pt', ['status' => 'completed', 'order_id' => $order->id, 'customer' => null]);
        // Um sem dados de cliente nunca mostra.
        $this->checkout('rui@x.pt', ['customer' => null]);

        foreach (AbandonedCarts::TABS as $tab) {
            $this->assertSame([], AbandonedCarts::rows($tab, 30, $this->now)->all(), $tab);
        }
    }

    public function test_only_the_latest_checkout_per_email_counts(): void
    {
        $this->checkout('Ana@x.pt', ['created_at' => $this->now->subDays(3)]);
        $latest = $this->checkout('ana@x.pt', ['created_at' => $this->now->subDay()]);

        $rows = AbandonedCarts::rows('abandoned', 30, $this->now);

        $this->assertCount(1, $rows);
        $this->assertSame($latest->id, $rows->first()->id);
    }

    public function test_staff_checkouts_and_carts_never_count(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'Dono@x.pt']);
        $this->checkout('dono@x.pt ');
        $this->cartFor($admin);

        $this->assertSame([], $this->emails('abandoned'));
    }

    public function test_the_period_limits_how_far_back_it_looks(): void
    {
        $this->checkout('ana@x.pt', ['created_at' => $this->now->subDays(10)]);

        $this->assertSame([], $this->emails('abandoned', 7));
        $this->assertSame(['ana@x.pt'], $this->emails('abandoned', 30));
    }

    public function test_a_cart_of_a_signed_in_customer_idle_for_an_hour_is_abandoned_with_todays_value(): void
    {
        $user = User::factory()->create(['email' => 'Rui@x.pt']);
        $cart = $this->cartFor($user, 1800);
        $young = User::factory()->create();
        $this->cartFor($young, 1000, 30);

        $rows = AbandonedCarts::rows('abandoned', 30, $this->now);

        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('cart', $row->source);
        $this->assertSame($cart->id, $row->id);
        $this->assertSame($user->id, $row->userId);
        $this->assertSame('rui@x.pt', $row->email);
        $this->assertTrue($row->valueIsToday);
        $this->assertSame(app(CartQuoter::class)->quote($cart, 'rui@x.pt')->totalCents, $row->valueCents);
        $this->assertCount(1, $row->lines);
        $this->assertSame(1800, $row->lines[0]['lineCents']);
        $this->assertTrue($row->startedAt->equalTo($this->now->subMinutes(120)));
    }

    public function test_only_the_latest_cart_of_each_customer_counts(): void
    {
        $user = User::factory()->create();
        $this->cartFor($user, 1000, 300);
        $newer = $this->cartFor($user, 1000, 120);

        $rows = AbandonedCarts::rows('abandoned', 30, $this->now);

        $this->assertCount(1, $rows);
        $this->assertSame($newer->id, $rows->first()->id);
    }

    public function test_a_cart_that_became_a_checkout_shows_only_as_the_checkout(): void
    {
        // O checkout ligado nao e candidato (substituido) e nao tem o email do dono:
        // so a regra "checkout deste carrinho depois da ultima mudanca" tira o carrinho.
        $user = User::factory()->create(['email' => 'rui@x.pt']);
        $cart = $this->cartFor($user);
        $this->checkout('outro@x.pt', ['cart_id' => $cart->id, 'status' => 'expired', 'created_at' => $this->now->subMinutes(100)]);

        $this->assertSame([], AbandonedCarts::rows('abandoned', 30, $this->now)->all());

        // Um checkout candidato do mesmo dono tira o carrinho, e fica so o checkout.
        $other = User::factory()->create(['email' => 'eva@x.pt']);
        $this->cartFor($other);
        $this->checkout('eva@x.pt', ['user_id' => $other->id]);

        $this->assertSame(['checkout'], AbandonedCarts::rows('abandoned', 30, $this->now)->pluck('source')->all());
    }

    public function test_an_open_checkout_followed_by_a_paid_one_from_another_cart_is_recovered(): void
    {
        $first = $this->checkout('ana@x.pt', ['cart_id' => Cart::factory()->create()->id, 'created_at' => $this->now->subDays(3)]);
        $order = $this->order('ana@x.pt', $this->now->subDays(2));
        $this->checkout('ana@x.pt', [
            'cart_id' => Cart::factory()->create()->id, 'status' => 'completed', 'order_id' => $order->id,
            'created_at' => $this->now->subDays(2), 'expires_at' => $this->now->subDays(2)->addHour(),
        ]);

        $this->assertSame([], $this->emails('abandoned'));
        $rows = AbandonedCarts::rows('recovered', 30, $this->now);
        $this->assertSame([$first->id], $rows->pluck('id')->all());
        $this->assertSame($order->id, $rows->first()->recovery['orderId']);
    }

    public function test_a_recovered_run_never_repeats_an_email_already_recovered_as_a_checkout(): void
    {
        $this->checkout('rui@x.pt', ['created_at' => $this->now->subDays(3)]);
        AutomationRun::factory()->create([
            'automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => 555,
            'email' => 'rui@x.pt', 'created_at' => $this->now->subDays(3),
        ]);
        $this->order('rui@x.pt', $this->now->subDay());

        $rows = AbandonedCarts::rows('recovered', 30, $this->now);

        $this->assertCount(1, $rows);
        $this->assertSame('checkout', $rows->first()->source);
    }

    public function test_recovered_runs_without_an_email_are_not_merged_into_one(): void
    {
        foreach ([1, 2] as $i) {
            $user = User::factory()->create(['email' => null]);
            $cart = Cart::factory()->create(['user_id' => $user->id]);
            AutomationRun::factory()->create([
                'automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => $cart->id,
                'email' => ' ', 'created_at' => $this->now->subDays(3),
            ]);
            Order::factory()->paid()->create(['email' => null, 'user_id' => $user->id, 'created_at' => $this->now->subDays($i)]);
        }

        $this->assertCount(2, AbandonedCarts::rows('recovered', 30, $this->now));
    }

    public function test_an_old_recovered_run_is_not_hidden_by_a_newer_run_without_purchase(): void
    {
        $old = AutomationRun::factory()->create([
            'automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => 1,
            'email' => 'rui@x.pt', 'created_at' => $this->now->subDays(10),
        ]);
        AutomationRun::factory()->create([
            'automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => 2,
            'email' => 'rui@x.pt', 'created_at' => $this->now->subDays(2),
        ]);
        $this->order('rui@x.pt', $this->now->subDays(8));

        $rows = AbandonedCarts::rows('recovered', 30, $this->now);

        $this->assertSame([$old->subject_id], $rows->pluck('id')->all());
    }

    public function test_the_reminder_switch_is_read_once_not_per_row(): void
    {
        foreach (['a', 'b', 'c', 'd', 'e'] as $i => $name) {
            $this->checkout($name.'@x.pt', ['created_at' => $this->now->subDays($i + 1)]);
        }

        $queries = 0;
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, '"automations"')) {
                $queries++;
            }
        });

        AbandonedCarts::rows('abandoned', 30, $this->now);

        $this->assertLessThanOrEqual(2, $queries);
    }

    public function test_recovered_by_a_paid_order_within_seven_days_and_not_after(): void
    {
        $this->checkout('ana@x.pt', ['created_at' => $this->now->subDays(10)]);
        $this->checkout('rui@x.pt', ['created_at' => $this->now->subDays(10)]);
        $this->order('ana@x.pt', $this->now->subDays(4));      // 6 dias depois
        $this->order('RUI@x.pt', $this->now->subDays(2));      // 8 dias depois
        // Uma encomenda cancelada não conta.
        $this->checkout('eva@x.pt', ['created_at' => $this->now->subDays(10)]);
        $cancelled = $this->order('eva@x.pt', $this->now->subDays(5));
        $cancelled->forceFill(['status' => 'cancelled'])->save();

        $recovered = AbandonedCarts::rows('recovered', 60, $this->now);

        $this->assertSame(['ana@x.pt'], $recovered->pluck('email')->all());
        $recovery = $recovered->first()->recovery;
        $this->assertFalse($recovery['pending']);
        $this->assertFalse($recovery['byEmail']);
        $this->assertSame(['rui@x.pt', 'eva@x.pt'], collect($this->emails('abandoned', 60))->sort()->reverse()->values()->all());
    }

    public function test_a_multibanco_order_waiting_for_payment_counts_as_recovered_pending(): void
    {
        $this->checkout('ana@x.pt');
        $order = $this->order('ana@x.pt', $this->now->subDay(), 'pending');

        $row = AbandonedCarts::rows('recovered', 30, $this->now)->first();

        $this->assertNotNull($row);
        $this->assertTrue($row->recovery['pending']);
        $this->assertSame($order->id, $row->recovery['orderId']);
        $this->assertSame($order->order_number, $row->recovery['orderNumber']);
        $this->assertSame($order->total_cents, $row->recovery['totalCents']);
        $this->assertSame([], $this->emails('abandoned'));
    }

    public function test_an_order_of_the_same_user_without_email_match_recovers(): void
    {
        $user = User::factory()->create(['email' => 'rui@x.pt']);
        $this->cartFor($user);
        $this->order('outro@x.pt', $this->now->subMinutes(30), 'paid', $user->id);

        $row = AbandonedCarts::rows('recovered', 30, $this->now)->first();

        $this->assertNotNull($row);
        $this->assertSame([], $row->lines);
    }

    public function test_recovery_by_email_is_flagged_when_the_order_is_attributed_to_the_run(): void
    {
        $checkout = $this->checkout('ana@x.pt');
        $run = AutomationRun::factory()->create([
            'automation' => AbandonedPaymentAutomation::KEY, 'subject_type' => 'checkout', 'subject_id' => $checkout->id, 'email' => 'ana@x.pt',
        ]);
        $other = AutomationRun::factory()->create(['automation' => AbandonedPaymentAutomation::KEY, 'subject_type' => 'checkout', 'subject_id' => 999]);
        $order = $this->order('ana@x.pt', $this->now->subHours(5));
        $order->forceFill(['attribution_source_type' => 'automation', 'attribution_source_id' => $run->id])->save();

        $this->assertTrue(AbandonedCarts::rows('recovered', 30, $this->now)->first()->recovery['byEmail']);

        $order->forceFill(['attribution_source_id' => $other->id])->save();

        $this->assertFalse(AbandonedCarts::rows('recovered', 30, $this->now)->first()->recovery['byEmail']);
    }

    public function test_a_cart_reminded_and_then_bought_shows_in_recovered_without_lines(): void
    {
        $user = User::factory()->create(['email' => 'rui@x.pt', 'name' => 'Rui Costa']);
        // O carrinho já foi esvaziado pela compra: só a corrida fica.
        $cart = Cart::factory()->create(['user_id' => $user->id]);
        $run = AutomationRun::factory()->create([
            'automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => $cart->id,
            'email' => 'rui@x.pt', 'created_at' => $this->now->subDays(2),
        ]);
        OutboundEmail::factory()->create([
            'automation_run_id' => $run->id, 'status' => OutboundEmail::STATUS_SENT, 'sent_at' => $this->now->subDays(2),
        ]);
        $this->order('Rui@x.pt', $this->now->subDay());
        // Quem não comprou não entra.
        AutomationRun::factory()->create([
            'automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => 777,
            'email' => 'eva@x.pt', 'created_at' => $this->now->subDays(2),
        ]);

        $rows = AbandonedCarts::rows('recovered', 30, $this->now);

        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('cart', $row->source);
        $this->assertSame('rui@x.pt', $row->email);
        $this->assertSame('Rui Costa', $row->name);
        $this->assertSame([], $row->lines);
        $this->assertNull($row->valueCents);
        $this->assertSame('sent', $row->reminder['status']);
        $this->assertNotNull($row->recovery);
    }

    public function test_reminder_states_sent_skipped_none_and_off(): void
    {
        AutomationState::query()->create(['key' => AbandonedPaymentAutomation::KEY, 'enabled_at' => $this->now]);

        $sent = $this->checkout('a@x.pt', ['created_at' => $this->now->subDays(1)]);
        $queued = $this->checkout('b@x.pt', ['created_at' => $this->now->subDays(2)]);
        $skipped = $this->checkout('c@x.pt', ['created_at' => $this->now->subDays(3)]);
        $runless = $this->checkout('d@x.pt', ['created_at' => $this->now->subDays(4)]);
        $noEmail = $this->checkout('e@x.pt', ['created_at' => $this->now->subDays(5)]);

        $run = fn (Checkout $checkout, array $extra = []) => AutomationRun::factory()->create($extra + [
            'automation' => AbandonedPaymentAutomation::KEY, 'subject_type' => 'checkout', 'subject_id' => $checkout->id,
        ]);

        OutboundEmail::factory()->create(['automation_run_id' => $run($sent)->id, 'status' => OutboundEmail::STATUS_SENT, 'sent_at' => $this->now->subHours(3)]);
        OutboundEmail::factory()->create(['automation_run_id' => $run($queued)->id, 'status' => OutboundEmail::STATUS_QUEUED, 'next_attempt_at' => $this->now->addHour()]);
        OutboundEmail::factory()->create(['automation_run_id' => $run($skipped)->id, 'status' => OutboundEmail::STATUS_SKIPPED, 'skip_reason' => 'daily_limit']);
        $run($noEmail, ['skip_reason' => 'no_base']);

        $byEmail = AbandonedCarts::rows('abandoned', 30, $this->now)->keyBy('email');

        $this->assertSame('sent', $byEmail['a@x.pt']->reminder['status']);
        $this->assertTrue($byEmail['a@x.pt']->reminder['at']->equalTo($this->now->subHours(3)));
        $this->assertSame('queued', $byEmail['b@x.pt']->reminder['status']);
        $this->assertTrue($byEmail['b@x.pt']->reminder['at']->equalTo($this->now->addHour()));
        $this->assertSame(['status' => 'skipped', 'at' => null, 'reason' => 'daily_limit'], $byEmail['c@x.pt']->reminder);
        $this->assertSame('none', $byEmail['d@x.pt']->reminder['status']);
        $this->assertSame(['status' => 'skipped', 'at' => null, 'reason' => 'no_base'], $byEmail['e@x.pt']->reminder);

        // Sem a automação ligada (a de carrinhos nunca foi), diz "off".
        $user = User::factory()->create();
        $this->cartFor($user);
        $cartRow = AbandonedCarts::rows('abandoned', 30, $this->now)->firstWhere('source', 'cart');
        $this->assertSame('off', $cartRow->reminder['status']);
    }

    public function test_summary_counts_and_values_and_anonymous_carts(): void
    {
        $this->checkout('a@x.pt', ['total_cents' => 2000]);
        $this->checkout('b@x.pt', ['total_cents' => 3000, 'created_at' => $this->now->subDays(3)]);
        $this->checkout('c@x.pt', ['total_cents' => 5000, 'created_at' => $this->now->subDays(4)]);
        $this->order('c@x.pt', $this->now->subDays(3), 'paid')->forceFill(['total_cents' => 4200])->save();
        // A decorrer: fora das contas.
        $this->checkout('d@x.pt', ['created_at' => $this->now->subMinutes(5), 'expires_at' => $this->now->addMinutes(25)]);

        $anonymous = Cart::factory()->create();
        CartItem::factory()->for($anonymous)->create();
        $anonymous->forceFill(['updated_at' => $this->now->subHours(3)])->saveQuietly();
        $fresh = Cart::factory()->create();
        CartItem::factory()->for($fresh)->create();
        $old = Cart::factory()->create();
        CartItem::factory()->for($old)->create();
        $old->forceFill(['updated_at' => $this->now->subDays(40)])->saveQuietly();

        $summary = AbandonedCarts::summary(30, $this->now);
        $anonymousCents = app(CartQuoter::class)->quote($anonymous->fresh(), null)->totalCents;

        // O visitante sem conta conta como linha (e o valor dele com ela).
        $this->assertSame([
            'abandonedCount' => 3,
            'abandonedCents' => 5000 + $anonymousCents,
            'recoveredCount' => 1,
            'recoveredCents' => 4200,
            'anonymousCount' => 1,
        ], $summary);
    }

    public function test_carts_of_visitors_without_an_account_show_as_rows_that_cannot_be_reminded(): void
    {
        $visitor = Cart::factory()->create();
        CartItem::factory()->for($visitor)->create();
        $visitor->forceFill(['updated_at' => $this->now->subMinutes(150)])->saveQuietly();

        // Ainda a mexer (menos de uma hora) e vazio: nao entram.
        $fresh = Cart::factory()->create();
        CartItem::factory()->for($fresh)->create();
        $fresh->forceFill(['updated_at' => $this->now->subMinutes(20)])->saveQuietly();
        Cart::factory()->create()->forceFill(['updated_at' => $this->now->subHours(2)])->saveQuietly();

        // Passou a checkout depois da ultima mudanca: conta o checkout, nao o carrinho.
        $paying = Cart::factory()->create();
        CartItem::factory()->for($paying)->create();
        $paying->forceFill(['updated_at' => $this->now->subHours(3)])->saveQuietly();
        $this->checkout('ana@x.pt', ['cart_id' => $paying->id, 'created_at' => $this->now->subHours(2)]);

        $rows = AbandonedCarts::rows('abandoned', 30, $this->now);

        $this->assertSame([['checkout', 'ana@x.pt'], ['cart', null]], $rows->map(fn ($row) => [$row->source, $row->email])->all());
        $row = $rows->firstWhere('source', 'cart');
        $this->assertSame($visitor->id, $row->id);
        $this->assertNull($row->userId);
        $this->assertNull($row->name);
        $this->assertSame('unreachable', $row->reminder['status']);
        $this->assertCount(1, $row->lines);
        $this->assertNotNull($row->valueCents);
    }

    public function test_carts_changed_in_the_last_hour_are_running_live_and_then_abandoned(): void
    {
        $user = User::factory()->create(['email' => 'rui@x.pt']);
        $live = $this->cartFor($user, 1500, 10);
        $visitor = Cart::factory()->create();
        CartItem::factory()->for($visitor)->create();
        $visitor->forceFill(['updated_at' => $this->now->subMinutes(5)])->saveQuietly();

        $running = AbandonedCarts::rows('running', 30, $this->now);

        // Os dois ao vivo, com o que levam agora; nenhum nos abandonados.
        $this->assertSame([[$visitor->id, null], [$live->id, 'rui@x.pt']], $running->map(fn ($row) => [$row->id, $row->email])->all());
        $this->assertSame(1500, $running->last()->lines[0]['lineCents']);
        $this->assertSame([], AbandonedCarts::rows('abandoned', 30, $this->now)->all());

        // Uma hora parados: passam a abandonados.
        $later = $this->now->addMinutes(61);
        $this->assertSame([], AbandonedCarts::rows('running', 30, $later)->all());
        $this->assertCount(2, AbandonedCarts::rows('abandoned', 30, $later));
    }

    /** Um carrinho de visitante parado ha 3 horas, com uma linha. */
    private function guestCart(?string $email = null): Cart
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->create();
        $cart->forceFill(['updated_at' => $this->now->subHours(3)])->saveQuietly();

        if ($email !== null) {
            app(CartEmail::class)->remember($cart, $email, true, 'pt');
            $cart->forceFill(['updated_at' => $this->now->subHours(3)])->saveQuietly();
        }

        return $cart;
    }

    public function test_carrinho_com_email_aparece_com_o_estado_do_consentimento(): void
    {
        $this->guestCart('com@x.pt');

        $refused = $this->guestCart();
        app(CartEmail::class)->refuse($refused, 'recusou@x.pt', 'pt');
        Cart::query()->whereKey($refused->id)->toBase()->update(['email' => 'recusou@x.pt', 'email_at' => $this->now]);

        $none = $this->guestCart();
        Cart::query()->whereKey($none->id)->toBase()->update(['email' => 'sem@x.pt', 'email_at' => $this->now]);

        $this->guestCart();

        $rows = AbandonedCarts::rows('abandoned', 30, $this->now);
        $consents = $rows->mapWithKeys(fn ($row) => [(string) $row->email => $row->consent])->all();

        $this->assertEquals(['com@x.pt' => 'granted', 'recusou@x.pt' => 'refused', 'sem@x.pt' => 'none', '' => null], $consents);

        $granted = $rows->firstWhere('email', 'com@x.pt');
        $this->assertSame('cart', $granted->source);
        $this->assertNull($granted->userId);
        // Com email, o lembrete ja nao e "sem email para avisar".
        $this->assertNotSame('unreachable', $granted->reminder['status']);
    }

    public function test_sem_email_conta_no_cartao_sem_email(): void
    {
        $this->guestCart();
        $this->guestCart('com@x.pt');

        $summary = AbandonedCarts::summary(30, $this->now);

        $this->assertSame(2, $summary['abandonedCount']);
        $this->assertSame(1, $summary['anonymousCount']);
    }
}
