<?php

namespace Tests\Feature\Security;

use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\OrdersListTool;
use App\Mcp\Tools\Read\ProductsListTool;
use App\Models\Category;
use App\Models\Media;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\QueryText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10, no backoffice:
 *
 *   - `?q[]=x` (um array onde se espera texto) dava 500 ("Array to string")
 *     na galeria e nas outras listagens; agora vale como se nao viesse;
 *   - as pesquisas com LIKE nao escapavam o "%" e o "_": "50%" apanhava
 *     tudo. Agora vao pelo SearchText::whereLike, com ESCAPE.
 */
class AdminSearchParamsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    public function test_array_params_never_break_the_backoffice_lists(): void
    {
        $urls = [
            '/admin/media?q[]=x', '/admin/media?ver[]=x', '/admin/media?q=%25_',
            '/admin/encomendas?search[]=x&status[]=x&payment_status[]=x&sales_channel[]=x&tag[]=x',
            '/admin/clientes?search[]=x&customer_type[]=x&sales_channel[]=x&tag[]=x',
            '/admin/produtos?search[]=x&status[]=x&category_id[]=x&per_page[]=x&tag[]=x',
            '/admin/categorias?search[]=x&status[]=x',
            '/admin/codigos?search[]=x',
            '/admin/conversas?q[]=x&estado[]=x&tipo[]=x',
            '/admin/avaliacoes?estado[]=x',
            '/admin/etsy/anuncios?state[]=x',
            '/admin/montra/media/lista?q[]=x',
            '/admin/montra/opcoes/produtos?q[]=x',
        ];

        foreach ($urls as $url) {
            $status = $this->actingAs($this->admin)->get($url)->status();

            $this->assertLessThan(500, $status, "{$url} deu {$status}");
        }
    }

    public function test_query_text_only_takes_strings(): void
    {
        $request = Request::create('/x', 'GET', ['q' => ['x'], 'n' => '12', 's' => 'texto']);

        $this->assertSame('', QueryText::query($request, 'q'));
        $this->assertSame('omissao', QueryText::query($request, 'q', 'omissao'));
        $this->assertSame('12', QueryText::query($request, 'n'));
        $this->assertSame('texto', QueryText::input($request, 's'));
        $this->assertSame('', QueryText::input($request, 'falta'));
    }

    public function test_searches_treat_percent_and_underscore_literally(): void
    {
        Order::factory()->create(['customer_name' => 'Ana Silva', 'email' => 'ana@exemplo.pt']);
        Order::factory()->create(['customer_name' => 'Rui_Costa', 'email' => 'rui@exemplo.pt']);

        $this->actingAs($this->admin)->get('/admin/encomendas?search=%25')
            ->assertInertia(fn (Assert $page) => $page->where('orders.total', 0));
        $this->actingAs($this->admin)->get('/admin/encomendas?search=_')
            ->assertInertia(fn (Assert $page) => $page->where('orders.total', 1));

        User::factory()->create(['name' => 'Joao_Silva', 'email' => 'joao@exemplo.pt']);
        User::factory()->create(['name' => 'JoaoXSilva', 'email' => 'joaox@exemplo.pt']);
        $this->actingAs($this->admin)->get('/admin/clientes?search=Joao_')
            ->assertInertia(fn (Assert $page) => $page->where('customers.total', 1));

        Product::factory()->create(['name' => 'Vaso 50% off']);
        Product::factory()->create(['name' => 'Vaso 500']);
        $this->actingAs($this->admin)->get('/admin/produtos?search=50%25')
            ->assertInertia(fn (Assert $page) => $page->where('products.total', 1));

        Category::factory()->create(['name' => 'Casa_Jardim']);
        Category::factory()->create(['name' => 'CasaXJardim']);
        $this->actingAs($this->admin)->get('/admin/categorias?search=Casa_')
            ->assertInertia(fn (Assert $page) => $page->has('categories', 1));

        PromoCode::factory()->create(['code' => 'VOLTA_10']);
        PromoCode::factory()->create(['code' => 'VOLTAX10']);
        $this->actingAs($this->admin)->get('/admin/codigos?search=VOLTA_')
            ->assertInertia(fn (Assert $page) => $page->where('promoCodes.total', 1));

        Media::factory()->create(['original_name' => 'foto_1.jpg']);
        Media::factory()->create(['original_name' => 'fotoX1.jpg']);
        $this->actingAs($this->admin)->getJson('/admin/montra/media/lista?q=foto_')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    }

    public function test_mcp_lists_escape_wildcards(): void
    {
        Product::factory()->create(['name' => 'Vaso 50% off', 'status' => 'active']);
        Product::factory()->create(['name' => 'Vaso 500', 'status' => 'active']);
        Order::factory()->create(['order_number' => '2026-0001']);

        StudioServer::actingAs($this->admin)->tool(ProductsListTool::class, ['search' => '50%'])
            ->assertOk()
            ->assertSee('Vaso 50% off')
            ->assertDontSee('Vaso 500');

        StudioServer::actingAs($this->admin)->tool(OrdersListTool::class, ['search' => '%'])
            ->assertOk()
            ->assertDontSee('2026-0001');
    }
}
