<?php

namespace Tests\Feature\Admin;

use App\Models\Material;
use App\Models\PrinterProfile;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * A aba "Producao" do produto: o tempo de impressao e a gramagem sao de cada
 * TAMANHO — as cores e os materiais de um tamanho gastam o mesmo, mas a peca
 * de 20cm nao e a de 10cm — e os precos calculados a partir deles vao para
 * todas as variantes.
 *
 * Os numeros sao os da peca de referencia do PricingVatTest: 50 g a 17,00
 * EUR/kg, 3 h na Bambu Lab A1, IVA a 23% -> Recomendado 9,49 EUR, revenda
 * 4,99 EUR.
 *
 * Aplicar precos NUNCA baixa um preco ja definido: as variantes que tem de
 * receber a sugestao nascem a 1,00 EUR (a fabrica sorteia entre 5 e 99).
 */
class VariantProductionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private Material $material;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        PrinterProfile::factory()->isDefault()->create([
            'average_power_watts' => 145,
            'purchase_price_cents' => 40_000,
            'lifetime_hours' => 4_000,
            'maintenance_micros_per_hour' => 40_000,
        ]);
        $this->material = Material::factory()->create(['price_per_kg_cents' => 1_700]);
        $this->product = Product::factory()->create();
    }

    /** Sem tamanhos ha um grupo so: o par chega a todas, arquivadas incluidas. */
    public function test_without_sizes_one_pair_reaches_every_variant(): void
    {
        $white = Variant::factory()->for($this->product)->create();
        $black = Variant::factory()->for($this->product)->create(['printing_time_minutes' => 10]);
        $archived = Variant::factory()->for($this->product)->create(['active' => false]);

        $this->actingAs($this->admin)
            ->from(route('admin.produtos.edit', $this->product))
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [self::sizeRow(null, 1, 30, 40)]])
            ->assertRedirect(route('admin.produtos.edit', $this->product));

        foreach ([$white, $black, $archived] as $variant) {
            $this->assertSame(90, $variant->refresh()->printing_time_minutes);
            $this->assertSame(40, $variant->filament_weight_grams);
        }
    }

    /**
     * A escultura de 10cm e a de 20cm sao pecas diferentes: cada tamanho
     * guarda o seu tempo e a sua gramagem, em todas as cores desse tamanho.
     */
    public function test_each_size_keeps_its_own_print_time_and_weight(): void
    {
        $smallWhite = Variant::factory()->for($this->product)->create(['size_label' => '10cm']);
        $smallBlack = Variant::factory()->for($this->product)->create(['size_label' => '10cm']);
        $bigWhite = Variant::factory()->for($this->product)->create(['size_label' => '20cm']);
        $bigArchived = Variant::factory()->for($this->product)->create(['size_label' => '20cm', 'active' => false]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow('10cm', 2, 8, 40),
                self::sizeRow('20cm', 6, 51, 189),
            ]])
            ->assertSessionHasNoErrors();

        foreach ([$smallWhite, $smallBlack] as $variant) {
            $this->assertSame(128, $variant->refresh()->printing_time_minutes);
            $this->assertSame(40, $variant->filament_weight_grams);
        }

        foreach ([$bigWhite, $bigArchived] as $variant) {
            $this->assertSame(411, $variant->refresh()->printing_time_minutes);
            $this->assertSame(189, $variant->filament_weight_grams);
        }
    }

    /** O mesmo tamanho escrito com outra caixa e espacos a mais e o mesmo grupo. */
    public function test_a_size_matches_ignoring_case_and_surrounding_spaces(): void
    {
        $tidy = Variant::factory()->for($this->product)->create(['size_label' => '20cm']);
        $sloppy = Variant::factory()->for($this->product)->create(['size_label' => ' 20CM ']);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow('20cm', 1, 0, 100),
            ]])
            ->assertSessionHasNoErrors();

        $this->assertSame(100, $tidy->refresh()->filament_weight_grams);
        $this->assertSame(100, $sloppy->refresh()->filament_weight_grams);
    }

    /** Um tamanho que nao vem no pedido fica como estava. */
    public function test_a_size_left_out_of_the_request_is_not_touched(): void
    {
        Variant::factory()->for($this->product)->create(['size_label' => '10cm']);
        $big = Variant::factory()->for($this->product)->create([
            'size_label' => '20cm',
            'printing_time_minutes' => 411,
            'filament_weight_grams' => 189,
        ]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow('10cm', 2, 8, 40),
            ]])
            ->assertSessionHasNoErrors();

        $this->assertSame(411, $big->refresh()->printing_time_minutes);
        $this->assertSame(189, $big->filament_weight_grams);
    }

    /**
     * Um tamanho que o produto nao tem e um engano (ou um formulario velho):
     * recusa-se, e nada se grava — nem os tamanhos certos do mesmo pedido.
     */
    public function test_a_size_the_product_does_not_have_is_refused(): void
    {
        $small = Variant::factory()->for($this->product)->create(['size_label' => '10cm']);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow('10cm', 2, 8, 40),
                self::sizeRow('30cm', 9, 0, 400),
            ]])
            ->assertSessionHasErrors(['sizes.1.size_label']);

        $this->assertNull($small->refresh()->filament_weight_grams);
    }

    /** As variantes sem tamanho tambem so existem se o produto as tiver. */
    public function test_the_no_size_group_is_refused_when_every_variant_has_a_size(): void
    {
        Variant::factory()->for($this->product)->create(['size_label' => '10cm']);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow(null, 1, 0, 10),
            ]])
            ->assertSessionHasErrors(['sizes.0.size_label']);
    }

    /** Dois blocos para o mesmo tamanho: qual deles ganhava? Recusa-se. */
    public function test_the_same_size_twice_is_refused(): void
    {
        Variant::factory()->for($this->product)->create(['size_label' => '10cm']);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow('10cm', 1, 0, 10),
                self::sizeRow('10CM ', 2, 0, 20),
            ]])
            ->assertSessionHasErrors(['sizes.1.size_label']);
    }

    /** Um tamanho so com variantes arquivadas continua a ser do produto. */
    public function test_a_size_with_only_archived_variants_still_counts(): void
    {
        $archived = Variant::factory()->for($this->product)->create(['size_label' => '30cm', 'active' => false]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow('30cm', 9, 0, 400),
            ]])
            ->assertSessionHasNoErrors();

        $this->assertSame(400, $archived->refresh()->filament_weight_grams);
    }

    /**
     * O que isto tudo protege: com o tempo de cada tamanho gravado, os precos
     * calculados de 10cm e 20cm saem diferentes — antes saiam iguais.
     */
    public function test_applying_prices_after_saving_per_size_prices_each_size_apart(): void
    {
        $small = Variant::factory()->for($this->product)->create(['size_label' => '10cm', 'material_id' => $this->material->id, 'price_cents' => 100]);
        $big = Variant::factory()->for($this->product)->create(['size_label' => '20cm', 'material_id' => $this->material->id, 'price_cents' => 100]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                self::sizeRow('10cm', 3, 0, 50),
                self::sizeRow('20cm', 7, 0, 190),
            ]])
            ->assertSessionHasNoErrors();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.precos', $this->product))
            ->assertSessionHasNoErrors();

        $this->assertSame(949, $small->refresh()->price_cents);
        $this->assertGreaterThan(949, $big->refresh()->price_cents);
    }

    public function test_a_request_without_sizes_is_refused(): void
    {
        Variant::factory()->for($this->product)->create();

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), [
                'hours' => 1, 'minutes' => 0, 'weight_grams' => 10,
            ])
            ->assertSessionHasErrors(['sizes']);
    }

    public function test_it_never_touches_the_variants_of_another_product(): void
    {
        $foreign = Variant::factory()->create(['printing_time_minutes' => 10, 'filament_weight_grams' => 5]);
        Variant::factory()->for($this->product)->create();

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [self::sizeRow(null, 2, 0, 50)]])
            ->assertSessionHasNoErrors();

        $this->assertSame(10, $foreign->refresh()->printing_time_minutes);
        $this->assertSame(5, $foreign->filament_weight_grams);
    }

    /**
     * Um campo vazio apaga o valor — e diferente de zero, que e uma peca que
     * nao existe. So assim se limpa um engano.
     */
    public function test_an_empty_field_clears_the_value_everywhere(): void
    {
        $variant = Variant::factory()->for($this->product)->create([
            'printing_time_minutes' => 90,
            'filament_weight_grams' => 40,
        ]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [self::sizeRow(null, null, null, null)]])
            ->assertSessionHasNoErrors();

        $this->assertNull($variant->refresh()->printing_time_minutes);
        $this->assertNull($variant->filament_weight_grams);
    }

    /**
     * "0 h 45 min" e "2 h" sao ambos tempos: um dos dois campos preenchido
     * chega para haver tempo.
     */
    public function test_hours_alone_or_minutes_alone_still_count_as_a_time(): void
    {
        $variant = Variant::factory()->for($this->product)->create();

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [self::sizeRow(null, null, 45, 10)]])
            ->assertSessionHasNoErrors();

        $this->assertSame(45, $variant->refresh()->printing_time_minutes);
    }

    public function test_it_validates_like_the_calculator_does(): void
    {
        Variant::factory()->for($this->product)->create();

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [self::sizeRow(null, 1, 75, -5)]])
            ->assertSessionHasErrors(['sizes.0.minutes', 'sizes.0.weight_grams']);
    }

    /**
     * O mesmo tempo e a mesma gramagem dao precos DIFERENTES quando o
     * material muda: e o preco/kg de cada filamento que entra na conta.
     * PVP e revenda vao os dois para cada variante.
     */
    public function test_applying_prices_writes_retail_and_wholesale_on_every_calculable_variant(): void
    {
        $pricier = Material::factory()->create(['price_per_kg_cents' => 3_400]);

        $reference = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 100,
            'wholesale_price_cents' => null,
        ]);
        $premium = Variant::factory()->for($this->product)->create([
            'material_id' => $pricier->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 100,
            'wholesale_price_cents' => null,
        ]);
        $noMaterial = Variant::factory()->for($this->product)->create([
            'material_id' => null,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 1_000,
        ]);

        $this->actingAs($this->admin)
            ->from(route('admin.produtos.edit', $this->product))
            ->post(route('admin.produtos.variantes.precos', $this->product))
            ->assertRedirect(route('admin.produtos.edit', $this->product));

        $this->assertSame(949, $reference->refresh()->price_cents);
        $this->assertSame(499, $reference->wholesale_price_cents);
        $this->assertNull($reference->compare_at_cents);

        $premium->refresh();
        $this->assertGreaterThan(949, $premium->price_cents);
        $this->assertGreaterThan(499, $premium->wholesale_price_cents);

        // Sem material o plastico seria de graca: fica como estava.
        $this->assertSame(1_000, $noMaterial->refresh()->price_cents);
    }

    public function test_applying_prices_skips_a_product_without_time_or_weight(): void
    {
        $variant = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => null,
            'price_cents' => 1_000,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.precos', $this->product))
            ->assertRedirect();

        $this->assertSame(1_000, $variant->refresh()->price_cents);
    }

    /**
     * "Todas" inclui as arquivadas: uma variante que volte a montra com o
     * preco antigo era uma armadilha, e escrever-lhe o preco novo nao custa
     * nada enquanto esta fora dela.
     */
    public function test_applying_prices_reaches_archived_variants_too(): void
    {
        $archived = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 100,
            'active' => false,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.precos', $this->product))
            ->assertRedirect();

        $this->assertSame(949, $archived->refresh()->price_cents);
        $this->assertSame(499, $archived->wholesale_price_cents);
    }

    /**
     * Uma promocao abaixo do novo preco normal continua a fazer sentido e
     * fica; o cliente continua a pagar o promocional.
     */
    public function test_applying_prices_keeps_a_sale_that_is_still_below_the_new_price(): void
    {
        $variant = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 500,
            // Normal abaixo do Recomendado (9,49), para a sugestao entrar.
            'compare_at_cents' => 800,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.precos', $this->product));

        $variant->refresh();
        $this->assertSame(500, $variant->price_cents);
        $this->assertSame(949, $variant->compare_at_cents);
    }

    /**
     * Uma promocao esta sempre abaixo do preco normal atual, e o normal nunca
     * desce ao aplicar precos: por isso uma promocao nunca deixa de ser
     * desconto, e nunca cai. (Antes do "nunca baixar", um normal que descesse
     * ate a promocao fazia-a cair.)
     */
    public function test_applying_prices_never_drops_a_sale_because_the_normal_never_drops(): void
    {
        $variant = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 800,
            'compare_at_cents' => 1_000,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.precos', $this->product));

        $variant->refresh();
        $this->assertSame(800, $variant->price_cents);
        $this->assertSame(1_000, $variant->compare_at_cents, 'o normal (10,00) fica acima do Recomendado (9,49)');
    }

    /** A regra da casa: um preco ja definido nunca se baixa, nem o normal nem a revenda. */
    public function test_applying_prices_keeps_higher_normal_and_wholesale_prices(): void
    {
        $variant = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 1_500,
            'compare_at_cents' => null,
            'wholesale_price_cents' => 600,
        ]);
        $low = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'price_cents' => 1_500,
            'wholesale_price_cents' => 100,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.precos', $this->product))
            ->assertRedirect();

        $variant->refresh();
        $this->assertSame(1_500, $variant->price_cents, 'acima do Recomendado (9,49): fica');
        $this->assertSame(600, $variant->wholesale_price_cents, 'acima da revenda sugerida (4,99): fica');

        // So a revenda abaixo da sugerida sobe; o normal fica.
        $low->refresh();
        $this->assertSame(1_500, $low->price_cents);
        $this->assertSame(499, $low->wholesale_price_cents);
    }

    public function test_applying_prices_uses_the_variant_own_printer(): void
    {
        // Uma maquina dez vezes mais cara de amortizar: 4000/4000 = 1,00 EUR/h
        // em vez de 0,10. Se o preco subir, foi a impressora da variante que
        // entrou na conta, e nao a predefinida.
        $expensive = PrinterProfile::factory()->create([
            'average_power_watts' => 145,
            'purchase_price_cents' => 400_000,
            'lifetime_hours' => 4_000,
            'maintenance_micros_per_hour' => 40_000,
        ]);
        $variant = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
            'printer_profile_id' => $expensive->id,
            'price_cents' => 100,
        ]);

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.precos', $this->product));

        $this->assertGreaterThan(949, $variant->refresh()->price_cents);
    }

    public function test_the_product_modal_shows_the_suggested_prices_per_variant(): void
    {
        $variant = Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 50,
            'printing_time_minutes' => 180,
        ]);
        $blank = Variant::factory()->for($this->product)->create();

        $this->actingAs($this->admin)
            ->get(route('admin.produtos.edit', $this->product))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('editing.variants', function ($variants) use ($variant, $blank): bool {
                    $rows = collect($variants)->keyBy('id');

                    return $rows[$variant->id]['suggestedRetailCents'] === 949
                        && $rows[$variant->id]['suggestedWholesaleCents'] === 499
                        && $rows[$blank->id]['suggestedRetailCents'] === null
                        && $rows[$blank->id]['suggestedWholesaleCents'] === null;
                }));
    }

    public function test_only_admins_can_touch_production_data(): void
    {
        $nonAdmin = User::factory()->production()->create();
        $variant = Variant::factory()->for($this->product)->create(['price_cents' => 1_000]);

        $this->actingAs($nonAdmin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [self::sizeRow(null, 1, 0, 10)]])
            ->assertForbidden();

        $this->actingAs($nonAdmin)
            ->post(route('admin.produtos.variantes.precos', $this->product))
            ->assertForbidden();

        $this->assertNull($variant->refresh()->printing_time_minutes);
        $this->assertSame(1_000, $variant->price_cents);
    }

    /**
     * O corpo do pedido: um tamanho por linha. `sizeRow(null, ...)` e o grupo das
     * variantes sem tamanho — o de quase todos os produtos.
     *
     * @return array{size_label: string|null, hours: int|null, minutes: int|null, weight_grams: int|null}
     */
    /**
     * As peças que cabem num prato vão para todas as variantes do tamanho,
     * como o tempo; um tamanho que não as manda fica como estava.
     */
    public function test_pieces_per_plate_reach_every_variant_of_the_size(): void
    {
        $small = Variant::factory()->for($this->product)->create(['size_label' => '10cm']);
        $smallBlack = Variant::factory()->for($this->product)->create(['size_label' => '10cm']);
        $big = Variant::factory()->for($this->product)->create(['size_label' => '20cm', 'pieces_per_plate' => 1]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                [...self::sizeRow('10cm', 1, 0, 20), 'pieces_per_plate' => 4],
                self::sizeRow('20cm', 3, 0, 80),
            ]])
            ->assertSessionHasNoErrors();

        $this->assertSame(4, $small->refresh()->pieces_per_plate);
        $this->assertSame(4, $smallBlack->refresh()->pieces_per_plate);
        $this->assertSame(1, $big->refresh()->pieces_per_plate);
    }

    public function test_an_empty_pieces_per_plate_clears_it(): void
    {
        $variant = Variant::factory()->for($this->product)->create(['pieces_per_plate' => 4]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                [...self::sizeRow(null, 1, 0, 20), 'pieces_per_plate' => null],
            ]])
            ->assertSessionHasNoErrors();

        $this->assertNull($variant->refresh()->pieces_per_plate);
    }

    public function test_zero_pieces_per_plate_is_refused(): void
    {
        $variant = Variant::factory()->for($this->product)->create(['pieces_per_plate' => 4]);

        $this->actingAs($this->admin)
            ->patch(route('admin.produtos.variantes.producao', $this->product), ['sizes' => [
                [...self::sizeRow(null, 1, 0, 20), 'pieces_per_plate' => 0],
            ]])
            ->assertSessionHasErrors(['sizes.0.pieces_per_plate']);

        $this->assertSame(4, $variant->refresh()->pieces_per_plate);
    }

    public function test_the_edit_page_sends_the_pieces_per_plate(): void
    {
        Variant::factory()->for($this->product)->create(['pieces_per_plate' => 6]);

        $this->actingAs($this->admin)
            ->get(route('admin.produtos.edit', $this->product))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('editing.variants.0.piecesPerPlate', 6));
    }

    private static function sizeRow(?string $label, ?int $hours, ?int $minutes, ?int $grams): array
    {
        return ['size_label' => $label, 'hours' => $hours, 'minutes' => $minutes, 'weight_grams' => $grams];
    }
}
