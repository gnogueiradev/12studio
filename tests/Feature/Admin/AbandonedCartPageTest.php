<?php

namespace Tests\Feature\Admin;

use App\Marketing\ContactKey;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Shop\CartEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A pagina dos carrinhos abandonados: separadores, periodo, ligacoes para a
 * pessoa e a regra de que nada estragado na query string a deita abaixo.
 */
class AbandonedCartPageTest extends TestCase
{
    use RefreshDatabase;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-12-15 12:00:00');
        $this->travelTo($this->now);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create();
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

    private function cartFor(User $user): Cart
    {
        $cart = Cart::factory()->create(['user_id' => $user->id]);
        CartItem::factory()->for($cart)->for(
            Variant::factory()->for(Product::factory()->create())->create(['price_cents' => 1500]),
        )->create(['qty' => 1]);

        $cart->forceFill(['updated_at' => $this->now->subMinutes(120)])->saveQuietly();

        return $cart;
    }

    public function test_the_page_renders_the_default_tab_and_period(): void
    {
        $this->checkout('ana@x.pt');

        $this->actingAs($this->admin())
            ->get(route('admin.carrinhos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/carrinhos/index')
                ->where('filters.separador', 'abandonados')
                ->where('filters.dias', 30)
                ->has('rows.data', 1)
                ->where('rows.data.0.email', 'ana@x.pt')
                ->where('rows.data.0.source', 'checkout')
                ->where('rows.data.0.reminder.status', 'off')
                ->where('tabCounts', ['abandoned' => 1, 'running' => 0, 'recovered' => 0])
                ->where('summary.abandonedCount', 1)
                ->where('checkoutsPrunedNote', false));
    }

    public function test_tabs_and_period_switch_the_rows(): void
    {
        $this->checkout('antigo@x.pt', ['created_at' => $this->now->subDays(20)]);
        $this->checkout('a-decorrer@x.pt', ['created_at' => $this->now->subMinutes(5), 'expires_at' => $this->now->addMinutes(25)]);
        $this->checkout('comprou@x.pt');
        Order::factory()->paid()->create(['email' => 'comprou@x.pt', 'created_at' => $this->now->subDay()]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.carrinhos.index', ['dias' => 7]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 0)
                ->where('filters.dias', 7)
                ->where('tabCounts', ['abandoned' => 0, 'running' => 1, 'recovered' => 1]));

        $this->actingAs($admin)
            ->get(route('admin.carrinhos.index', ['dias' => 30]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.email', 'antigo@x.pt'));

        $this->actingAs($admin)
            ->get(route('admin.carrinhos.index', ['separador' => 'a-decorrer']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.separador', 'a-decorrer')
                ->has('rows.data', 1)
                ->where('rows.data.0.email', 'a-decorrer@x.pt'));

        $this->actingAs($admin)
            ->get(route('admin.carrinhos.index', ['separador' => 'recuperados', 'dias' => 60]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.separador', 'recuperados')
                ->where('checkoutsPrunedNote', true)
                ->has('rows.data', 1)
                ->where('rows.data.0.email', 'comprou@x.pt')
                ->where('rows.data.0.recovery.orderNumber', Order::query()->value('order_number')));
    }

    public function test_bad_query_strings_fall_back_to_defaults(): void
    {
        $this->checkout('ana@x.pt');
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get('/admin/carrinhos?separador=lixo&dias=999&page=-3')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.separador', 'abandonados')
                ->where('filters.dias', 30)
                ->where('rows.current_page', 1)
                ->has('rows.data', 1));

        $this->actingAs($admin)
            ->get('/admin/carrinhos?separador[]=x&dias[]=7&page[]=2')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.separador', 'abandonados')
                ->where('filters.dias', 30));
    }

    public function test_staff_and_production_cannot_see_it_but_admins_can(): void
    {
        $staff = User::factory()->admin()->create(['email' => 'Equipa@x.pt']);
        $this->checkout('equipa@x.pt ');
        $this->cartFor($staff);
        $this->checkout('ana@x.pt');

        $this->actingAs($staff)
            ->get(route('admin.carrinhos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.email', 'ana@x.pt'));

        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.carrinhos.index'))
            ->assertForbidden();

        auth()->logout();
        $this->get(route('admin.carrinhos.index'))->assertRedirect();
    }

    public function test_person_links_never_contain_the_email(): void
    {
        $customer = User::factory()->create(['email' => 'cliente@x.pt']);
        $this->cartFor($customer);
        $this->checkout('conhecida@x.pt');
        $this->checkout('desconhecida@x.pt');
        // Torna "conhecida" um contacto: tem uma inscricao na newsletter.
        NewsletterSubscription::factory()->create(['email' => 'conhecida@x.pt']);

        $response = $this->actingAs($this->admin())->get(route('admin.carrinhos.index'))->assertOk();

        $links = [];
        $response->assertInertia(function (Assert $page) use (&$links) {
            foreach ($page->toArray()['props']['rows']['data'] as $row) {
                $links[$row['email']] = $row['personHref'];
            }

            return $page->has('rows.data', 3);
        });

        foreach ($links as $href) {
            $this->assertStringNotContainsString('x.pt', (string) $href);
            $this->assertStringNotContainsString('@', (string) $href);
        }

        // A chave e cifrada de forma aleatoria: compara-se o que ela guarda.
        $prefix = route('admin.clientes.contact', 'KEY');
        $prefix = substr($prefix, 0, -3);
        $this->assertStringStartsWith($prefix, (string) $links['conhecida@x.pt']);
        $this->assertSame('conhecida@x.pt', ContactKey::decode(substr((string) $links['conhecida@x.pt'], strlen($prefix))));
        $this->assertNull($links['desconhecida@x.pt']);
        $this->assertSame(route('admin.clientes.show', $customer), $links['cliente@x.pt']);
    }

    /**
     * A regra corre uma vez por pedido e cada carrinho cota-se uma vez: o
     * custo de cada carrinho a mais fica no de uma cotacao, nao em quatro
     * (antes: separador, resumo com abandonados e recuperados, e contagem
     * dos "a decorrer", cada um com a regra inteira).
     */
    public function test_the_rule_runs_once_per_request(): void
    {
        $admin = $this->admin();

        $queries = function (int $carts) use ($admin): int {
            foreach (range(1, $carts) as $ignored) {
                $this->cartFor(User::factory()->create());
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->get(route('admin.carrinhos.index'))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        $withTen = $queries(10);
        $withTwenty = $queries(10);

        $this->assertSame(20, Cart::query()->count());
        // Uma cotacao sao umas 7 consultas; quatro passagens davam ~28.
        $this->assertLessThanOrEqual(10 * 10, $withTwenty - $withTen, "10 carrinhos: {$withTen} consultas; 20: {$withTwenty}.");
    }

    public function test_a_guest_cart_with_an_email_shows_its_consent_state(): void
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->create();
        app(CartEmail::class)->remember($cart, 'visitante@x.pt', true, 'pt');
        $cart->forceFill(['updated_at' => $this->now->subHours(3)])->saveQuietly();

        $anonymous = Cart::factory()->create();
        CartItem::factory()->for($anonymous)->create();
        $anonymous->forceFill(['updated_at' => $this->now->subHours(3)])->saveQuietly();

        $this->actingAs($this->admin())
            ->get(route('admin.carrinhos.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows.data', 2)
                ->where('rows.data.1.email', 'visitante@x.pt')
                ->where('rows.data.1.consent', 'granted')
                ->where('rows.data.0.email', null)
                ->where('rows.data.0.consent', null)
                ->where('summary.anonymousCount', 1));
    }
}
