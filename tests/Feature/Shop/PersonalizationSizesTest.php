<?php

namespace Tests\Feature\Shop;

use App\Gifts\GiftResolver;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Conversation;
use App\Models\GiftCampaign;
use App\Models\Product;
use App\Models\Variant;
use App\Services\ConversationService;
use App\Shop\CartPresenter;
use App\Shop\CartQuoter;
use App\Shop\CartService;
use App\Shop\Personalization\PersonalizationSchema;
use App\Store\ProductDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Um campo de personalizacao ligado a um tamanho (as cores do "Conjunto de
 * 3") so conta nesse tamanho: a peca sozinha nao o pede, nao o grava e nao o
 * paga.
 */
class PersonalizationSizesTest extends TestCase
{
    use RefreshDatabase;

    private const SET = 'Conjunto de 3';

    private Product $product;

    private Variant $single;

    private Variant $set;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = Product::factory()->create([
            'personalization_fields' => [
                $this->colour('cor_1', [self::SET]),
                $this->colour('cor_2', [self::SET]),
                ['key' => 'nota', 'label' => 'Nota', 'type' => 'note', 'required' => false],
            ],
            'personalization_surcharge_cents' => 200,
        ]);
        $this->single = Variant::factory()->for($this->product)->stock(10)->create(['size_label' => '1 rena', 'price_cents' => 599]);
        $this->set = Variant::factory()->for($this->product)->stock(10)->create(['size_label' => self::SET, 'price_cents' => 1350]);
    }

    /**
     * @param  list<string>  $sizes
     * @return array<string, mixed>
     */
    private function colour(string $key, array $sizes, bool $required = true): array
    {
        return [
            'key' => $key, 'label' => $key, 'type' => 'choice', 'required' => $required,
            'options' => [['value' => 'Bege'], ['value' => 'Verde']], 'sizes' => $sizes,
        ];
    }

    /** @return list<string> */
    private function keys(?Variant $variant): array
    {
        return array_column(PersonalizationSchema::fields($this->product->refresh(), $variant), 'key');
    }

    public function test_the_fields_follow_the_size_of_the_variant(): void
    {
        $this->assertSame(['nota'], $this->keys($this->single));
        $this->assertSame(['cor_1', 'cor_2', 'nota'], $this->keys($this->set));
        // Sem variante (o backoffice, o rotulo de uma encomenda): todos.
        $this->assertSame(['cor_1', 'cor_2', 'nota'], $this->keys(null));
    }

    public function test_the_same_size_written_differently_still_matches(): void
    {
        $this->product->update(['personalization_fields' => [$this->colour('cor_1', [' conjunto DE 3 '])]]);

        $this->assertSame([], $this->keys($this->single));
        $this->assertSame(['cor_1'], $this->keys($this->set));
    }

    public function test_a_size_that_no_longer_exists_shows_the_field_everywhere(): void
    {
        $this->set->update(['size_label' => 'Trio']);

        $this->assertSame(['cor_1', 'cor_2', 'nota'], $this->keys($this->single));
        $this->assertSame(['cor_1', 'cor_2', 'nota'], $this->keys($this->set->refresh()));
    }

    public function test_archiving_the_set_does_not_push_its_fields_to_the_single_piece(): void
    {
        $this->set->update(['active' => false]);

        $this->assertSame(['nota'], $this->keys($this->single));
    }

    public function test_the_cart_ignores_the_fields_of_another_size(): void
    {
        // Obrigatorios no conjunto, e nem por isso travam a peca sozinha.
        $cart = app(CartService::class)->add(null, $this->single, 1, ['cor_1' => 'Bege', 'nota' => 'olá']);

        $this->assertSame(['nota' => 'olá'], $cart->items()->sole()->personalization);
        $this->assertSame(0, app(CartQuoter::class)->quote($cart)->lines[0]->surchargeCents);
    }

    public function test_the_set_still_asks_and_charges(): void
    {
        $cart = app(CartService::class)->add(null, $this->set, 1, ['cor_1' => 'Bege', 'cor_2' => 'Bege']);

        $this->assertSame(['cor_1' => 'Bege', 'cor_2' => 'Bege'], $cart->items()->sole()->personalization);
        $this->assertSame(200, app(CartQuoter::class)->quote($cart)->lines[0]->surchargeCents);

        $this->expectException(ValidationException::class);
        app(CartService::class)->add(null, $this->set, 1, ['cor_1' => 'Bege']);
    }

    public function test_a_cart_saved_before_the_rule_is_quoted_clean(): void
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->for($this->single)->state(['qty' => 1])
            ->personalised(['cor_1' => 'Bege', 'campo_apagado' => 'x'])->create();

        $line = app(CartQuoter::class)->quote($cart)->lines[0];

        // So saem os campos de outro tamanho; o que o produto ja nao tem fica
        // como sempre ficou.
        $this->assertSame(['campo_apagado' => 'x'], $line->personalization);
        $this->assertSame(0, $line->surchargeCents);
    }

    public function test_the_sizes_are_read_once_per_product_however_many_lines(): void
    {
        $cart = Cart::factory()->create();
        foreach (['Bege', 'Verde'] as $colour) {
            CartItem::factory()->for($cart)->for($this->set)->state(['qty' => 1])
                ->personalised(['cor_1' => $colour, 'cor_2' => $colour])->create();
        }
        CartItem::factory()->for($cart)->for($this->single)->state(['qty' => 1])->create();

        DB::enableQueryLog();
        CartPresenter::make($cart->fresh());
        $sizes = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], '"size_label" is not null'));

        $this->assertCount(1, $sizes);
    }

    public function test_correcting_a_line_offers_only_its_fields(): void
    {
        $cart = app(CartService::class)->add(null, $this->single, 1, []);
        $edit = CartPresenter::make($cart)['lines'][0]['personalizationEdit'];

        $this->assertSame(['nota'], array_column($edit['fields'], 'key'));

        app(CartService::class)->setPersonalization($cart, $cart->items()->sole(), ['cor_1' => 'Bege', 'nota' => 'olá']);

        $this->assertSame(['nota' => 'olá'], $cart->items()->sole()->personalization);
    }

    public function test_a_gift_of_another_size_does_not_ask_for_the_colours(): void
    {
        $this->product->update(['personalization_fields' => [$this->colour('cor_1', [self::SET])]]);
        $campaign = GiftCampaign::factory()->create();
        $tier = $campaign->tiers()->create(['min_cents' => 1000]);
        $tier->variants()->attach($this->single);

        // Sem nada para preencher, a unica opcao escolhe-se sozinha.
        $offer = app(GiftResolver::class)->resolve(Cart::factory()->create(), 2000, []);

        $this->assertNotNull($offer);
        $this->assertFalse($offer->needsChoice);
        $this->assertNull($offer->line?->personalization);

        $tier->variants()->sync([$this->set->id]);

        $this->assertTrue(app(GiftResolver::class)->resolve(Cart::factory()->create(), 2000, [])->needsChoice);
    }

    public function test_a_conversation_keeps_only_the_fields_of_its_variant(): void
    {
        Mail::fake();
        $data = [
            'type' => 'interest', 'name' => 'Rita', 'email' => 'rita@example.com', 'message' => 'Olá', 'locale' => 'pt',
            'product_id' => $this->product->id, 'personalization' => ['cor_1' => 'Bege', 'nota' => 'olá'],
        ];

        app(ConversationService::class)->open([...$data, 'variant_id' => $this->single->id]);
        app(ConversationService::class)->open([...$data, 'variant_id' => $this->set->id]);

        $this->assertSame(
            [['nota' => 'olá'], ['cor_1' => 'Bege', 'nota' => 'olá']],
            Conversation::query()->orderBy('id')->get()->pluck('personalization')->all(),
        );
    }

    public function test_the_product_page_says_which_variants_each_field_belongs_to(): void
    {
        $product = Product::query()->with(ProductDetail::with())->findOrFail($this->product->id);
        $fields = ProductDetail::make($product, 'pt', true)['personalization']['fields'];

        $this->assertSame([$this->set->id], $fields[0]['variantIds']);
        $this->assertNull($fields[2]['variantIds']);
    }
}
