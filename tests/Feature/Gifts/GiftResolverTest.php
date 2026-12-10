<?php

namespace Tests\Feature\Gifts;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\GiftCampaign;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\Variant;
use App\Shop\CartQuoter;
use App\Shop\Quote;
use App\Shop\QuoteLine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O brinde na conta do carrinho: o escalao atingido sai da BD, o brinde vai a
 * 0 € e fora de todos os totais.
 *
 * Campanha em vigor: 40 € -> A; 80 € -> B ou C.
 */
class GiftResolverTest extends TestCase
{
    use RefreshDatabase;

    private Variant $a;

    private Variant $b;

    private Variant $c;

    private GiftCampaign $campaign;

    protected function setUp(): void
    {
        parent::setUp();

        $this->a = Variant::factory()->create(['price_cents' => 299]);
        $this->b = Variant::factory()->create(['price_cents' => 699]);
        $this->c = Variant::factory()->create(['price_cents' => 899]);

        $this->campaign = GiftCampaign::factory()->running()
            ->withTier(4000, $this->a)
            ->withTier(8000, $this->b, $this->c)
            ->create();
    }

    /** Um carrinho com uma peca paga ao preco dado (subtotal = preco). */
    private function cart(int $subtotalCents, array $attributes = []): Cart
    {
        $variant = Variant::factory()->create(['price_cents' => $subtotalCents]);
        $cart = Cart::factory()->create($attributes);
        CartItem::factory()->for($cart)->for($variant)->create(['qty' => 1]);

        return $cart;
    }

    private function quote(Cart $cart): Quote
    {
        return app(CartQuoter::class)->quote($cart->refresh());
    }

    private function giftLines(Quote $quote): array
    {
        return array_values(array_filter($quote->lines, fn (QuoteLine $line): bool => $line->isGift));
    }

    public function test_no_campaign_no_gift(): void
    {
        $this->campaign->update(['is_active' => false]);

        $quote = $this->quote($this->cart(9000));

        $this->assertNull($quote->gift);
        $this->assertSame([], $this->giftLines($quote));
        $this->assertTrue($quote->canCheckout());
    }

    public function test_below_first_tier_shows_missing(): void
    {
        $gift = $this->quote($this->cart(3000))->gift;

        $this->assertNotNull($gift);
        $this->assertNull($gift->tierMinCents);
        $this->assertSame(4000, $gift->nextTierMinCents);
        $this->assertSame(1000, $gift->missingCents);
        $this->assertFalse($gift->needsChoice);
        $this->assertNull($gift->line);
    }

    public function test_single_option_without_personalization_is_automatic(): void
    {
        $quote = $this->quote($this->cart(4500));
        $gift = $quote->gift;

        $this->assertSame(4000, $gift->tierMinCents);
        $this->assertTrue($gift->line->variant->is($this->a));
        $this->assertTrue($gift->line->isGift);
        $this->assertSame($this->campaign->id, $gift->line->giftCampaignId);
        $this->assertSame(0, $gift->line->unitCents);
        $this->assertSame(0, $gift->line->lineCents);
        $this->assertSame(1, $gift->line->qty);
        $this->assertFalse($gift->needsChoice);
        $this->assertSame(8000, $gift->nextTierMinCents);
        $this->assertSame(3500, $gift->missingCents);
        $this->assertCount(1, $this->giftLines($quote));
        $this->assertTrue($quote->canCheckout());
    }

    public function test_highest_tier_wins_and_requires_choice(): void
    {
        $quote = $this->quote($this->cart(9000));
        $gift = $quote->gift;

        $this->assertSame(8000, $gift->tierMinCents);
        $this->assertEqualsCanonicalizing([$this->b->id, $this->c->id], array_map(fn (Variant $v): int => $v->id, $gift->options));
        $this->assertNull($gift->line);
        $this->assertTrue($gift->needsChoice);
        $this->assertNull($gift->nextTierMinCents);
        $this->assertSame(0, $gift->missingCents);
        $this->assertFalse($quote->canCheckout());
    }

    public function test_chosen_option_becomes_the_gift_line(): void
    {
        $quote = $this->quote($this->cart(9000, ['gift_variant_id' => $this->c->id]));

        $this->assertTrue($quote->gift->line->variant->is($this->c));
        $this->assertFalse($quote->gift->needsChoice);
        $this->assertTrue($quote->canCheckout());
    }

    public function test_choice_outside_tier_is_ignored(): void
    {
        $quote = $this->quote($this->cart(9000, ['gift_variant_id' => $this->a->id]));

        $this->assertNull($quote->gift->line);
        $this->assertTrue($quote->gift->needsChoice);
        $this->assertSame([], $this->giftLines($quote));
    }

    public function test_discount_counts_against_threshold(): void
    {
        PromoCode::factory()->create(['code' => 'DEZ', 'value' => 1000]);
        $cart = $this->cart(4500, ['promo_code' => 'DEZ']);

        $gift = $this->quote($cart)->gift;

        $this->assertNull($gift->tierMinCents);
        $this->assertSame(500, $gift->missingCents);
    }

    public function test_gift_never_changes_totals(): void
    {
        $cart = $this->cart(9000, ['gift_variant_id' => $this->b->id]);
        $with = $this->quote($cart);

        $this->campaign->update(['is_active' => false]);
        $without = $this->quote($cart);

        foreach (['subtotalCents', 'discountCents', 'shippingCents', 'totalCents', 'freeShippingLeftCents'] as $field) {
            $this->assertSame($without->{$field}, $with->{$field}, $field);
        }
    }

    public function test_tier_without_available_options_falls_back(): void
    {
        $this->b->update(['active' => false]);
        $this->c->product->update(['status' => 'draft']);

        $gift = $this->quote($this->cart(9000))->gift;

        $this->assertSame(4000, $gift->tierMinCents);
        $this->assertTrue($gift->line->variant->is($this->a));
        $this->assertNull($gift->nextTierMinCents);
        $this->assertSame(0, $gift->missingCents);
    }

    public function test_gift_counts_against_stock_after_paid_lines(): void
    {
        $this->a->update(['stock' => 2]);
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->for($this->a)->create(['qty' => 2]);
        CartItem::factory()->for($cart)->for(Variant::factory()->create(['price_cents' => 4000]))->create(['qty' => 1]);

        $quote = $this->quote($cart);

        foreach ($quote->lines as $line) {
            $this->assertNull($line->problem);
        }
        $this->assertNull($quote->gift->tierMinCents);
        $this->assertNull($quote->gift->line);
    }

    public function test_required_personalization_missing_needs_choice(): void
    {
        $this->a->product->update([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => true]],
        ]);

        $quote = $this->quote($this->cart(4500, ['gift_variant_id' => $this->a->id]));

        $this->assertNull($quote->gift->line);
        $this->assertTrue($quote->gift->needsChoice);

        $quote = $this->quote($this->cart(4500, ['gift_variant_id' => $this->a->id, 'gift_personalization' => ['nome' => 'Rita']]));

        $this->assertSame(['nome' => 'Rita'], $quote->gift->line->personalization);
        $this->assertSame(0, $quote->gift->line->surchargeCents);
    }

    public function test_campaign_outside_dates_gives_nothing(): void
    {
        $this->campaign->update(['starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2)]);

        $this->assertNull($this->quote($this->cart(9000))->gift);
    }

    public function test_empty_cart_has_no_gift(): void
    {
        $this->assertNull($this->quote(Cart::factory()->create())->gift);
    }
}
