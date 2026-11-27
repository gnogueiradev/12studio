<?php

namespace Tests\Feature\Admin;

use App\Models\Material;
use App\Models\PrinterProfile;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\PricesWithoutVat;
use Tests\TestCase;

/**
 * O painel de custo da ficha de variante.
 *
 * A ficha vive na pagina do produto, e por isso e essa pagina que serve a prop
 * `pricing` — calculada pelo mesmo motor que calcula o preco gravado, a partir
 * dos campos que o formulario manda no URL (`only: ['pricing']`). E a mesma
 * prop que a calculadora usa; o que muda e so a pagina que a hospeda.
 */
class VariantPricingTest extends TestCase
{
    use PricesWithoutVat;
    use RefreshDatabase;

    private User $admin;

    private Material $material;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        // A formula por baixo do IVA: ver o trait. O IVA esta no PricingVatPageTest.
        $this->pricesWithoutVat();

        $this->admin = User::factory()->admin()->create();
        // O painel vive dentro de um produto: sem ele nao ha pagina que o
        // hospede, mesmo quando o calculo nao depende de nada dele.
        $this->product = Product::factory()->create(['vat_rate' => 0]);

        PrinterProfile::factory()->isDefault()->create([
            'name' => 'Bambu Lab A1',
            'average_power_watts' => 145,
            'purchase_price_cents' => 40_000,
            'lifetime_hours' => 4_000,
            'maintenance_micros_per_hour' => 40_000,
        ]);

        $this->material = Material::factory()->create(['price_per_kg_cents' => 1_700]);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    private function preview(array $fields): TestResponse
    {
        return $this->actingAs($this->admin)
            ->get(route('admin.produtos.edit', ['product' => $this->product, ...$fields]));
    }

