<?php

namespace Tests\Feature\Gifts;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\GiftCampaign;
use App\Models\PromoCode;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Escolher o brinde no carrinho, por HTTP. O servidor so aceita uma opcao do
 * escalao que o carrinho atinge nesse momento.
 *
 * Campanha em vigor: 40 € -> A; 80 € -> B ou C.
 */
class CartGiftTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private Variant $a;

    private Variant $b;

    private Variant $c;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
        RateLimiter::clear('promo');

        $this->a = Variant::factory()->create(['price_cents' => 299]);
        $this->b = Variant::factory()->create(['price_cents' => 699]);
        $this->c = Variant::factory()->create(['price_cents' => 899]);

        GiftCampaign::factory()->running()
            ->withTier(4000, $this->a)
            ->withTier(8000, $this->b, $this->c)
            ->create();
    }

    private function cart(int $subtotalCents): Cart
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->for(Variant::factory()->create(['price_cents' => $subtotalCents]))->create(['qty' => 1]);

        return $cart;
    }

    private function holding(Cart $cart): static
    {
        return $this->withCookie((string) config('shop.cart.cookie'), $cart->token);
    }

    public function test_choosing_an_option_saves_it_and_shows_the_gift(): void
    {
        $cart = $this->cart(9000);

        $this->holding($cart)->post('/carrinho/brinde', ['variant_id' => $this->b->id])->assertRedirect();

        $this->assertSame($this->b->id, $cart->refresh()->gift_variant_id);

        $this->holding($cart)->get('/carrinho')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('cart.lines', 1)
            ->where('cart.count', 1)
            ->where('cart.gift.tierMinCents', 8000)
            ->where('cart.gift.needsChoice', false)
            ->where('cart.gift.chosenVariantId', $this->b->id)
            ->where('cart.gift.line.isGift', true)
            ->where('cart.gift.line.lineCents', 0)
            ->has('cart.gift.options', 2)
            ->where('cart.canCheckout', true));
    }

    public function test_choosing_outside_tier_is_refused(): void
    {
        $cart = $this->cart(9000);

        $this->holding($cart)
            ->from('/carrinho')
            ->post('/carrinho/brinde', ['variant_id' => $this->a->id])
            ->assertSessionHasErrors('gift');

        $this->assertNull($cart->refresh()->gift_variant_id);
    }

    public function test_choosing_without_a_cart_is_not_found(): void
    {
        $this->post('/carrinho/brinde', ['variant_id' => $this->b->id])->assertNotFound();
    }

    public function test_required_personalization_is_validated(): void
    {
        $this->b->product->update([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true, 'maxLength' => 12]],
        ]);
        $cart = $this->cart(9000);

        $this->holding($cart)->from('/carrinho')
            ->post('/carrinho/brinde', ['variant_id' => $this->b->id, 'personalization' => ['nome' => '']])
            ->assertSessionHasErrors('personalization.nome');

        $this->holding($cart)->from('/carrinho')
            ->post('/carrinho/brinde', ['variant_id' => $this->b->id, 'personalization' => ['nome' => 'Rita', 'outro' => 'x']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['nome' => 'Rita'], $cart->refresh()->gift_personalization);
    }

    public function test_cart_props_show_missing_amount(): void
    {
        $this->holding($this->cart(3000))->get('/carrinho')->assertInertia(fn (Assert $page) => $page
            ->where('cart.gift.tierMinCents', null)
            ->where('cart.gift.missingCents', 1000)
            ->where('cart.gift.nextTierMinCents', 4000)
            ->where('cart.gift.line', null));
    }

    public function test_checkout_button_blocked_until_chosen(): void
    {
        $this->holding($this->cart(9000))->get('/carrinho')->assertInertia(fn (Assert $page) => $page
            ->where('cart.gift.needsChoice', true)
            ->where('cart.canCheckout', false));
    }

    public function test_no_campaign_means_no_gift_block(): void
    {
        GiftCampaign::query()->update(['is_active' => false]);

        $this->holding($this->cart(9000))->get('/carrinho')->assertInertia(fn (Assert $page) => $page
            ->where('cart.gift', null)
            ->where('cart.canCheckout', true));
    }

    public function test_choosing_shares_the_promo_email_budget(): void
    {
        // O email do checkout com um codigo diz se esse email ja o usou:
        // o mesmo teto do /carrinho/codigo e do /finalizar/codigo.
        $cart = $this->cart(5000);

        for ($i = 0; $i < 10; $i++) {
            $this->holding($cart)->post('/carrinho/brinde', ['variant_id' => $this->b->id, 'email' => "pessoa{$i}@example.com"]);
        }

        $this->holding($cart)->post('/carrinho/brinde', ['variant_id' => $this->b->id, 'email' => 'mais@example.com'])->assertStatus(429);
    }

    public function test_choosing_counts_towards_the_emails_per_cart_with_a_code(): void
    {
        // Com um codigo "um por email", escolher o brinde com o email do
        // checkout tambem diz se esse email ja o usou: o mesmo teto de emails
        // por carrinho do /finalizar/codigo (App\Shop\PromoEmailProbes).
        PromoCode::factory()->create(['code' => 'UMPOREMAIL', 'single_use_per_email' => true, 'value' => 500]);
        $cart = $this->cart(9000);
        $cart->update(['promo_code' => 'UMPOREMAIL']);

        foreach (['a@example.com', 'b@example.com', 'c@example.com', 'a@example.com'] as $email) {
            $this->holding($cart)->from('/carrinho')->post('/carrinho/brinde', ['variant_id' => $this->b->id, 'email' => $email])
                ->assertSessionHasNoErrors();
        }

        $this->holding($cart)->from('/carrinho')->post('/carrinho/brinde', ['variant_id' => $this->b->id, 'email' => 'd@example.com'])
            ->assertSessionHasErrors(['email' => trans('store.checkout.errors.promo_emails')]);
    }
}
