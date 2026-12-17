<?php

namespace Tests\Feature\Shop;

use App\Mail\ConversationOpenedMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\OrderDraft;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Services\ConversationService;
use App\Services\OrderQuoteService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\Countries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * "Moras fora de Portugal?" no /finalizar: o pedido abre uma conversa com o
 * carrinho e a morada, a conversa passa a rascunho com a morada de fora, e o
 * orcamento sai com os portes que a loja decidir.
 */
class ShippingAbroadTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        // A loja so abre com o Stripe configurado (ShopGate); aqui nada lhe chega.
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        Mail::fake();
        RateLimiter::clear('conversations');
    }

    /** Dois vasos a 15 € e um a 20 € personalizado (+3 €). */
    private function cart(): Cart
    {
        $vase = Product::factory()->create(['name' => 'Vaso']);
        $plain = Variant::factory()->for($vase)->create(['price_cents' => 1500, 'size_label' => 'G', 'sku' => 'VASO-G']);
        $named = Product::factory()->create([
            'name' => 'Placa',
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome']],
            'personalization_surcharge_cents' => 300,
        ]);
        $plate = Variant::factory()->for($named)->create(['price_cents' => 2000]);

        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->for($plain)->create(['qty' => 2]);
        CartItem::factory()->for($cart)->for($plate)->create(['qty' => 1, 'personalization' => ['nome' => 'Rita']]);

        return $cart;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return [
            'name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'phone' => '+34 612 345 678',
            'country' => 'ES',
            'line1' => 'Calle Mayor 5',
            'line2' => '3.º B',
            'postal_code' => '28013',
            'city' => 'Madrid',
            'message' => '',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            'website' => '',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function ask(?Cart $cart, array $overrides = [], string $prefix = ''): TestResponse
    {
        $request = $cart === null ? $this : $this->withCookie((string) config('shop.cart.cookie'), $cart->token);

        return $request->from($prefix.'/finalizar')->post($prefix.'/finalizar/fora-de-portugal', $this->form($overrides));
    }

    public function test_the_request_opens_a_conversation_with_the_cart_and_the_address(): void
    {
        $this->ask($this->cart())
            ->assertRedirect('/finalizar')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data.conversation.url', fn (string $url): bool => str_starts_with($url, '/conversa/'));

        $conversation = Conversation::query()->sole();
        $this->assertSame('shipping', $conversation->type);
        $this->assertSame('Envio para Espanha', $conversation->subject);
        $this->assertSame('+34 612 345 678', $conversation->phone);
        $this->assertSame('ES', $conversation->details['country']);
        $this->assertSame(['line1' => 'Calle Mayor 5', 'line2' => '3.º B', 'postal_code' => '28013', 'city' => 'Madrid'], $conversation->details['address']);
        $this->assertSame(5300, $conversation->details['subtotal_cents']);

        $items = collect($conversation->details['items'])->keyBy('product_name');
        $this->assertSame(2, $items['Vaso']['qty']);
        $this->assertSame(1500, $items['Vaso']['unit_cents']);
        $this->assertSame(2300, $items['Placa']['unit_cents']);
        $this->assertSame(300, $items['Placa']['surcharge_cents']);
        $this->assertSame(['nome' => 'Rita'], $items['Placa']['personalization']);

        // Sem mensagem escrita, a conversa abre com o pais na lingua da pagina.
        $this->assertSame('Pedido de envio para: Espanha.', $conversation->messages()->value('body'));
        Mail::assertQueued(ConversationOpenedMail::class, fn (ConversationOpenedMail $mail): bool => $mail->hasTo('ana@example.com'));
    }

    public function test_the_default_message_speaks_the_language_of_the_page(): void
    {
        $this->ask($this->cart(), ['country' => 'BR'], '/en')->assertSessionHasNoErrors();

        $conversation = Conversation::query()->sole();
        $this->assertSame('en', $conversation->locale);
        $this->assertSame('Shipping request to: Brazil.', $conversation->messages()->value('body'));
        // O assunto e para a loja: sempre em portugues.
        $this->assertSame('Envio para Brasil', $conversation->subject);
    }

    public function test_a_written_message_is_kept(): void
    {
        $this->ask($this->cart(), ['message' => 'Posso pagar por transferência?'])->assertSessionHasNoErrors();

        $this->assertSame('Posso pagar por transferência?', Conversation::query()->sole()->messages()->value('body'));
    }

    public function test_the_request_is_validated(): void
    {
        // Sao mais pedidos do que o limite por minuto deixa.
        $this->withoutMiddleware(ThrottleRequests::class);
        $cart = $this->cart();
        $refused = fn (array $overrides, string $field) => $this->ask($cart, $overrides)
            ->assertRedirect('/finalizar')
            ->assertSessionHasErrors($field);

        // Portugal e o /finalizar normal.
        $refused(['country' => 'PT'], 'country');
        $refused(['country' => 'EU'], 'country');
        $refused(['country' => ''], 'country');
        $refused(['name' => ''], 'name');
        $refused(['email' => 'ana@localhost'], 'email');
        $refused(['phone' => 'liga-me'], 'phone');
        $refused(['line1' => ''], 'line1');
        $refused(['city' => ''], 'city');
        $refused(['postal_code' => str_repeat('9', 21)], 'postal_code');

        // Ha paises sem codigo postal.
        $this->ask($cart, ['country' => 'IE', 'postal_code' => ''])->assertSessionHasNoErrors();

        $this->assertSame(1, Conversation::query()->count());
    }

    public function test_without_a_cart_nothing_is_opened(): void
    {
        $this->ask(null)->assertSessionHasErrors('cart');

        $this->ask(Cart::factory()->create())->assertSessionHasErrors('cart');

        $this->assertSame(0, Conversation::query()->count());
    }

    public function test_a_bot_gets_a_fake_success_and_nothing_is_stored(): void
    {
        $this->ask($this->cart(), ['website' => 'http://spam.example'])
            ->assertRedirect('/finalizar')
            ->assertSessionHas('inertia.flash_data.conversation.url');

        $this->assertSame(0, Conversation::query()->count());
        Mail::assertNothingQueued();
    }

    public function test_the_draft_comes_with_the_shipping_of_the_address_zone(): void
    {
        config(['shop.shipping.zones.eu.cents' => 990, 'shop.shipping.zones.world.cents' => null]);
        $admin = User::factory()->admin()->create();

        // Um vaso de 15 € para Espanha: abaixo do limite, os portes nacionais.
        $small = function (): Cart {
            $cart = Cart::factory()->create();
            CartItem::factory()->for($cart)->for(Variant::factory()->create(['price_cents' => 1500]))->create(['qty' => 1]);

            return $cart;
        };

        $draftFor = function (array $address) use ($small, $admin): OrderDraft {
            RateLimiter::clear('conversations');
            $this->ask($small(), $address)->assertSessionHasNoErrors();
            $conversation = Conversation::query()->latest('id')->first();
            $this->actingAs($admin)->post(route('admin.conversas.rascunho', $conversation))->assertRedirect();
            $this->app['auth']->forgetGuards();

            return OrderDraft::query()->latest('id')->first();
        };

        $spain = $draftFor([]);
        $this->assertSame('4.50', $spain->payload['shipping_price']);
        $this->assertSame(1500 + 450, $spain->total_cents);

        $france = $draftFor(['country' => 'FR', 'postal_code' => '75001', 'city' => 'Paris']);
        $this->assertSame('9.90', $france->payload['shipping_price']);
        $this->assertSame(1500 + 990, $france->total_cents);

        // Fora da UE sem valor definido: a zero, para a loja decidir.
        $usa = $draftFor(['country' => 'US', 'postal_code' => '10001', 'city' => 'New York']);
        $this->assertSame('0', $usa->payload['shipping_price']);
        $this->assertSame(1500, $usa->total_cents);
    }

    public function test_the_public_conversation_form_cannot_open_a_shipping_request(): void
    {
        $this->from('/contacto')->post('/conversas', [
            'type' => 'shipping',
            'name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'message' => 'Enviam para Espanha?',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            'website' => '',
        ])->assertSessionHasErrors('type');

        $this->assertSame(0, Conversation::query()->count());
    }

    public function test_the_checkout_lists_the_countries_without_portugal(): void
    {
        $this->withCookie((string) config('shop.cart.cookie'), $this->cart()->token)
            ->get('/finalizar')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/checkout')
                ->has('countries', count(Countries::CODES))
                ->where('countries', fn ($countries): bool => collect($countries)->pluck('code')->doesntContain('PT')
                    && collect($countries)->firstWhere('code', 'ES')['name'] === 'Espanha'));
    }

    public function test_the_conversation_becomes_a_draft_with_the_cart_and_the_foreign_address(): void
    {
        $admin = User::factory()->admin()->create();
        $this->ask($this->cart())->assertSessionHasNoErrors();
        $conversation = Conversation::query()->sole();

        $this->actingAs($admin)
            ->get(route('admin.conversas.show', $conversation))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversation.type', 'shipping')
                ->where('conversation.details', null)
                ->where('conversation.shipping.countryName', 'Espanha')
                ->where('conversation.shipping.address', ['Calle Mayor 5', '3.º B', '28013 Madrid'])
                ->has('conversation.shipping.items', 2)
                ->where('conversation.shipping.subtotalCents', 5300));

        $this->actingAs($admin)->post(route('admin.conversas.rascunho', $conversation))->assertRedirect();

        $draft = OrderDraft::query()->sole();
        $payload = $draft->payload;
        $this->assertSame('ES', $payload['country']);
        $this->assertSame('Calle Mayor 5', $payload['line1']);
        $this->assertSame('28013', $payload['postal_code']);
        $this->assertSame('Madrid', $payload['city']);
        // Espanha paga como Portugal: 53 € passa o limite dos portes gratis.
        $this->assertSame('0.00', $payload['shipping_price']);

        $items = collect($payload['items'])->keyBy('product_name');
        $this->assertSame('15.00', $items['Vaso']['unit_price']);
        $this->assertSame('', $items['Vaso']['price_override_reason']);
        // O preco com a personalizacao nao e o do catalogo: o motivo vai escrito.
        $this->assertSame('23.00', $items['Placa']['unit_price']);
        $this->assertNotSame('', $items['Placa']['price_override_reason']);
        $this->assertStringContainsString('Rita', $payload['admin_note']);

        // A loja poe os portes e emite o orcamento, com o codigo postal de Espanha.
        $draft->update(['payload' => [...$payload, 'shipping_price' => '12.50', 'shipping_method_name' => 'CTT Internacional']]);
        $quote = app(OrderQuoteService::class)->issue($draft->fresh(), $admin, 7, null);

        $this->assertSame(1250, $quote->snapshot['shippingCents']);
        $this->assertSame(5300 + 1250, $quote->snapshot['totalCents']);
    }

    public function test_a_portuguese_address_still_needs_a_portuguese_postal_code(): void
    {
        $admin = User::factory()->admin()->create();
        $this->ask($this->cart())->assertSessionHasNoErrors();
        $draft = app(ConversationService::class)->toOrderDraft(Conversation::query()->sole(), $admin);

        $draft->update(['payload' => [...$draft->payload, 'country' => 'PT']]);

        try {
            app(OrderQuoteService::class)->issue($draft->fresh(), $admin, 7, null);
            $this->fail('Um codigo postal de Espanha numa morada de Portugal passou.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('postal_code', $exception->errors());
        }
    }
}