    /**
     * O caso base: a pagina do produto com os campos do calculo no URL — que e
     * exatamente o que a ficha da variante produz enquanto se escreve.
     */
    public function test_the_page_prices_the_fields_the_form_sends(): void
    {
        $this->preview([
            'weight_grams' => 45,
            'hours' => 2,
            'minutes' => 30,
            'material_id' => $this->material->id,
        ])->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pricing.result.productionCostMicros', 1_929_623)
            // Recomendado: 1,929623 + 2,5 h x 1,90 = 6,68 -> 6,99 (acima da
            // margem, 5,83). Revenda: 50% = 3,495 -> 3,99.
            ->where('pricing.result.wholesalePriceCents', 399)
            ->where('pricing.result.retailPriceCents', 699)
            // Uma variante nao e um orcamento: nada de minimo de trabalho.
            ->where('pricing.result.quote', false)
            ->where('pricing.result.laborMinutes', 5)
            ->where('pricing.usingFallbackRate', false)
        );
    }

    /**
     * Mexer num campo mexe no preco. E a mesma resposta com outros parametros —
     * o painel nao guarda estado nenhum entre pedidos.
     *
     * Metade do tempo do caso base (1h15 contra 2h30), e nao uma peca mais
     * pequena: uma peca pequena de mais cai no chao de 1,50 EUR e o teste
     * deixava de conseguir provar que o tempo mexeu no preco.
     */
    public function test_halving_the_print_time_halves_the_machine_share(): void
    {
        $this->preview([
            'weight_grams' => 45,
            'hours' => 1,
            'minutes' => 15,
            'material_id' => $this->material->id,
        ])->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pricing.result.depreciationCostMicros', 125_000)
            ->where('pricing.result.productionCostMicros', 1_718_321)
            // A margem (5,00 -> 5,49) manda no Minimo, e o Recomendado sobe
            // a terminacao seguinte, 5,99. Revenda: 50% = 2,995 -> 3,49.
            ->where('pricing.result.retailPriceCents', 599)
            ->where('pricing.result.wholesalePriceCents', 349)
        );
    }

    /**
     * O preco por kg vem do MATERIAL: e a bobine que tem preco. Um custo
     * calculado com outro numero nao correspondia a filamento nenhum que exista
     * em stock.
     */
    public function test_the_suggestion_uses_the_price_per_kg_of_the_chosen_material(): void
    {
        $expensive = Material::factory()->create(['price_per_kg_cents' => 3_400]);

        $this->preview([
            'weight_grams' => 45,
            'hours' => 2,
            'minutes' => 30,
            'material_id' => $expensive->id,
        ])->assertInertia(fn (AssertableInertia $page) => $page
            // 45 g x 0,034 EUR/g = 1,53 EUR, o dobro do PLA a 17 EUR/kg.
            ->where('pricing.result.filamentCostMicros', 1_530_000)
        );
    }

    /**
     * Cada maquina traz os seus quatro numeros, e as tres parcelas de maquina
     * saem deles. Aqui uma impressora com o dobro de tudo — potencia, preco de
     * compra e manutencao — para as tres parcelas duplicarem juntas.
     */
    public function test_the_suggestion_uses_the_chosen_printer_profile(): void
    {
        $expensive = PrinterProfile::factory()->create([
            'average_power_watts' => 290,
            'purchase_price_cents' => 80_000,
            'lifetime_hours' => 4_000,
            'maintenance_micros_per_hour' => 80_000,
        ]);

        $this->preview([
            'weight_grams' => 45,
            'hours' => 2,
            'minutes' => 30,
            'material_id' => $this->material->id,
            'printer_profile_id' => $expensive->id,
        ])->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pricing.result.electricityCostMicros', 102_950)
            ->where('pricing.result.depreciationCostMicros', 500_000)
            ->where('pricing.result.maintenanceCostMicros', 200_000)
            // 0,32118 EUR/h, o dobro dos 0,16059 da A1.
            ->where('pricing.hourlyCostMicros', 321_180)
        );
    }

    /**
     * Sem tempo de impressao nao ha preco sugerido nenhum, e esta certo: e a
     * regra fundamental desta versao. E tambem o estado em que a ficha de uma
     * variante nova abre — sem campos no URL, a pagina devolve o mesmo.
     */
    public function test_without_a_print_time_there_is_no_suggestion(): void
    {
        $this->preview([
            'weight_grams' => 32,
            'material_id' => $this->material->id,
        ])->assertInertia(fn (AssertableInertia $page) => $page->where('pricing.result', null));
    }

    public function test_the_bare_page_has_nothing_to_suggest(): void
    {
        $this->preview([])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('pricing.result', null));
    }

    /**
     * A fronteira com a calculadora, escrita como teste.
     *
     * A calculadora recusa mostrar preco sem filamento escolhido, mas essa regra
     * e DELA e vive no PricingCalculatorController. Aqui o material e opcional:
     * uma variante sem material ainda tem tempo de maquina e mao de obra a
     * contar, e o painel tem de continuar a mostra-los.
     *
     * Se alguem "simplificar" a regra para dentro do PricingPreviewRequest — que
     * as duas paginas partilham — este teste cai. E o aviso.
     */
    public function test_without_a_material_there_is_still_a_suggestion(): void
    {
        $this->preview([
            'weight_grams' => 45,
            'hours' => 2,
            'minutes' => 30,
        ])->assertInertia(fn (AssertableInertia $page) => $page
            // Sem bobine nao ha plastico a pagar, mas a maquina andou.
            ->where('pricing.result.filamentCostMicros', 0)
            ->where('pricing.result.depreciationCostMicros', 250_000)
        );
    }

    public function test_the_print_time_and_the_two_costs_are_stored(): void
    {
        $product = Product::factory()->create();
        $page = route('admin.produtos.edit', $product);

        $this->actingAs($this->admin)
            ->from($page)
            ->post(route('admin.produtos.variantes.store', $product), [
                'sku' => 'TEST-0001',
                'material_id' => $this->material->id,
                'normal_price' => '6.00',
                'wholesale_price' => '3.50',
                'filament_weight_grams' => 32,
                'printing_time_minutes' => 90,
                'packaging_cost' => '0,25',
                'components_cost' => '0,65',
                'active_labor_minutes' => 12,
                'stock' => 0,
                'low_stock_threshold' => 3,
                'is_default' => false,
                'active' => true,
            ])
            ->assertRedirect($page);

        $this->assertDatabaseHas('variants', [
            'sku' => 'TEST-0001',
            'printing_time_minutes' => 90,
            'packaging_cost_cents' => 25,
            'components_cost_cents' => 65,
            'active_labor_minutes' => 12,
        ]);
    }

    /**
     * O trabalho ativo em branco fica a null, e nao a zero: null quer dizer
     * "usa a definicao global" e sobe sozinho quando o dono decidir que cada
     * peca leva mais tempo. Zero era uma afirmacao que ninguem fez.
     */
    public function test_an_empty_active_labor_is_stored_as_null(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.store', $product), [
                'sku' => 'TEST-0003',
                'normal_price' => '6.00',
                'filament_weight_grams' => 32,
                'printing_time_minutes' => 90,
                'stock' => 0,
                'low_stock_threshold' => 3,
            ]);

        $this->assertDatabaseHas('variants', [
            'sku' => 'TEST-0003',
            'active_labor_minutes' => null,
        ]);
    }

    /**
     * Um tempo de impressao impossivel e engano de unidade, nao uma peca.
     */
    public function test_an_absurd_print_time_is_rejected(): void
    {
        $product = Product::factory()->create();

        $this->actingAs($this->admin)
            ->post(route('admin.produtos.variantes.store', $product), [
                'sku' => 'TEST-0002',
                'normal_price' => '6.00',
                'filament_weight_grams' => 32,
                'printing_time_minutes' => 999_999,
                'stock' => 0,
                'low_stock_threshold' => 3,
            ])
            ->assertSessionHasErrors('printing_time_minutes');
    }

    /** A variante do caso base (45 g, 2h30), gravada no produto. */
    private function baseVariant(): Variant
    {
        return Variant::factory()->for($this->product)->create([
            'material_id' => $this->material->id,
            'filament_weight_grams' => 45,
            'printing_time_minutes' => 150,
            'price_cents' => 100,
            'wholesale_price_cents' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function productionRow(Variant $variant): array
    {
        $row = [];

        $this->actingAs($this->admin)
            ->get(route('admin.produtos.edit', $this->product))
            // Closure a serio e nao `fn`: a seta captura o $row por valor.
            ->assertInertia(function (AssertableInertia $page) use ($variant, &$row): void {
                $page->where('editing.variants', function ($variants) use ($variant, &$row): bool {
                    $row = collect($variants)->keyBy('id')[$variant->id];

                    return true;
                });
            });

        return $row;
    }

    /**
     * Sem preco de mercado a aba "Producao" sugere o de sempre; com um mercado
     * acima do custo, sugere o Recomendado pelo mercado (IVA a 0 aqui).
     */
    public function test_the_production_tab_suggests_the_market_aware_recommended(): void
    {
        $variant = $this->baseVariant();

        $today = $this->productionRow($variant);
        $this->assertSame(699, $today['suggestedRetailCents']);
        $this->assertSame(399, $today['suggestedWholesaleCents']);
        $this->assertNull($today['marketWarning']);

        $this->product->update(['market_price_cents' => 1_290]);

        $market = $this->productionRow($variant);
        $this->assertSame(1_299, $market['suggestedRetailCents']);
        // A revenda sai do Recomendado e sobe com ele.
        $this->assertSame(699, $market['suggestedWholesaleCents']);
        $this->assertNull($market['marketWarning']);
    }

    public function test_the_production_tab_warns_when_the_market_pays_less_than_the_minimum(): void
    {
        $variant = $this->baseVariant();
        $this->product->update(['market_price_cents' => 299]);

        $row = $this->productionRow($variant);

        $this->assertIsString($row['marketWarning']);
        $this->assertStringStartsWith('O mercado paga 2,99 € e o teu Mínimo é ', $row['marketWarning']);
        $this->assertStringEndsWith('Corta tempo, acrescenta valor (nome, conjunto) ou retira-o.', $row['marketWarning']);
        // O Recomendado e o de sempre: o mercado so puxa para cima.
        $this->assertSame(699, $row['suggestedRetailCents']);
    }

    /** O painel da ficha de variante le o mercado do produto, como o "Aplicar precos". */
    public function test_the_variant_panel_uses_the_product_market_price(): void
    {
        $this->product->update(['market_price_cents' => 1_290]);

        $this->preview([
            'weight_grams' => 45,
            'hours' => 2,
            'minutes' => 30,
            'material_id' => $this->material->id,
        ])->assertInertia(fn (AssertableInertia $page) => $page
            ->where('pricing.result.marketPriceCents', 1_290)
            ->where('pricing.result.tiers.recommended.rule', 'market')
            ->where('pricing.result.retailPriceCents', 1_299)
            // O custo nao mexe: e o que a Etsy e o travao do MCP leem.
            ->where('pricing.result.productionCostMicros', 1_929_623)
            ->where('pricing.result.marketBelowMinimum', false)
        );
    }

    /**
     * Nada se aplica sozinho, mas quem carrega em "Aplicar precos" leva o
     * Recomendado pelo mercado.
     */
    public function test_applying_prices_writes_the_market_aware_recommended(): void
    {
        $variant = $this->baseVariant();
        $this->product->update(['market_price_cents' => 1_290]);

        $this->assertSame(100, $variant->refresh()->price_cents, 'nada muda antes de aplicar');

        $this->actingAs($this->admin)
            ->from(route('admin.produtos.edit', $this->product))
            ->post(route('admin.produtos.variantes.precos', $this->product))
            ->assertRedirect(route('admin.produtos.edit', $this->product));

        $this->assertSame(1_299, $variant->refresh()->price_cents);
        $this->assertSame(699, $variant->wholesale_price_cents);
    }
}
