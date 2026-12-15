<?php

namespace Tests\Feature\Admin;

use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CustomerIndexTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_filters_narrow_the_list(): void
    {
        User::factory()->create(['name' => 'Ana Marques']);
        User::factory()->company()->create(['name' => 'Café Bonjardim']);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['customer_type' => 'empresa']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/index')
                ->has('customers.data', 1)
                ->where('customers.data.0.name', 'Café Bonjardim')
                ->where('customers.data.0.customerType', 'empresa'));
    }

    public function test_the_channel_filter_matches_any_order_in_that_channel(): void
    {
        $vinted = User::factory()->create(['name' => 'Rui Tavares']);
        Order::factory()->channel('vinted')->create(['user_id' => $vinted->id]);

        $website = User::factory()->create(['name' => 'Marta Nunes']);
        Order::factory()->channel('website')->create(['user_id' => $website->id]);

        // Sem encomendas nenhumas: nao aparece em nenhum canal.
        User::factory()->create(['name' => 'Sem compras']);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['sales_channel' => 'vinted']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('customers.data.0.name', 'Rui Tavares'));
    }

    public function test_the_stat_cards_summarise_the_whole_customer_base(): void
    {
        // Recorrente (2 encomendas pagas, 200,00 EUR no total) e novo este mes.
        $recurring = User::factory()->create();
        Order::factory()->paid()->count(2)->create([
            'user_id' => $recurring->id,
            'total_cents' => 10000,
        ]);

        // Uma so encomenda paga, de 40,00 EUR.
        $single = User::factory()->create();
        Order::factory()->paid()->create(['user_id' => $single->id, 'total_cents' => 4000]);

        // Sem nada pago: conta para o total, fica fora da media.
        User::factory()->create(['created_at' => now()->subMonths(3)]);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.total', 3)
                ->where('stats.recurring', 1)
                ->where('stats.newThisMonth', 2)
                // (20000 + 4000) / 2 — o cliente sem compras nao entra.
                ->where('stats.averagePaidCents', 12000));
    }

    public function test_the_stat_cards_ignore_the_filters(): void
    {
        User::factory()->count(2)->create();
        User::factory()->company()->create();

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['customer_type' => 'empresa']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('stats.total', 3));
    }

    public function test_the_list_is_paginated(): void
    {
        User::factory()->count(30)->create();

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 25)
                ->where('customers.total', 30));

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['page' => 2]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('customers.data', 5));
    }

    public function test_admins_never_show_up_in_the_customer_list(): void
    {
        User::factory()->admin()->create();
        User::factory()->create();

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('stats.total', 1));
    }

    public function test_the_numbers_count_only_valid_orders(): void
    {
        $customer = User::factory()->create();

        Order::factory()->paid()->create(['user_id' => $customer->id, 'total_cents' => 5000]);
        Order::factory()->create(['user_id' => $customer->id, 'total_cents' => 9900]);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('customers.data.0.ordersCount', 1)
                ->where('customers.data.0.totalCents', 5000));
    }

    public function test_subscribers_and_guest_buyers_are_listed_with_their_origin(): void
    {
        User::factory()->create(['name' => 'Ana Marques', 'email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        Order::factory()->paid()->create([
            'email' => 'marta@exemplo.pt',
            'customer_name' => 'Marta Lopes',
            'total_cents' => 2490,
            'status' => 'shipped',
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/index')
                ->has('customers.data', 3)
                ->where('customers.data.0.email', 'marta@exemplo.pt')
                ->where('customers.data.0.origin', 'bought')
                ->where('customers.data.0.name', 'Marta Lopes')
                ->where('customers.data.0.ordersCount', 1)
                ->where('customers.data.0.totalCents', 2490)
                ->where('customers.data.1.origin', 'account')
                ->where('customers.data.1.userId', fn ($id) => is_int($id))
                ->where('customers.data.2.email', 'rui@exemplo.pt')
                ->where('customers.data.2.origin', 'newsletter')
                ->where('customers.data.2.subscribed', true)
                ->where('customers.data.2.userId', null));
    }

    public function test_origin_chips_and_filters(): void
    {
        User::factory()->count(2)->create();
        NewsletterSubscription::factory()->count(3)->create();
        Order::factory()->paid()->create(['email' => 'marta@exemplo.pt', 'status' => 'shipped']);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['origem' => 'newsletter']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 3)
                ->where('filters.origem', 'newsletter')
                // As chips contam sem o filtro da propria origem.
                ->where('originCounts', ['account' => 2, 'record' => 0, 'bought' => 1, 'newsletter' => 3]));

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['origem' => 'com-conta']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('customers.data', 2));

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['origem' => 'comprou']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('customers.data.0.email', 'marta@exemplo.pt'));

        // Os outros filtros mexem nas chips.
        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['newsletter' => '1']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 3)
                ->where('originCounts', ['account' => 0, 'record' => 0, 'bought' => 0, 'newsletter' => 3]));
    }

    public function test_the_order_can_be_by_name(): void
    {
        User::factory()->create(['name' => 'Zita Costa', 'email' => 'zita@exemplo.pt']);
        User::factory()->create(['name' => 'Ana Marques', 'email' => 'ana@exemplo.pt']);
        Order::factory()->paid()->create(['user_id' => User::query()->where('email', 'zita@exemplo.pt')->value('id'), 'status' => 'shipped']);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index'))
            ->assertInertia(fn (Assert $page) => $page->where('customers.data.0.name', 'Zita Costa'));

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['ordem' => 'nome']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.ordem', 'nome')
                ->where('customers.data.0.name', 'Ana Marques'));
    }

    public function test_rows_carry_the_day_the_record_was_created(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'UTC'));

        // 00:30 de 1 de dezembro em Lisboa (inverno: UTC+0).
        User::factory()->create(['email' => 'nova@exemplo.pt', 'created_at' => '2026-12-01 00:30:00']);
        User::factory()->create(['email' => 'antiga@exemplo.pt', 'created_at' => '2025-03-09 10:00:00']);
        NewsletterSubscription::factory()->create(['email' => 'news@exemplo.pt']);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['ordem' => 'criacao']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.ordem', 'criacao')
                // A ficha mais nova primeiro; sem ficha no fim.
                ->where('customers.data.0.email', 'nova@exemplo.pt')
                ->where('customers.data.0.createdAt', '2026-12-01 00:30')
                ->where('customers.data.0.createdAtShort', '01 dez')
                ->where('customers.data.1.email', 'antiga@exemplo.pt')
                // Noutro ano, com o ano.
                ->where('customers.data.1.createdAtShort', '09 mar 2025')
                ->where('customers.data.2.email', 'news@exemplo.pt')
                ->where('customers.data.2.createdAt', null)
                ->where('customers.data.2.createdAtShort', null));
    }

    public function test_records_split_into_store_accounts_and_records_only(): void
    {
        User::factory()->create(['email' => 'conta@exemplo.pt']);
        User::factory()->unverified()->create(['email' => 'ficha@exemplo.pt']);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['origem' => 'so-ficha']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.origem', 'so-ficha')
                ->has('customers.data', 1)
                ->where('customers.data.0.email', 'ficha@exemplo.pt')
                ->where('customers.data.0.origin', 'record')
                ->where('originCounts.account', 1)
                ->where('originCounts.record', 1));

        // O `com-ficha` de antes ja nao filtra: ignora-se, como um valor invalido.
        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['origem' => 'com-ficha']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.origem', '')
                ->has('customers.data', 2));
    }

    public function test_bad_query_strings_are_ignored(): void
    {
        User::factory()->create(['email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);

        foreach ([
            '?origem=talvez',
            '?newsletter=talvez&base=2&suprimido[]=1',
            '?search[]=x&tag[]=y&ordem=lixo',
            '?customer_type=lixo&sales_channel[]=x&page=abc',
            '?page[]=1&editar=abc&outro=1',
            '?editar[]=1',
        ] as $query) {
            $this->actingAs($this->admin)
                ->get('/admin/clientes'.$query)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->has('customers.data', 2)
                    ->where('filters.origem', '')
                    ->where('filters.newsletter', '')
                    ->where('filters.base', '')
                    ->where('filters.suprimido', '')
                    ->where('filters.search', '')
                    ->where('filters.customer_type', '')
                    ->where('filters.sales_channel', '')
                    ->where('filters.tag', '')
                    ->where('filters.ordem', 'recente'));
        }
    }

    public function test_the_contact_flags_filter_the_list(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'rui@exemplo.pt']);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['newsletter' => '1']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('customers.data.0.email', 'ana@exemplo.pt')
                ->where('filters.newsletter', '1'));

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index', ['newsletter' => '0']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('customers.data', 1)
                ->where('customers.data.0.email', 'rui@exemplo.pt'));
    }

    public function test_hrefs_never_contain_the_email(): void
    {
        $customer = User::factory()->create(['email' => 'joaquim.ferreira@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui.mendes@exemplo.pt']);
        Order::factory()->paid()->create(['email' => 'marta+loja@exemplo.pt', 'status' => 'shipped']);

        $response = $this->actingAs($this->admin)->get(route('admin.clientes.index'))->assertOk();

        /** @var list<array{href: string, email: string, userId: int|null}> $rows */
        $rows = $response->viewData('page')['props']['customers']['data'];

        $this->assertCount(3, $rows);

        foreach ($rows as $row) {
            $local = strstr($row['email'], '@', true);

            $this->assertStringNotContainsString($local, $row['href']);
            $this->assertStringNotContainsString(urlencode($row['email']), $row['href']);
            $this->assertStringNotContainsString('@', rawurldecode($row['href']));

            if ($row['userId'] === null) {
                $this->assertStringStartsWith('/admin/clientes/contacto/', $row['href']);
            } else {
                $this->assertSame('/admin/clientes/'.$customer->id, $row['href']);
            }
        }
    }

    public function test_staff_never_show_up_even_when_subscribed(): void
    {
        NewsletterSubscription::factory()->create(['email' => $this->admin->email]);

        $this->actingAs($this->admin)
            ->get(route('admin.clientes.index'))
            ->assertInertia(fn (Assert $page) => $page->has('customers.data', 0));
    }
}
