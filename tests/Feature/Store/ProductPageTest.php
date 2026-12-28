<?php

namespace Tests\Feature\Store;

use App\Models\Category;
use App\Models\Color;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductReview;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Store\ProductDetail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

class ProductPageTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
    }

    private function vaso(array $attributes = []): Product
    {
        $category = Category::factory()->create(['name' => 'Vasos', 'slug' => 'vasos']);
        $product = Product::factory()->create([
            'name' => 'Vaso Ondas',
            'slug' => 'vaso-ondas',
            'category_id' => $category->id,
            'description' => '<p>Um vaso.</p>',
            'production_time_days' => 5,
        ] + $attributes);

        $blue = Color::factory()->create(['is_active' => true, 'name' => 'Azul']);
        $red = Color::factory()->create(['is_active' => true, 'name' => 'Vermelho']);

        Variant::factory()->for($product)->isDefault()->create(['color_id' => $blue->id, 'price_cents' => 1500, 'stock' => 3, 'length_mm' => 120]);
        Variant::factory()->for($product)->create(['color_id' => $red->id, 'price_cents' => 1800, 'stock' => 0]);
        Variant::factory()->for($product)->create(['active' => false]);

        return $product;
    }

    public function test_the_product_page_renders_the_template_with_the_product(): void
    {
        $this->vaso();

        $this->get('/produtos/vaso-ondas')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('store/page')
            ->where('page.key', 'product')
            ->where('page.title', 'Vaso Ondas')
            ->where('page.blocks.0.children.0.type', 'breadcrumb')
            ->where('page.blocks.0.children.0.data.items.1.label', 'Vasos')
            ->where('page.blocks.1.children.0.type', 'product_main')
            ->where('product.name', 'Vaso Ondas')
            ->where('product.price', ['from' => 1500, 'to' => 1800, 'compareAt' => null, 'varies' => true])
            ->where('product.availability', 'ready')
            ->has('product.variants', 2)
            ->has('product.colors', 2)
            ->where('product.variants.0.ready', true)
            ->where('product.variants.1.ready', false)
            ->where('product.variants.0.specs', ['length' => 120])
            ->where('product.preview', false));
    }

    public function test_no_internal_data_reaches_the_product_page(): void
    {
        $this->vaso();

        $this->get('/produtos/vaso-ondas')->assertInertia(function (Assert $page): void {
            $keys = implode(' ', array_keys(Arr::dot($page->toArray()['props']['product'])));

            foreach (['stock', 'cost', 'wholesale', 'filament', 'printing', 'labor', 'sku', 'vat'] as $internal) {
                $this->assertStringNotContainsString($internal, $keys);
            }
        });
    }

    /** O `buy` de quem não pode comprar: sem nada que se pareça com stock. */
    private const OFF = ['ok' => false, 'mode' => null, 'maxQty' => null, 'ready' => 0];

    private function shopMode(string $mode): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, $mode);
    }

    public function test_each_variant_says_whether_it_can_be_bought(): void
    {
        $this->fakeStripe();
        $this->shopMode('on');
        $this->vaso();

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.shop', true)
            ->where('product.orderLeadDays', null)
            ->where('product.variants.0.buy', ['ok' => true, 'mode' => 'in_stock', 'maxQty' => 3, 'ready' => 3])
            ->where('product.variants.1.buy', ['ok' => false, 'mode' => null, 'maxQty' => 0, 'ready' => 0]));

        Product::query()->where('slug', 'vaso-ondas')->update(['allow_backorder' => true]);

        // Com encomenda, o stock deixa de ser o teto; o que está pronto
        // continua a dizer-se, para avisar antes de passar a encomenda.
        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.buy', ['ok' => true, 'mode' => 'in_stock', 'maxQty' => null, 'ready' => 3])
            ->where('product.orderLeadDays', [5, 7]));

        Product::query()->where('slug', 'vaso-ondas')->update(['fulfillment_mode' => 'made_to_order']);

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.buy', ['ok' => true, 'mode' => 'made_to_order', 'maxQty' => null, 'ready' => 0]));

        Product::query()->where('slug', 'vaso-ondas')->update(['fulfillment_mode' => 'custom']);

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.buy', self::OFF));
    }

    /** Uma escultura por encomenda: 4 h por peça, 2 por prato, 1 dia de base. */
    private function escultura(): Product
    {
        $product = Product::factory()->madeToOrder()->create([
            'name' => 'Escultura',
            'slug' => 'escultura',
            'production_time_days' => 1,
        ]);
        Variant::factory()->for($product)->isDefault()->create(['printing_time_minutes' => 240, 'pieces_per_plate' => 2]);

        return $product;
    }

    public function test_each_variant_carries_its_lead_per_quantity(): void
    {
        $this->fakeStripe();
        $this->shopMode('on');
        $this->escultura();

        $this->get('/produtos/escultura')->assertInertia(fn (Assert $page) => $page
            ->has('product.variants.0.leadByQty', 20)
            ->where('product.variants.0.leadByQty.0', [1, 3])
            ->where('product.variants.0.leadByQty.9', [5, 7])
            ->where('product.leadDays', [1, 3]));
    }

    public function test_beyond_the_stock_the_lead_is_that_of_the_whole_quantity(): void
    {
        // Pronta a enviar, com encomenda: acima das 3 em stock a linha passa
        // toda a encomenda, e o aviso do seletor lê o prazo dessa quantidade.
        $this->fakeStripe();
        $this->shopMode('on');
        $product = Product::factory()->create([
            'slug' => 'escultura',
            'production_time_days' => 1,
            'allow_backorder' => true,
        ]);
        Variant::factory()->for($product)->isDefault()->create(['stock' => 3, 'printing_time_minutes' => 240, 'pieces_per_plate' => 2]);

        $this->get('/produtos/escultura')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.buy.ready', 3)
            ->where('product.variants.0.leadByQty.3', [2, 4])
            ->where('product.variants.0.leadByQty.9', [5, 7])
            ->where('product.orderLeadDays', [1, 3]));
    }

    public function test_a_bigger_variant_carries_its_own_lead_for_one_piece(): void
    {
        // A página diz o prazo da predefinida (S: 1 h, 4 por prato). O XL
        // leva 12 h numa peça só, mais do que um dia de 10 h: o seletor tem de
        // receber o prazo dele já com uma peça, como o carrinho o vai dizer.
        $this->fakeStripe();
        $this->shopMode('on');
        $product = Product::factory()->madeToOrder()->create(['slug' => 'escultura', 'production_time_days' => 3]);
        Variant::factory()->for($product)->isDefault()->create(['size_label' => 'S', 'printing_time_minutes' => 60, 'pieces_per_plate' => 4]);
        Variant::factory()->for($product)->create(['size_label' => 'XL', 'printing_time_minutes' => 720, 'pieces_per_plate' => 1]);

        $this->get('/produtos/escultura')->assertInertia(fn (Assert $page) => $page
            ->where('product.leadDays', [3, 5])
            ->where('product.variants.0.leadByQty.0', [3, 5])
            ->where('product.variants.1.leadByQty.0', [4, 6]));
    }

    public function test_lead_per_quantity_is_hidden_when_the_shop_is_closed(): void
    {
        $this->fakeStripe();
        $this->escultura();

        $this->get('/produtos/escultura')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.shop', false)
            ->where('product.variants.0.leadByQty', null));
    }

    public function test_with_buying_off_the_page_carries_no_buying_data(): void
    {
        $this->fakeStripe();
        $this->vaso();

        // Desligadas (o valor por omissão): como sempre foi, sem stock.
        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.shop', false)
            ->where('product.variants.0.buy', self::OFF)
            ->where('product.variants.1.buy', self::OFF)
            ->where('product.orderLeadDays', null));

        // E sem perguntar nada à base de dados.
        $product = Product::query()->where('slug', 'vaso-ondas')->with(ProductDetail::with())->firstOrFail();
        DB::enableQueryLog();
        ProductDetail::make($product, 'pt');
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_in_staff_mode_only_the_admin_gets_the_buying_data(): void
    {
        $this->fakeStripe();
        $this->shopMode('staff');
        $this->vaso();

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.shop', false)
            ->where('product.variants.0.buy', self::OFF));

        $this->actingAs(User::factory()->admin()->create())
            ->get('/produtos/vaso-ondas')
            ->assertInertia(fn (Assert $page) => $page
                ->where('storefront.shop', true)
                ->where('product.variants.0.buy', ['ok' => true, 'mode' => 'in_stock', 'maxQty' => 3, 'ready' => 3]));
    }

    public function test_products_not_on_sale_are_only_previewed_by_the_admin(): void
    {
        $this->vaso(['status' => 'draft']);

        $this->get('/produtos/vaso-ondas')->assertNotFound();

        $this->actingAs(User::factory()->admin()->create())
            ->get('/produtos/vaso-ondas')
            ->assertOk()
            ->assertSee('<meta name="robots" content="noindex">', false)
            ->assertInertia(fn (Assert $page) => $page->where('product.preview', true));
    }

    public function test_links_follow_the_language(): void
    {
        $this->vaso();

        $this->get('/fr/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.href', '/fr/produtos/vaso-ondas')
            ->where('product.category.href', '/fr/categoria/vasos')
            ->where('page.blocks.0.children.0.data.items.0', ['label' => 'Catalogue', 'href' => '/fr/produtos']));
    }

    public function test_choice_options_are_sent_translated(): void
    {
        $this->vaso(['personalization_fields' => [
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => false, 'maxLength' => 40],
            ['key' => 'letra', 'label' => 'Letra', 'type' => 'choice', 'required' => true, 'options' => [
                ['value' => 'Redonda', 'label_i18n' => ['en' => 'Rounded']],
                ['value' => 'Quadrada', 'label_i18n' => []],
            ]],
        ]]);

        $this->get('/en/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.personalization.fields.1.type', 'choice')
            ->where('product.personalization.fields.1.options.0', ['value' => 'Redonda', 'label' => 'Rounded'])
            ->where('product.personalization.fields.1.options.1', ['value' => 'Quadrada', 'label' => 'Quadrada']));

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.personalization.fields.1.options.0.label', 'Redonda'));
    }

    public function test_a_legacy_field_without_type_renders_as_text(): void
    {
        $this->vaso(['personalization_fields' => [
            ['key' => 'nome', 'label' => 'Nome'],
        ]]);

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.personalization.fields.0.type', 'text')
            ->where('product.personalization.fields.0.options', []));
    }

    public function test_a_note_field_reaches_the_page_with_its_ceiling(): void
    {
        $this->vaso(['personalization_fields' => [
            ['key' => 'nota', 'label' => 'Nota', 'type' => 'note'],
        ]]);

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.personalization.fields.0.type', 'note')
            ->where('product.personalization.fields.0.maxLength', 200));
    }

    public function test_seo_tags_and_structured_data(): void
    {
        $this->vaso(['seo_description' => 'O vaso mais bonito.']);

        $html = $this->get('/produtos/vaso-ondas')->getContent();

        $this->assertStringContainsString('<meta name="description" content="O vaso mais bonito.">', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/produtos/vaso-ondas').'">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="en" href="'.url('/en/produtos/vaso-ondas').'">', $html);
        $this->assertStringContainsString('<link rel="alternate" hreflang="x-default" href="'.url('/produtos/vaso-ondas').'">', $html);
        $this->assertStringContainsString('<meta property="og:type" content="product">', $html);
        $this->assertStringContainsString('"@type":"BreadcrumbList"', $html);
    }

    /**
     * Sem descricao SEO, a do produto em texto: cada bloco (titulo, paragrafo,
     * item de lista) separado do seguinte por um espaco, e nao "FloresProtege";
     * as entidades ja como caracteres, para o Blade e o JSON nao as escaparem
     * duas vezes. Etiquetas dentro da frase (o negrito) nao ganham espaco.
     */
    public function test_the_description_excerpt_keeps_blocks_apart(): void
    {
        $this->vaso()->update(['description' => '<h3>🌸 Vaso Ondas</h3><p>Protege as <strong>tuas</strong> plantas!</p><ul><li><p>Sala &amp; quarto.</p></li></ul>']);

        $html = $this->get('/produtos/vaso-ondas')->getContent();

        $this->assertStringContainsString('<meta name="description" content="🌸 Vaso Ondas Protege as tuas plantas! Sala &amp; quarto.">', $html);
        // O JSON-LD sai com JSON_HEX_AMP: o "&" vai como escape unicode (e nao &amp;).
        $this->assertStringContainsString('"description":"🌸 Vaso Ondas Protege as tuas plantas! Sala \\u0026 quarto."', $html);
    }

    /**
     * Com varias variantes, um ProductGroup com uma Offer por variante (o
     * formato do Google para variantes): o preco exato de cada uma, e nao um
     * intervalo, e o endereco que abre a pagina nela.
     */
    public function test_variants_are_a_product_group_with_one_offer_each(): void
    {
        $product = $this->vaso();
        [$blue, $red] = $product->variants()->where('active', true)->orderByDesc('is_default')->orderBy('id')->get()->all();

        $schema = $this->productSchema($this->get('/produtos/vaso-ondas')->getContent());

        $this->assertSame('ProductGroup', $schema['@type']);
        $this->assertSame((string) $product->id, $schema['productGroupID']);
        $this->assertSame(['https://schema.org/color'], $schema['variesBy']);
        $this->assertCount(2, $schema['hasVariant']);

        $this->assertSame('Vaso Ondas - Azul', $schema['hasVariant'][0]['name']);
        $this->assertSame($blue->sku, $schema['hasVariant'][0]['sku']);
        $this->assertSame('Azul', $schema['hasVariant'][0]['color']);
        $offer = $schema['hasVariant'][0]['offers'];
        $this->assertSame([
            '@type' => 'Offer',
            'url' => url('/produtos/vaso-ondas').'?variante='.$blue->id,
            'price' => '15.00',
            'priceCurrency' => 'EUR',
            'itemCondition' => 'https://schema.org/NewCondition',
            'availability' => 'https://schema.org/InStock',
        ], array_diff_key($offer, ['shippingDetails' => true]));

        $this->assertSame('18.00', $schema['hasVariant'][1]['offers']['price']);
        $this->assertSame('https://schema.org/OutOfStock', $schema['hasVariant'][1]['offers']['availability']);
        $this->assertArrayNotHasKey('offers', $schema);
        $this->assertSame($red->sku, $schema['hasVariant'][1]['sku']);
    }

    public function test_a_single_variant_is_a_product_with_its_offer(): void
    {
        $product = Product::factory()->create(['name' => 'Porta-chaves', 'slug' => 'porta-chaves', 'fulfillment_mode' => 'made_to_order']);
        $variant = Variant::factory()->for($product)->isDefault()->create(['price_cents' => 990]);

        $schema = $this->productSchema($this->get('/produtos/porta-chaves')->getContent());

        $this->assertSame('Product', $schema['@type']);
        $this->assertSame($variant->sku, $schema['sku']);
        $this->assertSame('9.90', $schema['offers']['price']);
        $this->assertSame(url('/produtos/porta-chaves'), $schema['offers']['url']);
        // Feita por encomenda pode sempre comprar-se: InStock, que o
        // MadeToOrder nao esta na lista que o Google aceita.
        $this->assertSame('https://schema.org/InStock', $schema['offers']['availability']);
        $this->assertArrayNotHasKey('hasVariant', $schema);
    }

    /**
     * As estrelas no resultado do Google: so as avaliacoes aprovadas, as que
     * a pagina mostra.
     */
    public function test_approved_reviews_become_the_aggregate_rating(): void
    {
        $product = $this->vaso();

        $this->assertArrayNotHasKey('aggregateRating', $this->productSchema($this->get('/produtos/vaso-ondas')->getContent()));

        foreach ([['approved', 5], ['approved', 4], ['pending', 1]] as [$status, $rating]) {
            ProductReview::query()->create([
                'order_id' => Order::factory()->paid()->create()->id,
                'product_id' => $product->id,
                'rating' => $rating,
                'status' => $status,
            ]);
        }

        $this->assertSame([
            '@type' => 'AggregateRating',
            'ratingValue' => 4.5,
            'ratingCount' => 2,
            'bestRating' => 5,
            'worstRating' => 1,
        ], $this->productSchema($this->get('/produtos/vaso-ondas')->getContent())['aggregateRating']);
    }

    /**
     * @return array<string, mixed>
     */
    private function productSchema(string $html): array
    {
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $matches);

        foreach ($matches[1] as $json) {
            $schema = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            if (in_array($schema['@type'] ?? null, ['Product', 'ProductGroup'], true)) {
                return $schema;
            }
        }

        $this->fail('A pagina nao tem o produto em JSON-LD.');
    }

    /**
     * So valores de disponibilidade que o Google aceita numa listagem de
     * produto (verificacao de SEO de 2026-12-24): sem stock mas com encomenda
     * aceite e BackOrder, nunca MadeToOrder.
     */
    public function test_availability_only_uses_values_google_accepts(): void
    {
        $this->vaso(['allow_backorder' => true]);

        $html = $this->get('/produtos/vaso-ondas')->getContent();
        $schema = $this->productSchema($html);

        $this->assertSame('https://schema.org/BackOrder', $schema['hasVariant'][1]['offers']['availability']);
        $this->assertStringNotContainsString('MadeToOrder', $html);
    }

    /**
     * Cada variante leva a sua fotografia (a da variante, senao a da cor,
     * senao a principal): o Google exige `image` em cada Product.
     */
    public function test_each_variant_carries_an_image(): void
    {
        $product = $this->vaso();
        [$blue, $red] = $product->variants()->where('active', true)->orderByDesc('is_default')->orderBy('id')->get()->all();
        ProductImage::query()->create(['product_id' => $product->id, 'path' => 'products/principal.jpg', 'is_primary' => true, 'sort_order' => 0]);
        ProductImage::query()->create(['product_id' => $product->id, 'color_id' => $red->color_id, 'path' => 'products/vermelho.jpg', 'sort_order' => 1]);

        $schema = $this->productSchema($this->get('/produtos/vaso-ondas')->getContent());

        $this->assertStringEndsWith('products/principal.jpg', $schema['image'][0]);
        $this->assertStringEndsWith('products/principal.jpg', $schema['hasVariant'][0]['image'][0]);
        $this->assertStringEndsWith('products/vermelho.jpg', $schema['hasVariant'][1]['image'][0]);
        $this->assertStringStartsWith('http', $schema['hasVariant'][1]['image'][0]);
    }

    /**
     * Os portes da montra em cada oferta: a taxa nacional abaixo do limite
     * dos portes gratis, zero a partir dele, so para Portugal.
     */
    public function test_offers_declare_the_store_shipping(): void
    {
        config(['shop.shipping.national_cents' => 450, 'shop.shipping.free_above_cents' => 1700]);
        $this->vaso();

        $schema = $this->productSchema($this->get('/produtos/vaso-ondas')->getContent());
        $cheap = $schema['hasVariant'][0]['offers']['shippingDetails'];
        $free = $schema['hasVariant'][1]['offers']['shippingDetails'];

        $this->assertSame('OfferShippingDetails', $cheap['@type']);
        $this->assertSame(['@type' => 'MonetaryAmount', 'value' => '4.50', 'currency' => 'EUR'], $cheap['shippingRate']);
        $this->assertSame(['@type' => 'DefinedRegion', 'addressCountry' => 'PT'], $cheap['shippingDestination']);
        $this->assertSame('0.00', $free['shippingRate']['value']);
    }

    /**
     * O tempo de producao so conta para quem espera por ela: com stock, o
     * prazo e o que a pagina e o carrinho dizem (ProductDetail::READY_DAYS),
     * mesmo que o produto tenha dias de producao declarados.
     */
    public function test_a_variant_in_stock_does_not_declare_the_production_time(): void
    {
        $this->vaso(['allow_backorder' => true]);

        $schema = $this->productSchema($this->get('/produtos/vaso-ondas')->getContent());
        $ready = $schema['hasVariant'][0]['offers']['shippingDetails']['deliveryTime']['handlingTime'];
        $toMake = $schema['hasVariant'][1]['offers']['shippingDetails']['deliveryTime']['handlingTime'];

        $this->assertSame([1, 2], [$ready['minValue'], $ready['maxValue']]);
        $this->assertSame([5, 7], [$toMake['minValue'], $toMake['maxValue']]);
    }

    public function test_custom_pieces_have_no_price_in_structured_data(): void
    {
        $this->vaso(['fulfillment_mode' => 'custom']);

        $html = $this->get('/produtos/vaso-ondas')->getContent();

        $schema = $this->productSchema($html);
        $this->assertSame('Product', $schema['@type']);
        $this->assertArrayNotHasKey('offers', $schema);
        $this->assertArrayNotHasKey('hasVariant', $schema);
    }

    public function test_structured_data_cannot_break_out_of_its_script(): void
    {
        $this->vaso(['description' => '<p>x</p></script><script>alert(1)</script>']);

        $html = $this->get('/produtos/vaso-ondas')->getContent();

        $this->assertStringNotContainsString('</script><script>alert(1)', $html);
    }

    public function test_a_choice_named_after_a_shop_colour_brings_its_hex(): void
    {
        Color::factory()->create(['name' => 'Rosa', 'hex_color' => '#FFAACC']);
        $this->vaso(['personalization_fields' => [
            ['key' => 'letras', 'label' => 'Cor das letras', 'type' => 'choice', 'required' => true, 'options' => [
                ['value' => 'rosa'], ['value' => 'À tua escolha'],
            ]],
        ]]);

        $this->get('/produtos/vaso-ondas')->assertInertia(fn (Assert $page) => $page
            ->where('product.personalization.fields.0.options.0', ['value' => 'rosa', 'label' => 'rosa', 'hex' => '#FFAACC'])
            ->where('product.personalization.fields.0.options.1', ['value' => 'À tua escolha', 'label' => 'À tua escolha']));
    }

    public function test_unknown_products_are_not_found(): void
    {
        $this->get('/produtos/nao-existe')->assertNotFound();
    }
}
