<?php

namespace Tests\Feature\Security;

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ConversationService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10: as paginas com dados pessoais (conta do
 * cliente, /finalizar, /compra, /conversa, /orcamento, /avaliar-compra, /pagar
 * e o backoffice inteiro) pedem ao Inertia que encripte o historico do
 * browser, e as da conta e do /finalizar saem sem copia em cache. Sem isto,
 * o NIF, o telefone e a morada ficavam em claro no `history.state`, e o
 * "Voltar" num computador partilhado mostrava-os a quem viesse a seguir.
 */
class PrivatePagesHistoryTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
    }

    /** @return array<string, string> */
    private function inertiaHeaders(): array
    {
        return ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(request())];
    }

    /** @param TestResponse<Response> $response */
    private function assertEncryptedAndNotStored(TestResponse $response): void
    {
        $response->assertOk();
        $this->assertTrue((bool) $response->json('encryptHistory'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
    }

    public function test_the_account_page_encrypts_history_and_is_not_cached(): void
    {
        $user = User::factory()->create(['nif' => '123456789', 'phone' => '912345678']);
        $this->actingAs($user, 'customer');
        Auth::shouldUse('web');

        $page = $this->get('/conta', $this->inertiaHeaders());

        $this->assertEncryptedAndNotStored($page);
        $this->assertSame('123456789', $page->json('props.account.nif'));
    }

    public function test_the_checkout_encrypts_history_and_is_not_cached(): void
    {
        $product = Product::factory()->create(['name' => 'Vaso']);
        $variant = Variant::factory()->for($product)->create(['price_cents' => 1500, 'size_label' => 'G']);
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->for($variant)->create(['qty' => 1]);

        $page = $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->get('/finalizar', $this->inertiaHeaders());

        $this->assertEncryptedAndNotStored($page);
    }

    public function test_the_private_conversation_link_encrypts_history_and_is_not_cached(): void
    {
        Mail::fake();
        [, $token] = app(ConversationService::class)->open([
            'type' => 'contact', 'name' => 'Ana', 'email' => 'ana@exemplo.pt', 'message' => 'Ola', 'locale' => 'pt',
        ]);

        $this->assertEncryptedAndNotStored($this->get('/conversa/'.$token, $this->inertiaHeaders()));
    }

    public function test_the_backoffice_encrypts_history(): void
    {
        $page = $this->actingAs(User::factory()->admin()->create())
            ->get('/admin/encomendas', $this->inertiaHeaders());

        $page->assertOk();
        $this->assertTrue((bool) $page->json('encryptHistory'));
    }

    public function test_the_private_routes_carry_the_encrypt_middleware(): void
    {
        foreach ([
            'store.account', 'store.account.order', 'store.checkout', 'store.conversation', 'store.purchase',
            'store.product-reviews.show', 'i18n.store.conversation', 'order-quotes.show', 'payment-link.show',
            'admin.dashboard', 'admin.encomendas.index', 'admin.clientes.index', 'admin.conversas.index',
            'admin.producao', 'admin.utilizadores.index', 'dashboard', 'profile.edit',
        ] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route, $name);
            $this->assertContains('inertia.encrypt', $route->gatherMiddleware(), $name);
        }
    }

    public function test_the_public_storefront_does_not_encrypt_history(): void
    {
        $page = $this->get('/', $this->inertiaHeaders());

        $page->assertOk();
        $this->assertFalse((bool) $page->json('encryptHistory'));
    }
}
