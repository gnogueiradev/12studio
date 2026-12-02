<?php

namespace Tests\Feature\Shop;

use App\Automations\AbandonedCartAutomation;
use App\Automations\AbandonedPaymentAutomation;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O link do email do pagamento abandonado: assinado, sem dados pessoais e
 * sem sessao, volta a por no carrinho do cookie o que o checkout levava, ao
 * preco de hoje. O que ja nao se vende fica de fora com um aviso; um
 * checkout que ja nao existe (ou ja tem encomenda) da o carrinho com um
 * aviso, nunca um erro.
 */
class CartRecoveryTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true, 'app.url' => 'http://localhost']);
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
    }

    /**
     * Um checkout aberto com estas linhas (variante, quantidade, personalizacao, nome).
     *
     * @param  list<array{0: Variant|null, 1: int, 2: array<string, string>|null, 3: string}>  $lines
     * @param  array<string, mixed>  $attributes
     */
    private function checkoutOf(array $lines, array $attributes = []): Checkout
    {
        return Checkout::factory()->create([
            'status' => 'open',
            'expires_at' => now()->subHours(2),
            'items_snapshot' => array_map(fn (array $line): array => [
                'variant_id' => $line[0]?->id,
                'product_name' => $line[3],
                'variant_label' => null,
                'sku' => 'SKU',
                'qty' => $line[1],
                'unit_price_cents' => 100,
                'personalization_surcharge_cents' => 0,
                'line_total_cents' => 100 * $line[1],
                'vat_rate' => 23,
                'personalization' => $line[2],
                'fulfillment_mode' => 'in_stock',
                'image_url' => null,
            ], $lines),
            ...$attributes,
        ]);
    }

    /** @param  TestResponse<Response>  $response */
    private function cartToken(TestResponse $response): ?string
    {
        return $response->getCookie((string) config('shop.cart.cookie'))?->getValue();
    }

    /** @return array<string, mixed> */
    private function toast(): array
    {
        return (array) session('inertia.flash_data.toast');
    }

    public function test_a_signed_link_refills_the_cart(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true, 'maxLength' => 10]],
            'personalization_surcharge_cents' => 300,
        ]);
        $variant = Variant::factory()->for($product)->create(['price_cents' => 1500]);
        $plain = Variant::factory()->create(['price_cents' => 900]);
        $checkout = $this->checkoutOf([[$variant, 2, ['nome' => 'Rita'], 'Vaso'], [$plain, 1, null, 'Marcador']]);
        $url = AbandonedPaymentAutomation::recoveryUrl($checkout);

        $this->assertStringStartsWith("http://localhost/carrinho/recuperar/{$checkout->id}?expires=", $url);
        $this->assertStringNotContainsString((string) $checkout->customer['email'], $url);
        $this->assertStringNotContainsString((string) $checkout->token, $url);

        $response = $this->get($url);

        $response->assertRedirect('/carrinho');
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame([], $this->toast());
        $token = (string) $this->cartToken($response);
        $this->assertNotSame('', $token);

        $page = fn (Assert $page) => $page
            ->has('cart.lines', 2)
            ->where('cart.lines.0.variantId', $variant->id)
            ->where('cart.lines.0.qty', 2)
            // O preco de hoje, nao o do checkout.
            ->where('cart.lines.0.unitCents', 1500)
            ->where('cart.lines.0.personalization.0.value', 'Rita')
            ->where('cart.lines.1.variantId', $plain->id)
            ->where('cart.lines.1.qty', 1);

        $this->withCookie((string) config('shop.cart.cookie'), $token)->get('/carrinho')->assertInertia($page);

        // Abrir o link outra vez (ou no browser onde o carrinho ainda as tem)
        // nao duplica as linhas.
        $again = $this->withCookie((string) config('shop.cart.cookie'), $token)->get($url);
        $again->assertRedirect('/carrinho');
        $this->assertSame(1, Cart::query()->count());
        $this->withCookie((string) config('shop.cart.cookie'), $token)->get('/carrinho')->assertInertia($page);
    }

    public function test_the_lines_join_the_cart_of_the_cookie(): void
    {
        $mine = Variant::factory()->create(['price_cents' => 500]);
        $theirs = Variant::factory()->create(['price_cents' => 900]);
        $cart = app(CartService::class)->add(null, $mine, 1, []);

        $response = $this->withCookie((string) config('shop.cart.cookie'), $cart->token)
            ->get(AbandonedPaymentAutomation::recoveryUrl($this->checkoutOf([[$theirs, 3, null, 'Vaso']])));

        $response->assertRedirect('/carrinho');
        $this->assertSame($cart->token, $this->cartToken($response));
        $this->assertEqualsCanonicalizing([$mine->id => 1, $theirs->id => 3], $cart->items()->pluck('qty', 'variant_id')->all());
    }

    public function test_an_unsigned_or_expired_link_is_refused(): void
    {
        $variant = Variant::factory()->create(['price_cents' => 1500]);
        $checkout = $this->checkoutOf([[$variant, 1, null, 'Vaso']]);
        $url = AbandonedPaymentAutomation::recoveryUrl($checkout);

        $this->get("/carrinho/recuperar/{$checkout->id}")->assertForbidden();
        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
        // A assinatura e de um checkout, nao de outro.
        $other = $this->checkoutOf([[$variant, 1, null, 'Vaso']]);
        $this->get(str_replace("/recuperar/{$checkout->id}?", "/recuperar/{$other->id}?", $url))->assertForbidden();
        // Valido 14 dias.
        $this->travel(15)->days();
        $this->get($url)->assertForbidden();

        $this->assertSame(0, Cart::query()->count());
    }

    public function test_archived_variants_are_skipped_with_a_notice(): void
    {
        $good = Variant::factory()->create(['price_cents' => 1000]);
        $archived = Variant::factory()->for(Product::factory()->archived()->create())->create();
        $soldOut = Variant::factory()->create(['stock' => 0]);

        $response = $this->get(AbandonedPaymentAutomation::recoveryUrl($this->checkoutOf([
            [$good, 1, null, 'Vaso bom'],
            [$archived, 1, null, 'Vaso arquivado'],
            [$soldOut, 1, null, 'Vaso esgotado'],
            [null, 1, null, 'Vaso apagado'],
        ])));

        $response->assertRedirect('/carrinho');
        $toast = $this->toast();
        $this->assertSame('warning', $toast['type']);
        $this->assertSame('Já não se podem comprar e ficaram de fora: Vaso arquivado, Vaso esgotado, Vaso apagado.', $toast['message']);

        $this->withCookie((string) config('shop.cart.cookie'), (string) $this->cartToken($response))->get('/carrinho')
            ->assertInertia(fn (Assert $page) => $page->has('cart.lines', 1)->where('cart.lines.0.variantId', $good->id));
    }

    public function test_the_notice_follows_the_language_of_the_checkout(): void
    {
        $archived = Variant::factory()->for(Product::factory()->archived()->create())->create();

        $response = $this->get(AbandonedPaymentAutomation::recoveryUrl($this->checkoutOf([[$archived, 1, null, 'Vase']], ['locale' => 'en'])));

        $response->assertRedirect('/en/carrinho');
        $this->assertSame('These can no longer be bought and were left out: Vase.', $this->toast()['message']);
        // Nada entrou: nem carrinho nem cookie.
        $this->assertNull($this->cartToken($response));
        $this->assertSame(0, Cart::query()->count());
    }

    public function test_a_completed_or_pruned_checkout_shows_the_cart_without_error(): void
    {
        $variant = Variant::factory()->create(['price_cents' => 1000]);
        $completed = $this->checkoutOf([[$variant, 1, null, 'Vaso']], [
            'status' => 'completed',
            'order_id' => Order::factory()->paid()->create()->id,
            'customer' => null,
        ]);
        $pruned = $this->checkoutOf([[$variant, 1, null, 'Vaso']]);
        $prunedUrl = AbandonedPaymentAutomation::recoveryUrl($pruned);
        $pruned->delete();

        foreach ([AbandonedPaymentAutomation::recoveryUrl($completed), $prunedUrl] as $url) {
            $response = $this->get($url);

            $response->assertRedirect('/carrinho');
            $this->assertNull($this->cartToken($response));
            $this->assertSame(['type' => 'info', 'message' => 'Esta compra já foi concluída ou já não está guardada.'], $this->toast());
        }

        $this->assertSame(0, Cart::query()->count());
        $this->get('/carrinho')->assertOk();
    }

    /** Um carrinho guardado (de um cliente com sessao) com estas linhas. */
    private function savedCart(Variant ...$variants): Cart
    {
        $cart = Cart::factory()->create(['user_id' => User::factory()->create()->id]);

        foreach ($variants as $variant) {
            CartItem::factory()->for($cart)->for($variant)->create(['qty' => 2]);
        }

        return $cart;
    }

    public function test_the_recovery_link_copies_lines_without_exposing_the_token(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true, 'maxLength' => 10]],
            'personalization_surcharge_cents' => 300,
        ]);
        $personalised = Variant::factory()->for($product)->create(['price_cents' => 1500]);
        $plain = Variant::factory()->create(['price_cents' => 900]);
        $archived = Variant::factory()->for(Product::factory()->archived()->create(['name' => 'Vaso arquivado']))->create();
        $saved = $this->savedCart($plain, $archived);
        CartItem::factory()->for($saved)->for($personalised)->personalised(['nome' => 'Rita'])->create();
        $url = AbandonedCartAutomation::recoveryUrl($saved);

        // Assinado sobre o caminho, so com o id do carrinho.
        $this->assertStringStartsWith("http://localhost/carrinho/retomar/{$saved->id}?expires=", $url);
        $this->assertStringNotContainsString($saved->token, $url);
        $this->get("/carrinho/retomar/{$saved->id}")->assertForbidden();
        $this->get(str_replace('signature=', 'signature=0', $url))->assertForbidden();
        $other = $this->savedCart($plain);
        $this->get(str_replace("/retomar/{$saved->id}?", "/retomar/{$other->id}?", $url))->assertForbidden();

        $response = $this->get($url);

        // Um carrinho novo, com outro token: o do original nunca vai para o browser.
        $response->assertRedirect('/carrinho');
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $token = (string) $this->cartToken($response);
        $this->assertNotSame('', $token);
        $this->assertNotSame($saved->token, $token);
        $this->assertStringNotContainsString($saved->token, (string) $response->getContent());
        $this->assertSame(['type' => 'warning', 'message' => 'Já não se podem comprar e ficaram de fora: Vaso arquivado.'], $this->toast());

        $page = fn (Assert $page) => $page
            ->has('cart.lines', 2)
            ->where('cart.lines.0.variantId', $plain->id)
            ->where('cart.lines.0.qty', 2)
            ->where('cart.lines.1.variantId', $personalised->id)
            ->where('cart.lines.1.personalization.0.value', 'Rita');
        $this->withCookie((string) config('shop.cart.cookie'), $token)->get('/carrinho')->assertInertia($page);

        // O original fica como estava (3 linhas, o mesmo dono).
        $this->assertSame(3, $saved->items()->count());

        // Outra vez no mesmo browser: nao duplica.
        $this->withCookie((string) config('shop.cart.cookie'), $token)->get($url)->assertRedirect('/carrinho');
        $this->withCookie((string) config('shop.cart.cookie'), $token)->get('/carrinho')->assertInertia($page);

        // Valido 14 dias.
        $this->travel(15)->days();
        $this->get($url)->assertForbidden();
    }

    public function test_the_recovery_link_of_the_cart_in_the_cookie_just_shows_it(): void
    {
        $variant = Variant::factory()->create(['price_cents' => 900]);
        $saved = $this->savedCart($variant);

        $response = $this->withCookie((string) config('shop.cart.cookie'), $saved->token)
            ->get(AbandonedCartAutomation::recoveryUrl($saved));

        $response->assertRedirect('/carrinho');
        $this->assertSame([], $this->toast());
        $this->assertSame(1, Cart::query()->count());
        $this->assertSame([$variant->id => 2], $saved->items()->pluck('qty', 'variant_id')->all());
    }

    public function test_a_pruned_or_empty_saved_cart_shows_the_cart_without_error(): void
    {
        $empty = $this->savedCart();
        $pruned = $this->savedCart(Variant::factory()->create());
        $prunedUrl = AbandonedCartAutomation::recoveryUrl($pruned);
        $pruned->delete();

        foreach ([AbandonedCartAutomation::recoveryUrl($empty), $prunedUrl] as $url) {
            $response = $this->get($url);

            $response->assertRedirect('/carrinho');
            $this->assertNull($this->cartToken($response));
            $this->assertSame(['type' => 'info', 'message' => 'Esta compra já foi concluída ou já não está guardada.'], $this->toast());
        }

        $this->assertSame(1, Cart::query()->count());
    }
}
