<?php

namespace Tests\Feature\Admin;

use App\Models\Category;
use App\Models\Color;
use App\Models\Material;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ProductCrudTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        // A matriz precisa de cor E material: sao os dois eixos que definem uma
        // peca imprimivel.
        $this->material = Material::factory()->create();
    }

    /**
     * O destino de quem acaba de criar um produto: a pagina dele.
     *
     * Criar e so o principio — faltam as fotografias, os tempos do slicer e os
     * precos de cada variante. Mandar de volta para a listagem era fechar a
     * porta na cara de quem ainda tem trabalho para fazer ali dentro.
     */
    private function pageOfTheNewProduct(): string
    {
        return route('admin.produtos.edit', Product::query()->latest('id')->firstOrFail());
    }

    /**
     * @return array<string, mixed>
     */
    private function validPayload(): array
    {
        return [
            'name' => 'Caixa Âmbar',
            'category_id' => null,
            'description' => 'Caixa impressa em PLA.',
            'status' => 'active',
            'featured' => true,
            'vat_rate' => 23,
            'fulfillment_mode' => 'made_to_order',
            'production_time_days' => 3,
            'allow_backorder' => false,
            'max_open_production_qty' => 10,
        ];
    }

    /**
     * A matriz do modal, ja com os dois precos que ela exige — os testes que
     * nao falam de precos passam so os eixos e nao repetem o molde.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function matrix(array $overrides = []): array
    {
        return [
            'color_ids' => [],
            'material_ids' => [],
            'sizes' => [],
            'normal_price' => '29.00',
            'wholesale_price' => '21.00',
            ...$overrides,
        ];
    }

    public function test_index_lists_products(): void
    {
        Product::query()->create([
            'name' => 'Vaso Espiral',
            'slug' => 'vaso-espiral',
            'status' => 'active',
            'fulfillment_mode' => 'in_stock',
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.produtos.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/produtos/index')
                ->has('products.data', 1)
                ->where('products.data.0.name', 'Vaso Espiral'));
    }

    /**
     * A matriz esbate as cores impossiveis no cliente, e para isso precisa de
     * saber, por cor, em que filamentos ela existe. Sem isto o seletor deixava
     * escolher e so o servidor recusava.
     */
    public function test_the_page_tells_each_colour_which_filaments_it_has(): void
    {
        Material::factory()->create(['name' => 'PLA Silk']);
        Color::factory()->withMaterials($this->material)->create(['name' => 'Rosa']);

        $this->actingAs($this->admin)
            ->get(route('admin.produtos.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('colors.0.name', 'Rosa')
                // Os dois filamentos viajam, mas o rosa so declara um deles —
                // e e essa diferenca que esbate o silk no seletor.
                ->has('materials', 2)
                ->where('colors.0.materialIds', [$this->material->id]));
    }

    public function test_store_creates_product_with_ascii_slug(): void
    {
        $category = Category::query()->create(['name' => 'Decoração', 'slug' => 'decoracao']);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'category_id' => $category->id,
            ])
            ->assertRedirect($this->pageOfTheNewProduct());

        $this->assertDatabaseHas('products', [
            'name' => 'Caixa Âmbar',
            'slug' => 'caixa-ambar',
            'category_id' => $category->id,
            'fulfillment_mode' => 'made_to_order',
            'max_open_production_qty' => 10,
        ]);
    }

    public function test_store_generates_a_variant_per_colour_material_and_size(): void
    {
        $petg = Material::factory()->create();
        $colors = Color::factory()->count(3)->withMaterials([$this->material, $petg])->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => $colors->modelKeys(),
                    'material_ids' => [$this->material->id, $petg->id],
                    'sizes' => ['Pequeno', 'Grande'],
                ]),
            ])
            ->assertRedirect($this->pageOfTheNewProduct());

        $product = Product::query()->where('slug', 'vaso-ondulado')->sole();

        // 3 cores x 2 materiais x 2 tamanhos, com o molde (os precos) aplicado
        // a todas — o que difere entre variantes edita-se depois, uma a uma.
        $this->assertSame(12, $product->variants()->count());
        $this->assertSame(12, $product->variants()->where([
            'price_cents' => 2900,
            'wholesale_price_cents' => 2100,
        ])->count());

        // A gramagem e o tempo nao vem do modal: sao dados de producao e
        // nascem por preencher, na ficha de cada variante.
        $this->assertSame(12, $product->variants()
            ->whereNull('filament_weight_grams')
            ->whereNull('printing_time_minutes')
            ->count());

        // O stock entra sempre a zero: a primeira contagem tem de passar pelo
        // StockService para ficar registada como movimento.
        $this->assertSame(0, (int) $product->variants()->sum('stock'));
    }

    /**
     * Cada variante gerada aponta para os DOIS eixos. Sem o material, o custo
     * de producao dela ficava sem preco/kg de onde sair.
     */
    public function test_the_generated_variants_carry_the_material(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'material_ids' => [$this->material->id],
                ]),
            ]);

        $this->assertDatabaseHas('variants', [
            'color_id' => $color->id,
            'material_id' => $this->material->id,
        ]);
    }

    /**
     * Cor e material sao os dois eixos que definem uma peca imprimivel — que
     * tom, e em que filamento. Sem um deles nao ha matriz nenhuma.
     */
    public function test_a_matrix_without_materials_creates_no_variants(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'sizes' => ['Pequeno'],
                ]),
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('variants', 0);
    }

    public function test_a_matrix_without_colours_creates_no_variants(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'material_ids' => [$this->material->id],
                    'sizes' => ['Pequeno'],
                ]),
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('variants', 0);
    }

    /**
     * O par que o dono nao tem nao chega a nascer.
     *
     * Ha rosa em PLA e nao ha rosa em Silk. Escolher as duas cores e os dois
     * filamentos nao e um erro — e escolher EIXOS. O que sai e a interseccao:
     * tres variantes, e nao as quatro do cruzamento cego que isto era.
     */
    public function test_the_matrix_skips_a_pair_the_owner_does_not_have(): void
    {
        $silk = Material::factory()->create(['name' => 'PLA Silk']);
        $rosa = Color::factory()->withMaterials($this->material)->create(['name' => 'Rosa']);
        $preto = Color::factory()->withMaterials([$this->material, $silk])->create(['name' => 'Preto']);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => [$rosa->id, $preto->id],
                    'material_ids' => [$this->material->id, $silk->id],
                ]),
            ])
            ->assertSessionHasNoErrors();

        $product = Product::query()->where('slug', 'vaso-ondulado')->sole();

        $this->assertSame(3, $product->variants()->count());
        $this->assertDatabaseMissing('variants', [
            'color_id' => $rosa->id,
            'material_id' => $silk->id,
        ]);
    }

    /**
     * A numeracao nao guarda o lugar do par que caiu.
     *
     * O VariantSku::series() le a contagem UMA vez e numera dai em diante, por
     * isso tem de receber a matriz ja filtrada. Pedi-la sobre a matriz por
     * filtrar dava tres variantes com as referencias 1, 2 e 4 — um buraco no
     * catalogo que ninguem sabia explicar.
     */
    public function test_the_references_stay_contiguous_after_the_filter(): void
    {
        $silk = Material::factory()->create(['name' => 'PLA Silk']);
        $rosa = Color::factory()->withMaterials($this->material)->create(['name' => 'Rosa']);
        $preto = Color::factory()->withMaterials([$this->material, $silk])->create(['name' => 'Preto']);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => [$rosa->id, $preto->id],
                    'material_ids' => [$this->material->id, $silk->id],
                ]),
            ]);

        $product = Product::query()->where('slug', 'vaso-ondulado')->sole();

        $this->assertSame(
            ['VASO-ONDULADO-1', 'VASO-ONDULADO-2', 'VASO-ONDULADO-3'],
            $product->variants()->orderBy('id')->pluck('sku')->all(),
        );
    }

    /**
     * Quando NENHUM par sobrevive, a submissao e recusada em vez de gravar um
     * produto com a matriz vazia — que se gravava em silencio, e ninguem
     * percebia onde e que tinha perdido as variantes.
     */
    public function test_a_matrix_with_no_possible_pair_is_rejected(): void
    {
        $silk = Material::factory()->create(['name' => 'PLA Silk']);
        $rosa = Color::factory()->withMaterials($this->material)->create(['name' => 'Rosa']);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => [$rosa->id],
                    'material_ids' => [$silk->id],
                ]),
            ])
            ->assertSessionHasErrors('variants.color_ids');

        $this->assertDatabaseCount('variants', 0);
        $this->assertDatabaseMissing('products', ['slug' => 'vaso-ondulado']);
    }

    /**
     * Uma cor por declarar nao gera nada — nao se sabe em que filamento a
     * imprimir —, e a recusa diz isso em vez de deixar gravar um produto oco.
     */
    public function test_a_colour_with_no_declared_filament_generates_nothing(): void
    {
        $porDeclarar = Color::factory()->create(['name' => 'Rosa']);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => [$porDeclarar->id],
                    'material_ids' => [$this->material->id],
                ]),
            ])
            ->assertSessionHasErrors('variants.color_ids');

        $this->assertDatabaseCount('variants', 0);
    }

    /** Sem tamanhos, o produto cartesiano degenera num par cor x material. */
    public function test_a_matrix_without_sizes_generates_one_variant_per_pair(): void
    {
        $petg = Material::factory()->create();
        $colors = Color::factory()->count(2)->withMaterials([$this->material, $petg])->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => $colors->modelKeys(),
                    'material_ids' => [$this->material->id, $petg->id],
                ]),
            ]);

        $product = Product::query()->where('slug', 'vaso-ondulado')->sole();

        $this->assertSame(4, $product->variants()->count());
        $this->assertSame(0, $product->variants()->whereNotNull('size_label')->count());
    }

    public function test_the_matrix_prices_accept_a_decimal_comma(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                // Colados de outro lado com virgula, como o admin escreve. Os
                // tres campos, e nao so o do meio: a normalizacao corre sobre
                // o molde inteiro.
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'material_ids' => [$this->material->id],
                    'normal_price' => '29,50',
                    'wholesale_price' => '21,25',
                    'sale_price' => '24,90',
                ]),
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('variants', [
            'price_cents' => 2490,
            'compare_at_cents' => 2950,
            'wholesale_price_cents' => 2125,
        ]);
    }

    /**
     * Em promocao os dois precos trocam de lugar: `price_cents` passa a ser o
     * efectivo e `compare_at_cents` o riscado. E o VariantService quem o faz —
     * o molde limita-se a mandar os dois.
     */
    public function test_a_matrix_with_a_sale_price_swaps_the_two_columns(): void
    {
        $colors = Color::factory()->count(2)->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => $colors->modelKeys(),
                    'material_ids' => [$this->material->id],
                    'sale_price' => '24.90',
                ]),
            ])
            ->assertSessionHasNoErrors();

        $product = Product::query()->where('slug', 'vaso-ondulado')->sole();

        $this->assertSame(2, $product->variants()->where([
            'price_cents' => 2490,
            'compare_at_cents' => 2900,
        ])->count());
    }

    /** Sem promocao nao ha nada para riscar na montra. */
    public function test_a_matrix_without_a_sale_price_leaves_nothing_struck_through(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'material_ids' => [$this->material->id],
                ]),
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('variants', [
            'price_cents' => 2900,
            'compare_at_cents' => null,
        ]);
    }

    public function test_store_numbers_the_generated_references_in_sequence(): void
    {
        $colors = Color::factory()->count(2)->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => $colors->modelKeys(),
                    'material_ids' => [$this->material->id],
                ]),
            ]);

        $product = Product::query()->where('slug', 'vaso-ondulado')->sole();

        $this->assertSame(
            ['VASO-ONDULADO-1', 'VASO-ONDULADO-2'],
            $product->variants()->orderBy('id')->pluck('sku')->all(),
        );

        // Sem tamanhos ha uma variante por cor, e nenhuma leva rotulo.
        $this->assertSame(0, $product->variants()->whereNotNull('size_label')->count());
    }

    public function test_the_first_generated_variant_is_the_default_one(): void
    {
        $colors = Color::factory()->count(3)->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'variants' => $this->matrix([
                    'color_ids' => $colors->modelKeys(),
                    'material_ids' => [$this->material->id],
                ]),
            ]);

        $product = Product::query()->where('slug', 'vaso-ondulado')->sole();

        // Uma e uma so: duas defaults tornavam indeterminado o preco da montra.
        $this->assertSame(1, $product->variants()->where('is_default', true)->count());
        $this->assertSame(
            $product->variants()->orderBy('id')->value('id'),
            $product->variants()->where('is_default', true)->value('id'),
        );
    }

    public function test_store_without_a_matrix_creates_no_variants(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'name' => 'Vaso ondulado',
                'status' => 'draft',
            ])
            ->assertSessionHasNoErrors();

        // O rascunho guardado sem cores nenhumas — o preco so e exigido quando
        // ha matriz para o gastar.
        $this->assertSame(0, Product::query()->where('slug', 'vaso-ondulado')->sole()->variants()->count());
    }

    public function test_a_matrix_without_a_price_is_rejected(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'material_ids' => [$this->material->id],
                    'normal_price' => '',
                ]),
            ])
            ->assertSessionHasErrors('variants.normal_price');

        // Sem esta regra as variantes nasciam todas a zero euros e vendaveis.
        $this->assertDatabaseCount('variants', 0);
    }

    /**
     * Obrigatorio ao contrario da ficha da variante, onde e opcional: um
     * produto que nasce sem preco de revenda chega as encomendas manuais sem
     * nada que se lhe aplique, e ninguem volta atras para o preencher.
     */
    public function test_a_matrix_without_a_wholesale_price_is_rejected(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'material_ids' => [$this->material->id],
                    'wholesale_price' => '',
                ]),
            ])
            ->assertSessionHasErrors('variants.wholesale_price');

        $this->assertDatabaseCount('variants', 0);
    }

    /**
     * Uma "promocao" igual ou acima do preco normal riscaria na montra um valor
     * mais baixo do que o pedido — anuncio de aumento em vez de desconto. A
     * mesma regra da ficha da variante, para o molde nao gerar variantes que
     * ela recusaria.
     */
    public function test_a_matrix_sale_price_above_the_normal_one_is_rejected(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'material_ids' => [$this->material->id],
                    'sale_price' => '29.00',
                ]),
            ])
            ->assertSessionHasErrors('variants.sale_price');

        $this->assertDatabaseCount('variants', 0);
    }

    /** Acima do que o cliente final paga nao e revenda. */
    public function test_a_matrix_wholesale_price_above_the_sale_price_is_rejected(): void
    {
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                // 21,00 cabe debaixo dos 29,00 normais, mas nao dos 19,90 que
                // o cliente passa a pagar em promocao.
                'variants' => $this->matrix([
                    'color_ids' => [$color->id],
                    'material_ids' => [$this->material->id],
                    'sale_price' => '19.90',
                ]),
            ])
            ->assertSessionHasErrors('variants.wholesale_price');

        $this->assertDatabaseCount('variants', 0);
    }

    public function test_update_ignores_a_matrix_smuggled_into_the_payload(): void
    {
        $product = Product::factory()->create();
        $color = Color::factory()->withMaterials($this->material)->create();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'variants' => $this->matrix([
                'color_ids' => [$color->id],
                'material_ids' => [$this->material->id],
            ]),
        ]);

        // A matriz so existe na criacao: senao cada correccao ao nome do
        // produto criava variantes novas por baixo.
        $this->assertSame(0, $product->variants()->count());
    }

    /**
     * O modal so manda `images` a criar — mas a defesa esta no
     * UpdateProductRequest, nao no browser.
     */
    public function test_update_ignores_images_smuggled_into_the_payload(): void
    {
        Storage::fake('public');

        $product = Product::factory()->create();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'images' => [UploadedFile::fake()->image('a.jpg', 800, 800)],
        ]);

        // Senao cada correccao ao nome do produto acumulava mais uma copia da
        // mesma foto na galeria.
        $this->assertSame(0, $product->images()->count());
        Storage::disk('public')->assertDirectoryEmpty('products');
    }

    /**
     * As fotografias viajam no mesmo pedido que cria o produto: nao ha para
     * onde as enviar antes disso — o ImageService precisa de um Product, e o
     * indice parcial product_images_one_primary_per_product exige que a
     * primeira de um produto seja a principal.
     */
    public function test_store_saves_the_photos_that_came_with_the_product(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'images' => [
                    UploadedFile::fake()->image('frente.jpg', 800, 800),
                    UploadedFile::fake()->image('verso.jpg', 800, 800),
                ],
            ])
            ->assertRedirect($this->pageOfTheNewProduct());

        $product = Product::query()->where('name', 'Caixa Âmbar')->firstOrFail();
        $images = $product->images()->orderBy('sort_order')->get();

        $this->assertCount(2, $images);
        $this->assertTrue($images[0]->is_primary);
        $this->assertFalse($images[1]->is_primary);
        $this->assertSame([1, 2], $images->pluck('sort_order')->all());

        foreach ($images as $image) {
            Storage::disk('public')->assertExists($image->path);
        }
    }

    /**
     * O caminho sem fotografias e o normal, e continua a ser um pedido JSON —
     * o Inertia so passa a multipart quando ha mesmo ficheiros.
     */
    public function test_store_creates_the_product_without_any_photo(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), $this->validPayload())
            ->assertRedirect($this->pageOfTheNewProduct());

        $this->assertDatabaseCount('product_images', 0);
    }

    public function test_store_rejects_a_file_that_is_not_an_image(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'images' => [UploadedFile::fake()->create('malware.php', 10, 'application/x-php')],
            ])
            ->assertSessionHasErrors('images.0');

        // O produto tambem nao nasce: a validacao corre antes do servico.
        $this->assertDatabaseCount('products', 0);
    }

    /**
     * O formulario voltou a ter pagina, mas com endereco em portugues como o
     * resto do backoffice (`/restaurar`, `/imagens`, `/variantes`). O `/edit`
     * em ingles que o `Route::resource` daria de borla nao e endereco desta
     * casa. Ver ProductFormPageTest para o que a pagina serve.
     */
    public function test_the_form_page_speaks_portuguese(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)
            ->get("/admin/produtos/{$product->id}/edit")
            ->assertNotFound();

        $this->actingAs($this->admin)
            ->get("/admin/produtos/{$product->id}/editar")
            ->assertOk();
    }

    public function test_store_rejects_invalid_fulfillment_mode_and_status(): void
    {
        $this->actingAs($this->admin)
            ->post(route('admin.produtos.store'), [
                ...$this->validPayload(),
                'status' => 'inexistente',
                'fulfillment_mode' => 'teleporte',
            ])
            ->assertSessionHasErrors(['status', 'fulfillment_mode']);
    }

    public function test_update_edits_product(): void
    {
        $product = Product::query()->create([
            'name' => 'Vaso Espiral',
            'slug' => 'vaso-espiral',
            'status' => 'draft',
            'fulfillment_mode' => 'in_stock',
        ]);

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'name' => 'Vaso Espiral XL',
        ]);

        // Sem `slug` no pedido, o endereco fica: pode andar partilhado. O
        // formulario manda sempre o atual; so vazio o gera do nome.
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'name' => 'Vaso Espiral XL',
            'slug' => 'vaso-espiral',
            'status' => 'active',
        ]);
    }

    public function test_the_form_saves_and_clears_the_market_price(): void
    {
        $this->actingAs($this->admin)->post(route('admin.produtos.store'), [
            ...$this->validPayload(),
            'market_price' => '22,90',
            'market_price_source' => 'LUME ALYQO 22,90',
        ])->assertSessionHasNoErrors();

        $product = Product::query()->where('name', 'Caixa Âmbar')->sole();
        $this->assertSame(2_290, $product->market_price_cents);
        $this->assertSame('LUME ALYQO 22,90', $product->market_price_source);

        // O formulario volta a mostra-lo em euros.
        $this->actingAs($this->admin)
            ->get(route('admin.produtos.edit', $product))
            ->assertInertia(fn (Assert $page) => $page
                ->where('editing.product.marketPrice', '22.90')
                ->where('editing.product.marketPriceSource', 'LUME ALYQO 22,90'));

        // Vazio tira a referencia: o browser manda null pelos dois campos.
        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'market_price' => null,
            'market_price_source' => null,
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertNull($product->market_price_cents);
        $this->assertNull($product->market_price_source);
    }

    public function test_a_market_price_must_be_a_non_negative_number(): void
    {
        $product = Product::factory()->create();

        foreach (['caro', '-1'] as $value) {
            $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
                ...$this->validPayload(),
                'market_price' => $value,
            ])->assertSessionHasErrors('market_price');
        }

        $this->assertNull($product->refresh()->market_price_cents);

        // Zero passa a validacao mas grava-se como "sem referencia".
        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'market_price' => '0',
        ])->assertSessionHasNoErrors();

        $this->assertNull($product->refresh()->market_price_cents);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function personalizationPayload(): array
    {
        return [
            ['label' => 'Nome', 'type' => 'text', 'required' => true, 'maxLength' => 12],
            ['label' => 'Letra', 'type' => 'choice', 'options' => [['value' => 'A'], ['value' => 'B']]],
        ];
    }

    public function test_it_saves_personalization_fields_and_surcharge(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => $this->personalizationPayload(),
            'personalization_surcharge' => '3,00',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame(300, $product->personalization_surcharge_cents);
        $this->assertSame(['nome', 'letra'], array_column($product->personalization_fields, 'key'));

        // O formulario volta a mostra-los, com a sobretaxa em euros.
        $this->actingAs($this->admin)
            ->get(route('admin.produtos.edit', $product))
            ->assertInertia(fn (Assert $page) => $page
                ->where('editing.product.personalizationSurcharge', '3.00')
                ->where('editing.product.personalizationFields.0.key', 'nome')
                ->where('editing.product.personalizationFields.1.options.1.value', 'B'));
    }

    public function test_stale_options_and_max_length_of_another_type_do_not_block_or_stick(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [
                ['label' => 'Nome', 'type' => 'text', 'maxLength' => 12, 'options' => [['value' => '']]],
                ['label' => 'Idade', 'type' => 'number', 'maxLength' => 30, 'options' => [['value' => 'A'], ['value' => 'A']]],
                ['label' => 'Letra', 'type' => 'choice', 'maxLength' => 30, 'options' => [['value' => 'A'], ['value' => 'B']]],
            ],
        ])->assertSessionHasNoErrors();

        $saved = $product->refresh()->personalization_fields;
        $this->assertArrayNotHasKey('options', $saved[0]);
        $this->assertSame(12, $saved[0]['maxLength']);
        $this->assertArrayNotHasKey('options', $saved[1]);
        $this->assertNull($saved[1]['maxLength']);
        $this->assertNull($saved[2]['maxLength']);
        $this->assertCount(2, $saved[2]['options']);
    }

    public function test_it_keeps_personalization_when_the_request_omits_it(): void
    {
        $product = Product::factory()->create();
        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => $this->personalizationPayload(),
            'personalization_surcharge' => '3',
        ])->assertSessionHasNoErrors();
        $before = $product->refresh()->personalization_fields;

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'name' => 'Outro nome',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame($before, $product->personalization_fields);
        $this->assertSame(300, $product->personalization_surcharge_cents);
    }

    public function test_it_clears_personalization_with_an_empty_list(): void
    {
        $product = Product::factory()->create();
        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => $this->personalizationPayload(),
            'personalization_surcharge' => '3',
        ])->assertSessionHasNoErrors();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [],
            'personalization_surcharge' => '',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame([], $product->personalization_fields);
        $this->assertNull($product->personalization_surcharge_cents);
    }

    public function test_it_drops_the_surcharge_when_only_notes_remain(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [['label' => 'Aviso', 'type' => 'note']],
            'personalization_surcharge' => '0',
        ])->assertSessionHasNoErrors();

        $this->assertNull($product->refresh()->personalization_surcharge_cents);
    }

    public function test_it_rejects_a_personalization_choice_field_without_options(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [['label' => 'Cor', 'type' => 'choice']],
        ])->assertSessionHasErrors('personalization_fields.0.options');

        $this->assertNull($product->refresh()->personalization_fields);
    }

    public function test_it_rejects_personalization_options_that_only_differ_by_spaces(): void
    {
        $product = Product::factory()->create();

        // O MCP nao passa pelo TrimStrings: "A" e "A " colapsariam no normalize.
        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [
                ['label' => '  Letra ', 'type' => 'choice', 'options' => [['value' => 'A'], ['value' => 'A ']]],
            ],
        ])->assertSessionHasErrors('personalization_fields.0.options.1.value');

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [
                ['label' => 'Letra', 'type' => 'choice', 'options' => [['value' => 'A'], ['value' => '   ']]],
            ],
        ])->assertSessionHasErrors('personalization_fields.0.options.1.value');
    }

    public function test_a_personalization_field_can_belong_to_some_sizes(): void
    {
        $product = Product::factory()->create();
        Variant::factory()->for($product)->create(['size_label' => '1 rena']);
        $set = Variant::factory()->for($product)->create(['size_label' => 'Conjunto de 3']);
        $save = fn (mixed $sizes) => $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [['key' => 'cor', 'label' => 'Cor', 'type' => 'text', 'sizes' => $sizes]],
        ]);

        $save(['Conjunto de 3', ' conjunto DE 3 '])->assertSessionHasNoErrors();
        $this->assertSame(['Conjunto de 3'], $product->refresh()->personalization_fields[0]['sizes']);

        $this->actingAs($this->admin)->get(route('admin.produtos.edit', $product))
            ->assertInertia(fn (Assert $page) => $page
                ->where('editing.product.personalizationFields.0.sizes', ['Conjunto de 3']));

        $save(['Conjunto de 5'])->assertSessionHasErrors('personalization_fields.0.sizes.0');

        // Mudar o nome do tamanho nao trava a gravacao do resto do produto.
        $set->update(['size_label' => 'Trio']);
        $save(['Conjunto de 3'])->assertSessionHasNoErrors();

        $save([])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey('sizes', $product->refresh()->personalization_fields[0]);
    }

    public function test_personalization_errors_read_in_portuguese(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [['label' => 'Cor', 'type' => 'choice']],
            'personalization_surcharge' => '99',
        ]);

        $errors = data_get(session('errors'), 'default.messages', []);
        $this->assertStringContainsString('opções', $errors['personalization_fields.0.options'][0]);
        $this->assertStringContainsString('sobretaxa', $errors['personalization_surcharge'][0]);

        $this->actingAs($this->admin)->patch(route('admin.produtos.update', $product), [
            ...$this->validPayload(),
            'personalization_fields' => [['label' => 'Aviso', 'type' => 'note']],
            'personalization_surcharge' => '2',
        ]);

        $message = data_get(session('errors'), 'default.messages', [])['personalization_surcharge'][0];
        $this->assertStringContainsString('sobretaxa', $message);
        $this->assertStringNotContainsString('personalization_surcharge', $message);
    }

    /**
     * Aditiva e reversivel: o down() tira as duas colunas e nada mais. E o
     * plano de rollback do PR.
     */
    public function test_the_market_price_migration_goes_up_and_down(): void
    {
        /** @var Migration $migration */
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_11_26_000010_add_market_price_to_products_table.php';

        $this->assertTrue(Schema::hasColumns('products', ['market_price_cents', 'market_price_source']));

        $product = Product::factory()->create(['name' => 'Fica', 'market_price_cents' => 2_290]);

        $migration->down();
        $this->assertFalse(Schema::hasColumn('products', 'market_price_cents'));
        $this->assertFalse(Schema::hasColumn('products', 'market_price_source'));
        $this->assertSame('Fica', Product::query()->find($product->id)?->name, 'o resto do produto nao mexe');

        $migration->up();
        $this->assertTrue(Schema::hasColumns('products', ['market_price_cents', 'market_price_source']));
        $this->assertNull(Product::query()->find($product->id)?->market_price_cents);
    }

    public function test_destroy_archives_instead_of_deleting(): void
    {
        $product = Product::query()->create([
            'name' => 'Vaso Espiral',
            'slug' => 'vaso-espiral',
            'status' => 'active',
            'fulfillment_mode' => 'in_stock',
        ]);

        // Volta para tras e nao para o indice: arquiva-se a partir da linha da
        // listagem, e um redirect fixo perdia a pagina e os filtros activos.
        $this->actingAs($this->admin)
            ->from(route('admin.produtos.index', ['status' => 'active']))
            ->delete(route('admin.produtos.destroy', $product))
            ->assertRedirect(route('admin.produtos.index', ['status' => 'active']));

        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'status' => 'archived',
        ]);
    }

    public function test_restore_returns_an_archived_product_to_draft(): void
    {
        $product = Product::query()->create([
            'name' => 'Vaso Espiral',
            'slug' => 'vaso-espiral',
            'status' => 'archived',
            'fulfillment_mode' => 'in_stock',
        ]);

        $this->actingAs($this->admin)
            ->from(route('admin.produtos.index'))
            ->patch(route('admin.produtos.restaurar', $product))
            ->assertRedirect(route('admin.produtos.index'));

        // Rascunho e nao activo: restaurar corrige o arquivo, nao republica na
        // montra sem ninguem ter pedido.
        $this->assertDatabaseHas('products', [
            'id' => $product->id,
            'status' => 'draft',
        ]);
    }

    public function test_non_admins_cannot_restore_a_product(): void
    {
        $product = Product::query()->create([
            'name' => 'Vaso Espiral',
            'slug' => 'vaso-espiral',
            'status' => 'archived',
            'fulfillment_mode' => 'in_stock',
        ]);

        $this->actingAs(User::factory()->production()->create())
            ->patch(route('admin.produtos.restaurar', $product))
            ->assertForbidden();
    }

    public function test_homepage_shows_only_active_products(): void
    {
        // A montra so aparece com a loja aberta; fechada, '/' e a landing.
        config(['access.store_open' => true]);

        // A grelha "Destaques" do inicio de origem: so os ativos.
        $active = Product::factory()->create(['name' => 'Ativo', 'featured' => true]);
        Variant::factory()->for($active)->isDefault()->create();
        $draft = Product::factory()->create(['name' => 'Rascunho', 'featured' => true, 'status' => 'draft']);
        Variant::factory()->for($draft)->isDefault()->create();

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/page')
                ->where('page.blocks.3.children.0.type', 'product_grid')
                ->has('page.blocks.3.children.0.data.products', 1)
                ->where('page.blocks.3.children.0.data.products.0.name', 'Ativo'));
    }

    public function test_non_admins_cannot_touch_products(): void
    {
        $user = User::factory()->production()->create();

        $this->actingAs($user)
            ->get(route('admin.produtos.index'))
            ->assertForbidden();

        $this->actingAs($user)
            ->post(route('admin.produtos.store'), $this->validPayload())
            ->assertForbidden();

        $this->assertDatabaseMissing('products', ['name' => 'Caixa Âmbar']);
    }
}
