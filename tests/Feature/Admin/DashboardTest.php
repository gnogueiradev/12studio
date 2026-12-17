<?php

namespace Tests\Feature\Admin;

use App\Models\Conversation;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStatusHistory;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_the_dashboard_ships_every_block(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/dashboard')
                ->has('today')
                ->has('storeOpen')
                ->has('todo')
                ->has('kpis')
                ->has('customers')
                ->has('statusCounts', 5)
                ->has('weeklySales', 12)
                ->has('recentOrders')
                ->has('production')
                ->has('alerts'));
    }

    /**
     * Hoje e este mes contam-se em Lisboa: no verao, 23:30 UTC ja e o dia
     * seguinte. A equipa nunca conta.
     */
    public function test_the_customers_card_counts_new_records_in_lisbon_time(): void
    {
        // 15 de julho, 12:00 UTC (13:00 em Lisboa).
        $this->travelTo(CarbonImmutable::parse('2026-07-15 12:00:00', 'UTC'));

        // 00:30 de 15 em Lisboa: hoje.
        User::factory()->create(['created_at' => '2026-07-14 23:30:00']);
        // 23:30 de 14 em Lisboa: este mes, nao hoje.
        User::factory()->unverified()->create(['created_at' => '2026-07-14 22:30:00']);
        // 00:30 de 1 de julho em Lisboa: este mes.
        User::factory()->create(['created_at' => '2026-06-30 23:30:00']);
        // 23:30 de 30 de junho em Lisboa: so no total.
        User::factory()->create(['created_at' => '2026-06-30 22:30:00']);
        // A equipa (o admin do setUp incluido) fica de fora.
        User::factory()->production()->create(['created_at' => '2026-07-15 10:00:00']);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers', ['today' => 1, 'month' => 3, 'total' => 4]));
    }

    /**
     * O KPI de receita e o eixo FINANCEIRO da encomenda: sai de
     * `payment_status`, nao de `status`. Sem isto uma encomenda enviada mas
     * nunca paga entrava na receita.
     */
    public function test_revenue_counts_only_paid_orders_inside_the_window(): void
    {
        Order::factory()->paid()->create(['total_cents' => 5000]);
        Order::factory()->paid()->create(['total_cents' => 3000]);

        // Paga, mas fora da janela de 30 dias.
        Order::factory()->paid()->create([
            'total_cents' => 9900,
            'paid_at' => now()->subDays(40),
        ]);

        // Ja enviada e por pagar: conta para o pipeline, nao para a receita.
        Order::factory()->create([
            'status' => 'shipped',
            'payment_status' => 'pending',
            'total_cents' => 7700,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.revenue30Cents', 8000)
                ->where('kpis.paidOrders30', 2)
                ->where('kpis.avgOrderCents', 4000));
    }

    public function test_cancelled_sales_leave_the_revenue_and_partial_refunds_stay(): void
    {
        Order::factory()->paid()->create(['total_cents' => 5000]);
        // Pagas e depois canceladas ou reembolsadas: o payment_status ficou.
        Order::factory()->paid()->create(['total_cents' => 4000, 'status' => 'cancelled']);
        Order::factory()->paid()->create(['total_cents' => 3000, 'status' => 'refunded']);
        // Um desconto devolvido depois: a venda continua a existir.
        Order::factory()->paid()->create(['total_cents' => 2000, 'payment_status' => 'partially_refunded']);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.revenue30Cents', 7000)
                ->where('kpis.paidOrders30', 2)
                ->where('kpis.revenueYearCents', 7000)
                ->where('kpis.revenueMonthCents', 7000)
                ->where('weeklySales', fn ($weeks): bool => collect($weeks)->sum('cents') === 7000));
    }

    /**
     * A faturacao do ano e o ano civil ate hoje: apanha o que ja saiu da
     * janela de 30 dias, mas nao o que foi pago no ano anterior.
     */
    public function test_year_revenue_counts_paid_orders_since_january_first(): void
    {
        $this->travelTo(now()->setDate(2026, 9, 15));

        Order::factory()->paid()->create(['total_cents' => 5000]);
        Order::factory()->paid()->create([
            'total_cents' => 3000,
            'paid_at' => now()->setDate(2026, 1, 1)->startOfDay(),
        ]);

        // Paga na vespera de ano novo: fica no ano anterior.
        Order::factory()->paid()->create([
            'total_cents' => 9900,
            'paid_at' => now()->setDate(2025, 12, 31)->endOfDay(),
        ]);

        // Por pagar: nao e faturacao.
        Order::factory()->create([
            'status' => 'shipped',
            'payment_status' => 'pending',
            'total_cents' => 7700,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.year', 2026)
                ->where('kpis.revenueYearCents', 8000)
                ->where('kpis.paidOrdersYear', 2));
    }

    /**
     * A faturacao do mes e o mes civil ate hoje: nao apanha o ultimo dia do
     * mes anterior, mesmo estando dentro da janela de 30 dias.
     */
    public function test_month_revenue_counts_paid_orders_since_the_first_of_the_month(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11));

        Order::factory()->paid()->create(['total_cents' => 5000]);
        Order::factory()->paid()->create([
            'total_cents' => 3000,
            'paid_at' => now()->setDate(2026, 11, 1)->startOfDay(),
        ]);

        // Paga no ultimo dia de outubro: fica no mes anterior.
        Order::factory()->paid()->create([
            'total_cents' => 9900,
            'paid_at' => now()->setDate(2026, 10, 31)->endOfDay(),
        ]);

        // Por pagar: nao e faturacao.
        Order::factory()->create([
            'status' => 'shipped',
            'payment_status' => 'pending',
            'total_cents' => 7700,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.month', 'novembro')
                ->where('kpis.revenueMonthCents', 8000)
                ->where('kpis.paidOrdersMonth', 2));
    }

    public function test_the_month_and_year_start_at_midnight_in_lisbon(): void
    {
        // 1 de julho as 12:00 UTC (13:00 em Lisboa, UTC+1 no verao).
        $this->travelTo(CarbonImmutable::parse('2026-07-01 12:00', 'UTC'));

        // 30/06 as 23:30 UTC ja e 1 de julho as 00:30 em Lisboa: conta no mes.
        Order::factory()->paid()->create([
            'total_cents' => 3000,
            'paid_at' => CarbonImmutable::parse('2026-06-30 23:30', 'UTC'),
        ]);

        // 30/06 as 22:30 UTC e 23:30 de 30 de junho em Lisboa: mes anterior.
        Order::factory()->paid()->create([
            'total_cents' => 9900,
            'paid_at' => CarbonImmutable::parse('2026-06-30 22:30', 'UTC'),
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.month', 'julho')
                ->where('kpis.revenueMonthCents', 3000)
                ->where('kpis.paidOrdersMonth', 1));
    }

    public function test_the_revenue_delta_is_null_without_a_previous_window(): void
    {
        Order::factory()->paid()->create(['total_cents' => 5000]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.revenueDeltaPercent', null));
    }

    public function test_the_revenue_delta_compares_the_two_windows(): void
    {
        Order::factory()->paid()->create(['total_cents' => 12000]);
        Order::factory()->paid()->create([
            'total_cents' => 10000,
            'paid_at' => now()->subDays(45),
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.revenueDeltaPercent', 20));
    }

    /**
     * Um estado sem encomendas tem de vir a zero e nao desaparecer: as barras
     * saltavam de sitio entre visitas.
     */
    public function test_status_counts_cover_the_whole_open_pipeline(): void
    {
        Order::factory()->count(2)->create(['status' => 'pending_payment']);
        Order::factory()->create(['status' => 'in_production']);
        // Terminais: ficam de fora da distribuicao.
        Order::factory()->create(['status' => 'delivered']);
        Order::factory()->create(['status' => 'cancelled']);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('statusCounts', 5)
                ->where('statusCounts.0.status', 'pending_payment')
                ->where('statusCounts.0.count', 2)
                ->where('statusCounts.2.status', 'in_production')
                ->where('statusCounts.2.count', 1)
                ->where('statusCounts.4.status', 'shipped')
                ->where('statusCounts.4.count', 0));
    }

    public function test_low_stock_counts_available_stock_against_the_threshold(): void
    {
        $product = Product::factory()->create(['name' => 'Vaso ondulado']);

        // 10 - 8 = 2 disponiveis, limite 3 → em falta.
        Variant::factory()->for($product)->create([
            'stock' => 10,
            'reserved_stock' => 8,
            'low_stock_threshold' => 3,
        ]);

        // 10 disponiveis, limite 3 → folgado.
        Variant::factory()->create([
            'stock' => 10,
            'reserved_stock' => 0,
            'low_stock_threshold' => 3,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.lowStockCount', 1)
                ->where('kpis.lowStockNames', ['Vaso ondulado']));
    }

    public function test_low_stock_ignores_variants_that_are_not_on_sale(): void
    {
        Variant::factory()->create([
            'active' => false,
            'stock' => 0,
            'low_stock_threshold' => 3,
        ]);

        Variant::factory()
            ->for(Product::factory()->create(['status' => 'draft']))
            ->create(['stock' => 0, 'low_stock_threshold' => 3]);

        // Feitas por encomenda ou personalizadas: vivem a 0, nao ha o que repor.
        foreach (['made_to_order', 'custom'] as $mode) {
            Variant::factory()
                ->for(Product::factory()->create(['fulfillment_mode' => $mode]))
                ->create(['stock' => 0, 'low_stock_threshold' => 3]);
        }

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->where('kpis.lowStockCount', 0));
    }

    public function test_hand_deliveries_to_arrange_are_counted(): void
    {
        // Em mao, paga, por entregar: a unica que conta.
        Order::factory()->paid()->create(['delivery_method' => 'hand', 'contact_preference' => 'phone']);
        Order::factory()->paid()->create(['delivery_method' => 'hand', 'status' => 'delivered']);
        Order::factory()->paid()->create(['delivery_method' => 'hand', 'status' => 'cancelled']);
        // Em mao mas por pagar, e uma de correio paga.
        Order::factory()->create(['delivery_method' => 'hand', 'payment_status' => 'pending', 'status' => 'pending_payment']);
        Order::factory()->paid()->create(['delivery_method' => 'post']);
        Order::factory()->create(['status' => 'ready_to_ship']);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('todo.handToArrange', 1)
                // Os contadores de antes nao mudam.
                ->where('todo.toStart', 2)
                ->where('todo.toShip', 1));
    }

    /**
     * "Para tratar hoje" conta trabalho por fazer: pagas por comecar e
     * prontas a enviar. O resto do pipeline (por pagar, em producao,
     * enviadas) nao e trabalho para hoje e fica de fora.
     */
    public function test_today_tasks_count_orders_to_start_and_to_ship(): void
    {
        Order::factory()->count(2)->create(['status' => 'paid']);
        Order::factory()->create(['status' => 'ready_to_ship']);
        Order::factory()->create(['status' => 'pending_payment']);
        Order::factory()->create(['status' => 'in_production']);
        Order::factory()->create(['status' => 'shipped']);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('todo.toStart', 2)
                ->where('todo.toShip', 1));
    }

    /**
     * O mesmo criterio do contador da barra lateral: abertas e com mensagem
     * nova desde a ultima leitura. Lidas e fechadas nao contam.
     */
    public function test_today_tasks_count_unread_conversations_like_the_sidebar(): void
    {
        $conversation = fn (array $data): Conversation => Conversation::query()->create(array_merge([
            'type' => 'contact',
            'status' => 'open',
            'name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'locale' => 'pt',
            'subject' => 'Vasos maiores',
            'last_message_at' => now(),
        ], $data));

        $conversation(['admin_read_at' => null]);
        $conversation(['admin_read_at' => now()->subHour()]);
        // Lida depois da ultima mensagem.
        $conversation(['admin_read_at' => now()->addMinute()]);
        // Fechada: ja nao e trabalho, mesmo sem leitura.
        $conversation(['status' => 'closed', 'admin_read_at' => null]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('todo.unreadConversations', 2)
                ->where('inbox.unread', 2));
    }

    /**
     * O stock baixo tem caixa propria no "Para tratar hoje": na tira de
     * alertas aparecia em duplicado.
     */
    public function test_low_stock_no_longer_raises_an_alert(): void
    {
        Variant::factory()->create([
            'stock' => 0,
            'reserved_stock' => 0,
            'low_stock_threshold' => 3,
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.lowStockCount', 1)
                ->has('alerts', 0));
    }

    public function test_the_alert_strip_stays_empty_on_a_clean_shop(): void
    {
        Order::factory()->paid()->create();

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page->has('alerts', 0));
    }

    public function test_an_order_stuck_in_production_raises_an_alert(): void
    {
        $order = Order::factory()->create([
            'status' => 'in_production',
            'created_at' => now()->subDays(5),
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('alerts', 1)
                ->where('alerts.0.label', "#{$order->order_number} está há 5 dias em produção")
                ->where('alerts.0.href', "/admin/encomendas/{$order->id}"));
    }

    public function test_the_production_alert_counts_from_when_production_started(): void
    {
        // Criada ha 5 dias (Multibanco), paga e em producao so hoje: nada.
        $today = Order::factory()->create(['status' => 'in_production', 'created_at' => now()->subDays(5), 'paid_at' => now()]);
        OrderStatusHistory::query()->create(['order_id' => $today->id, 'from_status' => 'paid', 'to_status' => 'in_production']);
        // Criada ha 10 dias, em producao ha 4.
        $late = Order::factory()->create(['status' => 'in_production', 'created_at' => now()->subDays(10), 'paid_at' => now()->subDays(9)]);
        $history = OrderStatusHistory::query()->create(['order_id' => $late->id, 'from_status' => 'paid', 'to_status' => 'in_production']);
        $history->forceFill(['created_at' => now()->subDays(4)])->save();

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('alerts', 1)
                ->where('alerts.0.label', "#{$late->order_number} está há 4 dias em produção"));
    }

    public function test_a_stock_issue_raises_an_alert(): void
    {
        Order::factory()->create(['stock_issue' => true]);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('alerts', 1)
                ->where('alerts.0.label', '1 encomenda com problema de stock'));
    }

    public function test_the_production_block_shows_what_is_printing(): void
    {
        $order = Order::factory()->create(['status' => 'in_production']);

        OrderItem::factory()->for($order)->create([
            'product_name' => 'Candeeiro espiral',
            'production_status' => 'printing',
        ]);
        OrderItem::factory()->for($order)->create(['production_status' => 'awaiting_production']);

        // Encomenda morta: nem o item a imprimir nem o da fila contam.
        $cancelled = Order::factory()->create(['status' => 'cancelled']);
        OrderItem::factory()->for($cancelled)->create(['production_status' => 'printing']);

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('production.printing', 1)
                ->where('production.printing.0.productName', 'Candeeiro espiral')
                ->where('production.printing.0.orderNumber', $order->order_number)
                ->where('production.queued', 1));
    }

    /**
     * A encomenda mais recente e a primeira linha, e o resumo poupa um clique
     * para perceber do que se trata.
     */
    public function test_recent_orders_are_newest_first_with_an_item_summary(): void
    {
        $older = Order::factory()->create(['created_at' => now()->subDay()]);
        OrderItem::factory()->for($older)->create();

        $newest = Order::factory()->create();
        OrderItem::factory()->for($newest)->create([
            'product_name' => 'Vaso ondulado',
            'qty' => 2,
        ]);
        OrderItem::factory()->for($newest)->create();

        $this->actingAs($this->admin)
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('recentOrders', 2)
                ->where('recentOrders.0.orderNumber', $newest->order_number)
                ->where('recentOrders.0.summary', 'Vaso ondulado · 2 un. +1'));
    }

    public function test_non_admins_cannot_open_the_dashboard(): void
    {
        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.dashboard'))
            ->assertForbidden();
    }
}
