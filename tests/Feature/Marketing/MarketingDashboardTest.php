<?php

namespace Tests\Feature\Marketing;

use App\Automations\AbandonedCartAutomation;
use App\Automations\Automations;
use App\Email\EmailFamily;
use App\Email\SendingRules;
use App\Email\Tracking\ClickTracking;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O painel de Marketing: este mes e o anterior, as campanhas agendadas, as
 * automacoes ligadas e o interruptor da medicao de cliques (so o dono).
 */
class MarketingDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Dezembro: Lisboa e UTC, e o mes anterior e novembro.
        $this->travelTo('2026-12-15 12:00:00');
    }

    private function confirmed(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    private function sentEmail(string $email, string $sentAt, string $family = EmailFamily::MARKETING, ?int $clicks = null, ?string $clickedAt = null): OutboundEmail
    {
        $outbound = OutboundEmail::factory()->create([
            'email' => $email,
            'family' => $family,
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => $sentAt,
        ]);

        if ($clicks !== null) {
            EmailLink::factory()->create([
                'outbound_email_id' => $outbound->id,
                'clicks' => $clicks,
                'first_clicked_at' => $clickedAt,
                'last_clicked_at' => $clickedAt,
            ]);
        }

        return $outbound;
    }

    private function attributedOrder(string $paidAt, int $totalCents): Order
    {
        $order = Order::factory()->paid()->channel('website')->create([
            'total_cents' => $totalCents,
            'subtotal_cents' => $totalCents,
            'shipping_cents' => 0,
        ]);
        $order->forceFill([
            'attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'attribution_source_id' => 1,
            'paid_at' => $paidAt,
        ])->save();

        return $order;
    }

    public function test_the_dashboard_shows_this_and_last_month(): void
    {
        // Este mes (dezembro): 2 marketing e 1 cliente enviados, uma pessoa clicou.
        $this->sentEmail('a@example.com', '2026-12-03 10:00:00', EmailFamily::MARKETING, 2, '2026-12-03 11:00:00');
        $this->sentEmail('b@example.com', '2026-12-04 10:00:00', EmailFamily::MARKETING, 0);
        $this->sentEmail('c@example.com', '2026-12-05 10:00:00', EmailFamily::CUSTOMER);
        // Novembro: 1 marketing, com clique.
        $this->sentEmail('a@example.com', '2026-11-20 10:00:00', EmailFamily::MARKETING, 1, '2026-11-20 10:30:00');
        // Nao enviado: nao conta.
        OutboundEmail::factory()->create(['family' => EmailFamily::MARKETING, 'status' => OutboundEmail::STATUS_QUEUED, 'sent_at' => null]);

        $this->attributedOrder('2026-12-06 09:00:00', 3000);
        $this->attributedOrder('2026-11-10 09:00:00', 1500);

        NewsletterSubscription::factory()->count(2)->create(['confirmed_at' => '2026-12-02 08:00:00']);
        NewsletterSubscription::factory()->create(['confirmed_at' => '2026-11-12 08:00:00']);
        NewsletterSubscription::factory()->unsubscribed()->create(['confirmed_at' => '2026-10-01 08:00:00', 'unsubscribed_at' => '2026-12-09 08:00:00']);

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.marketing.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/marketing/painel')
                ->where('month.current.label', '2026-12')
                ->where('month.current.sent_by_family.marketing', 2)
                ->where('month.current.sent_by_family.customer', 1)
                ->where('month.current.clickers', 1)
                ->where('month.current.orders', 1)
                ->where('month.current.revenue_cents', 3000)
                ->where('month.current.new_subscriptions', 2)
                ->where('month.current.unsubscribes', 1)
                ->where('month.previous.label', '2026-11')
                ->where('month.previous.sent_by_family.marketing', 1)
                ->where('month.previous.clickers', 1)
                ->where('month.previous.orders', 1)
                ->where('month.previous.revenue_cents', 1500)
                ->where('month.previous.new_subscriptions', 1)
                ->where('month.previous.unsubscribes', 0)
                ->where('clickTracking', false)
                ->where('canToggle', false)
                ->has('scheduled', 0)
                ->has('automations', 0));
    }

    public function test_the_dashboard_lists_scheduled_campaigns_and_enabled_automations(): void
    {
        // 10:00 UTC em dezembro e 10:00 em Lisboa.
        $scheduled = Newsletter::factory()->create([
            'status' => Newsletter::STATUS_SCHEDULED,
            'subject' => 'Lançamento de Natal',
            'scheduled_at' => '2026-12-20 10:00:00',
        ]);
        Newsletter::factory()->create(['status' => Newsletter::STATUS_DRAFT]);

        $admin = User::factory()->admin()->create();
        app(Automations::class)->enable(AbandonedCartAutomation::KEY, $admin);

        $this->actingAs($admin)
            ->get(route('admin.marketing.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('scheduled', 1)
                ->where('scheduled.0.id', $scheduled->id)
                ->where('scheduled.0.subject', 'Lançamento de Natal')
                ->where('scheduled.0.scheduledAt', '2026-12-20 10:00')
                ->has('automations', 1)
                ->where('automations.0.key', AbandonedCartAutomation::KEY)
                ->has('automations.0.stats')
                ->has('automations.0.results.clickers'));
    }

    public function test_the_dashboard_shows_the_sending_rules(): void
    {
        $this->actingAs(User::factory()->owner()->create())
            ->get(route('admin.marketing.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('sendingRules.opens', 9)
                ->where('sendingRules.closes', 20)
                ->where('sendingRules.daily_cap', 1)
                ->where('sendingRules.limits.opens', [7, 12])
                ->where('sendingRules.limits.closes', [17, 22])
                ->where('sendingRules.limits.daily_cap', [1, 3]));
    }

    public function test_only_the_owner_can_change_the_sending_rules_and_it_asks_for_the_password(): void
    {
        $payload = ['opens' => 10, 'closes' => 18, 'daily_cap' => 2];
        $default = ['opens' => 9, 'closes' => 20, 'daily_cap' => 1];

        // Sem password confirmada ha instantes: vai confirmar primeiro.
        $this->actingAs(User::factory()->owner()->create())
            ->post(route('admin.marketing.rules'), $payload)
            ->assertRedirect(route('password.confirm'));
        $this->assertSame($default, (new SendingRules(new SettingService))->toArray());

        // Um admin que nao e o dono, mesmo com a password confirmada.
        $this->confirmed(User::factory()->admin()->create())
            ->post(route('admin.marketing.rules'), $payload)
            ->assertForbidden();
        $this->assertSame($default, (new SendingRules(new SettingService))->toArray());

        // O dono grava.
        $this->confirmed(User::factory()->owner()->create())
            ->post(route('admin.marketing.rules'), $payload)
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertSame($payload, (new SendingRules(new SettingService))->toArray());
    }

    public function test_sending_rules_outside_the_range_are_refused(): void
    {
        $this->confirmed(User::factory()->owner()->create())
            ->post(route('admin.marketing.rules'), ['opens' => 6, 'closes' => 23, 'daily_cap' => 4])
            ->assertSessionHasErrors(['opens', 'closes', 'daily_cap']);

        $this->assertSame(
            ['opens' => 9, 'closes' => 20, 'daily_cap' => 1],
            (new SendingRules(new SettingService))->toArray(),
        );
    }

    public function test_only_the_owner_can_switch_click_tracking_and_it_asks_for_the_password(): void
    {
        $tracking = app(ClickTracking::class);
        $this->assertFalse($tracking->enabled());

        // Sem password confirmada ha instantes: vai confirmar primeiro.
        $this->actingAs(User::factory()->owner()->create())
            ->post(route('admin.marketing.tracking'), ['enabled' => true])
            ->assertRedirect(route('password.confirm'));
        $this->assertFalse($tracking->enabled());

        // Um admin que nao e o dono, mesmo com a password confirmada.
        $this->confirmed(User::factory()->admin()->create())
            ->post(route('admin.marketing.tracking'), ['enabled' => true])
            ->assertForbidden();
        $this->assertFalse($tracking->enabled());

        // O dono liga...
        $owner = User::factory()->owner()->create();
        $this->confirmed($owner)
            ->post(route('admin.marketing.tracking'), ['enabled' => true])
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertTrue($tracking->enabled());

        $this->confirmed($owner)
            ->get(route('admin.marketing.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('clickTracking', true)
                ->where('canToggle', true));

        // ... e desliga.
        $this->confirmed($owner)
            ->post(route('admin.marketing.tracking'), ['enabled' => false])
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertFalse($tracking->enabled());

        // O valor tem de ser um booleano.
        $this->confirmed($owner)
            ->post(route('admin.marketing.tracking'), [])
            ->assertSessionHasErrors('enabled');
    }

    public function test_staff_sees_the_dashboard_without_the_switch(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.marketing.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('canToggle', false));

        // Producao e clientes nao a abrem.
        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.marketing.dashboard'))
            ->assertForbidden();
        $this->actingAs(User::factory()->create())
            ->get(route('admin.marketing.dashboard'))
            ->assertRedirect(route('login'));
    }

    public function test_the_dashboard_has_no_personal_data(): void
    {
        $this->sentEmail('ana.ferreira@exemplo.pt', '2026-12-03 10:00:00', EmailFamily::MARKETING, 3, '2026-12-03 11:00:00');
        NewsletterSubscription::factory()->create(['email' => 'rui.alves@exemplo.pt', 'confirmed_at' => '2026-12-04 08:00:00']);
        Newsletter::factory()->create(['status' => Newsletter::STATUS_SCHEDULED, 'scheduled_at' => '2026-12-20 10:00:00']);
        $this->attributedOrder('2026-12-06 09:00:00', 3000);

        $admin = User::factory()->owner()->create();
        app(Automations::class)->enable(AbandonedCartAutomation::KEY, $admin);

        $response = $this->confirmed($admin)->get(route('admin.marketing.dashboard'))->assertOk();
        $props = $response->viewData('page')['props'];
        // Os dados do utilizador autenticado e da partilha global ficam de fora:
        // o que e do painel nao leva nenhum endereco.
        $own = array_intersect_key($props, array_flip(['month', 'scheduled', 'automations', 'clickTracking', 'canToggle']));

        $this->assertStringNotContainsString('@', json_encode($own, JSON_THROW_ON_ERROR));
    }
}
