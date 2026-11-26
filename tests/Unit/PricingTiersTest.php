<?php

namespace Tests\Unit;

use App\Services\PricingCalculator;
use App\Services\PricingSettings;
use App\Services\SettingService;
use App\Support\Micros;
use App\Support\PriceEvaluation;
use App\Support\PriceTier;
use App\Support\PriceTiers;
use App\Support\PricingInput;
use App\Support\PricingResult;
use App\Support\Rate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Os tres precos sugeridos (Minimo, Recomendado, Premium), COM IVA a 23% —
 * como a loja os calcula de verdade.
 *
 * Os numeros dos casos reais sao os de producao: PLA Mate a 16,99 EUR/kg, a
 * Bambu Lab A1 por omissao e a mao de obra a 2 EUR/h que esta nas definicoes.
 */
class PricingTiersTest extends TestCase
{
    use RefreshDatabase;

    private PricingCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        app(SettingService::class)->set(PricingSettings::KEY_LABOR_RATE_MICROS_PER_HOUR, 2_000_000);

        $this->calculator = app(PricingCalculator::class);
    }

    private function part(
        int $grams,
        int $minutes,
        bool $quote = false,
        int $plates = 1,
        int $colorChanges = 0,
        int $designMinutes = 0,
        int $quantity = 1,
        string $mode = PricingInput::MODE_PER_UNIT,
        ?int $referenceCents = null,
        ?int $marketCents = null,
    ): PricingResult {
        return $this->calculator->calculate($this->input(
            grams: $grams,
            minutes: $minutes,
            quote: $quote,
            plates: $plates,
            colorChanges: $colorChanges,
            designMinutes: $designMinutes,
            quantity: $quantity,
            mode: $mode,
            referenceCents: $referenceCents,
            marketCents: $marketCents,
        ));
    }

    private function input(
        int $grams,
        int $minutes,
        bool $quote = false,
        int $plates = 1,
        int $colorChanges = 0,
        int $designMinutes = 0,
        int $quantity = 1,
        string $mode = PricingInput::MODE_PER_UNIT,
        ?int $referenceCents = null,
        ?int $marketCents = null,
    ): PricingInput {
        return new PricingInput(
            mode: $mode,
            weightGrams: $grams,
            minutes: $minutes,
            pricePerKgCents: 1_699,
            printerPowerWatts: 145,
            printerPurchasePriceCents: 40_000,
            printerLifetimeHours: 4_000,
            printerMaintenanceMicrosPerHour: 40_000,
            vatRateBp: 2_300,
            quantity: $quantity,
            quote: $quote,
            plates: $plates,
            manualColorChanges: $colorChanges,
            designMinutes: $designMinutes,
            referenceFilamentCostCents: $referenceCents,
            marketPriceCents: $marketCents,
        );
    }

    /** O caso que motivou isto: 66 g, 4h37, 2 placas, 1 troca de cor. */
    private function realCase(): PricingResult
    {
        return $this->part(grams: 66, minutes: 277, quote: true, plates: 2, colorChanges: 1);
    }

    private static function euros(int $micros): string
    {
        return number_format($micros / Micros::PER_EURO, 2, ',', '');
    }

    public function test_the_real_case_is_now_paid_by_the_hour(): void
    {
        $result = $this->realCase();
        $tiers = $result->tiers;

        // 20 min de minimo (5 + 15) + 5 da placa extra + 5 da troca de cor.
        $this->assertSame(
            ['base' => 5, 'quote_minimum' => 15, 'plates' => 5, 'color_changes' => 5],
            $result->laborBreakdownMinutes,
        );
        $this->assertSame(30, $result->laborMinutes);

        $this->assertGreaterThanOrEqual(9_990_000, $tiers->minimum->priceMicros, 'Minimo >= 9,99: '.self::euros($tiers->minimum->priceMicros));
        $this->assertGreaterThanOrEqual(12_490_000, $tiers->recommended->priceMicros, 'Recomendado >= 12,49: '.self::euros($tiers->recommended->priceMicros));
        $this->assertGreaterThanOrEqual(14_490_000, $tiers->premium->priceMicros, 'Premium >= 14,49: '.self::euros($tiers->premium->priceMicros));
        $this->assertGreaterThanOrEqual(1_900_000, $tiers->recommended->profitPerPrintHourMicros(), 'lucro/hora do Recomendado >= 1,90');

        // Peca leve e demorada: e a hora de impressora que manda.
        $this->assertSame(PriceTier::RULE_PER_HOUR, $tiers->recommended->rule);

        // Os numeros exatos, para a regressao.
        $this->assertSame(11_490_000, $tiers->minimum->priceMicros);
        $this->assertSame(14_490_000, $tiers->recommended->priceMicros);
        $this->assertSame(16_490_000, $tiers->premium->priceMicros);
    }

    /**
     * Variante 72 do catalogo (40 g, 2h08, 5,99 EUR): uma peca rapida nao pode
     * ser inflacionada pela regra por hora.
     */
    public function test_a_quick_catalog_part_is_not_inflated_by_the_hourly_rule(): void
    {
        $result = $this->part(grams: 40, minutes: 128);

        $recommended = $result->tiers->recommended->priceMicros;

        $this->assertLessThanOrEqual(6_990_000, $recommended, 'Recomendado da variante 72: '.self::euros($recommended).' (atual 5,99)');
        $this->assertNull($result->tiers->recommended->candidatesExVatMicros['min_job'], 'o lucro minimo por trabalho e so para orcamentos');
    }

    public function test_margins_are_measured_on_the_price_without_vat(): void
    {
        foreach ($this->realCase()->tiers->all() as $tier) {
            $exVat = Micros::divRound($tier->priceMicros * Rate::PER_UNIT, 12_300);

            $this->assertSame($exVat, $tier->priceExVatMicros);
            $this->assertSame($tier->priceMicros - $exVat, $tier->vatMicros());
            $this->assertSame($exVat - $tier->costMicros, $tier->profitMicros());
            $this->assertSame(Micros::divRound($tier->profitMicros() * Rate::PER_UNIT, $exVat), $tier->marginBp());
        }
    }

    public function test_prices_round_up_to_49_or_99(): void
    {
        $this->assertSame(490_000, Micros::ceilToEnding(1));
        $this->assertSame(11_490_000, Micros::ceilToEnding(11_000_000));
        $this->assertSame(11_490_000, Micros::ceilToEnding(11_490_000), 'idempotente');
        $this->assertSame(11_990_000, Micros::ceilToEnding(11_490_001), 'um micro acima sobe');
        $this->assertSame(11_990_000, Micros::ceilToEnding(11_500_000));
        $this->assertSame(11_990_000, Micros::nextEnding(11_490_000));

        foreach ([$this->realCase(), $this->part(grams: 40, minutes: 128), $this->part(grams: 5, minutes: 10)] as $result) {
            foreach ($result->tiers->all() as $tier) {
                $this->assertSame(49, intdiv($tier->priceMicros, Micros::PER_CENT) % 50, self::euros($tier->priceMicros));
            }
            $this->assertSame(49, intdiv($result->wholesalePriceMicros, Micros::PER_CENT) % 50);
        }
    }

    public function test_the_tiers_are_strictly_ordered_even_when_rounding_ties_them(): void
    {
        // Os tres niveis com os mesmos parametros: empatavam todos.
        foreach (PricingSettings::TIER_KEYS as $keys) {
            app(SettingService::class)->set($keys['per_hour'], 1_400_000);
            app(SettingService::class)->set($keys['min_job'], 500);
        }

        $tiers = $this->realCase()->tiers;

        $this->assertLessThan($tiers->recommended->priceMicros, $tiers->minimum->priceMicros);
        $this->assertLessThan($tiers->premium->priceMicros, $tiers->recommended->priceMicros);
        $this->assertSame(Micros::nextEnding($tiers->minimum->priceMicros), $tiers->recommended->priceMicros);
        $this->assertTrue($tiers->recommended->raisedForOrder);
        $this->assertTrue($tiers->premium->raisedForOrder);
        $this->assertFalse($tiers->minimum->raisedForOrder);
    }

    public function test_the_minimum_job_profit_and_the_design_split_across_twenty_parts(): void
    {
        // Uma mesa de 20 pecas pequenas: 100 g, 3h.
        $one = $this->part(grams: 100, minutes: 180, quote: true, designMinutes: 60, quantity: 20, mode: PricingInput::MODE_BATCH);

        $cost = $one->productionCostMicros;
        $recommended = $one->tiers->recommended;
        $premium = $one->tiers->premium;

        // 8 EUR do trabalho / 20 pecas = 0,40 EUR por peca.
        $this->assertSame($cost + 400_000, $recommended->candidatesExVatMicros['min_job']);
        // 60 min de design a 15 EUR/h = 15 EUR / 20 = 0,75 EUR por peca, so no Premium.
        $this->assertSame(750_000, $premium->designCostMicros);
        $this->assertSame(0, $recommended->designCostMicros);
        $this->assertSame($cost + 750_000, $premium->costMicros);
        $this->assertSame($cost + 750_000 + 500_000, $premium->candidatesExVatMicros['min_job'], '10 EUR / 20 + design');
    }

    public function test_without_the_new_inputs_retail_is_the_recommended_and_the_payload_keeps_its_fields(): void
    {
        $result = $this->part(grams: 50, minutes: 180);

        $this->assertSame($result->tiers->recommended->priceMicros, $result->retailPriceMicros);
        $this->assertSame($result->tiers->wholesalePriceMicros, $result->wholesalePriceMicros);
        $this->assertSame(['base' => 5, 'quote_minimum' => 0, 'plates' => 0, 'color_changes' => 0], $result->laborBreakdownMinutes);

        $array = $result->toArray();

        foreach ([
            'productionCostCents', 'wholesalePriceCents', 'retailPriceCents', 'wholesalePriceExVatCents',
            'retailPriceExVatCents', 'retailVatCents', 'wholesaleProfitCents', 'directProfitCents',
            'netDirectProfitCents', 'resellerProfitCents', 'wholesaleMarginBp', 'directMarginBp',
            'rawRetailPriceMicros', 'rawWholesalePriceMicros', 'laborMinutes', 'job',
        ] as $key) {
            $this->assertArrayHasKey($key, $array);
        }

        $this->assertSame(Micros::toCents($result->tiers->recommended->priceMicros), $array['retailPriceCents']);
        $this->assertSame(Micros::toCents($result->tiers->recommended->priceMicros), $array['tiers']['recommended']['priceCents']);
    }

    /**
     * O custo de uma variante nao pode mexer: e o que a Etsy e o travao do MCP
     * leem. As regras de orcamento so entram com quote = true.
     */
    public function test_quote_rules_never_touch_the_cost_of_a_catalog_part(): void
    {
        $catalog = $this->part(grams: 66, minutes: 277, plates: 2, colorChanges: 1);
        $plain = $this->part(grams: 66, minutes: 277);

        $this->assertSame($plain->productionCostMicros, $catalog->productionCostMicros);
        $this->assertSame(5, $catalog->laborMinutes);
    }

    /**
     * A peca de producao que revelou o bug: PLA Mate, 30 g, 2h20. Como
     * orcamento dava 7,99 / 11,99 / 14,49, todos pelo lucro minimo do
     * trabalho — muito acima dos 4-5 EUR da Etsy.
     */
    private function smallCatalogPart(bool $quote = false): PricingResult
    {
        return $this->part(grams: 30, minutes: 140, quote: $quote);
    }

    public function test_a_small_part_without_quote_ignores_the_job_minimum(): void
    {
        $result = $this->smallCatalogPart();

        foreach ($result->tiers->all() as $name => $tier) {
            $this->assertNotSame(PriceTier::RULE_MIN_JOB, $tier->rule, $name);
            $this->assertNull($tier->candidatesExVatMicros['min_job'], $name);
        }

        $this->assertFalse($result->quote);
        $this->assertSame(['base' => 5, 'quote_minimum' => 0, 'plates' => 0, 'color_changes' => 0], $result->laborBreakdownMinutes);
        $this->assertSame(5, $result->laborMinutes);
        $this->assertSame(5_490_000, $result->tiers->minimum->priceMicros, 'Minimo: '.self::euros($result->tiers->minimum->priceMicros));
    }

    public function test_the_same_small_part_as_a_quote_keeps_todays_prices(): void
    {
        $tiers = $this->smallCatalogPart(quote: true)->tiers;

        $this->assertSame(7_990_000, $tiers->minimum->priceMicros);
        $this->assertSame(11_990_000, $tiers->recommended->priceMicros);
        $this->assertSame(14_490_000, $tiers->premium->priceMicros);

        foreach ($tiers->all() as $name => $tier) {
            $this->assertSame(PriceTier::RULE_MIN_JOB, $tier->rule, $name);
        }
    }

    public function test_design_minutes_only_count_in_a_quote(): void
    {
        $catalog = $this->part(grams: 30, minutes: 140, designMinutes: 60);
        $plain = $this->smallCatalogPart();

        $this->assertSame(0, $catalog->designMinutes);
        $this->assertSame(0, $catalog->tiers->premium->designCostMicros);
        $this->assertSame($plain->tiers->premium->priceMicros, $catalog->tiers->premium->priceMicros);

        // 60 min a 15 EUR/h, so no Premium do orcamento.
        $quote = $this->part(grams: 30, minutes: 140, quote: true, designMinutes: 60);
        $this->assertSame(15_000_000, $quote->tiers->premium->designCostMicros);
    }

    public function test_a_chosen_price_below_the_minimum_is_evaluated_not_blocked(): void
    {
        $evaluation = $this->smallCatalogPart()->evaluate(499);

        // 4,99 / 1,23 = 4,06 sem IVA; menos ~0,94 de custo = 3,12 (a conta a
        // mao do pedido dizia "~3,10" e "~1,33/h").
        $this->assertSame(4_056_911, $evaluation->priceExVatMicros);
        $this->assertSame(312, PriceEvaluation::cents($evaluation->profitMicros()));
        // 3,12 em 2h20 de impressora.
        $this->assertSame(134, PriceEvaluation::cents($evaluation->profitPerPrintHourMicros()));
        $this->assertSame(PriceEvaluation::BELOW_MINIMUM, $evaluation->position);
        $this->assertTrue($evaluation->isBelowMinimum());
        $this->assertNull($evaluation->matchesTier);
        $this->assertSame('price_below_minimum', $evaluation->warnings()[0]['code']);
        $this->assertStringContainsString('abaixo do Mínimo', $evaluation->warnings()[0]['message']);
    }

    public function test_a_chosen_price_is_placed_among_the_tiers(): void
    {
        $result = $this->smallCatalogPart();
        $cents = fn (string $name): int => Micros::toCents($result->tiers->get($name)->priceMicros);

        $this->assertSame(PriceEvaluation::MINIMUM_TO_RECOMMENDED, $result->evaluate($cents('minimum'))->position);
        $this->assertSame(PriceTier::MINIMUM, $result->evaluate($cents('minimum'))->matchesTier);
        $this->assertSame(PriceEvaluation::RECOMMENDED_TO_PREMIUM, $result->evaluate($cents('recommended'))->position);
        $this->assertSame(PriceEvaluation::RECOMMENDED_TO_PREMIUM, $result->evaluate($cents('premium'))->position);
        $this->assertSame(PriceEvaluation::ABOVE_PREMIUM, $result->evaluate($cents('premium') + 1)->position);
        $this->assertSame([], $result->evaluate($cents('recommended'))->warnings());

        // Num nivel, a avaliacao diz o mesmo que o cartao do nivel.
        $minimum = $result->tiers->minimum;
        $this->assertSame($minimum->profitMicros(), $result->evaluate($cents('minimum'))->profitMicros());
        $this->assertSame($minimum->profitPerPrintHourMicros(), $result->evaluate($cents('minimum'))->profitPerPrintHourMicros());
    }

    public function test_a_price_below_cost_gives_a_negative_profit_rounded_like_a_positive_one(): void
    {
        $evaluation = $this->smallCatalogPart()->evaluate(49);

        $this->assertLessThan(0, $evaluation->profitMicros());
        $this->assertSame(-PriceEvaluation::cents(-$evaluation->profitMicros()), PriceEvaluation::cents($evaluation->profitMicros()));
        $this->assertLessThan(0, $evaluation->marginBp());
    }

    public function test_in_a_batch_the_profit_per_hour_is_per_piece(): void
    {
        // Uma mesa de 4 pecas: 120 g e 6h40 no total -> 100 min de impressora
        // por peca.
        $result = $this->part(grams: 120, minutes: 400, quantity: 4, mode: PricingInput::MODE_BATCH);
        $evaluation = $result->evaluate(799);

        $this->assertSame(100_000, $evaluation->printMilliMinutes);
        $this->assertSame(Micros::divRoundSigned($evaluation->profitMicros() * 60, 100), $evaluation->profitPerPrintHourMicros());
        $this->assertSame(4, $evaluation->quantity);
        $this->assertSame(PriceEvaluation::cents($evaluation->profitMicros() * 4), $evaluation->toArray()['jobProfitCents']);
    }

    public function test_wholesale_is_half_the_recommended_but_never_below_the_cost_floor(): void
    {
        $result = $this->realCase();
        $recommended = $result->tiers->recommended->priceMicros;
        $floor = Micros::applyBp(Micros::divRound($result->productionCostMicros * 12_300, Rate::PER_UNIT), 13_000);

        $this->assertSame(Micros::ceilToEnding(max(Micros::applyBp($recommended, 5_000), $floor)), $result->wholesalePriceMicros);
        $this->assertSame(PriceTiers::WHOLESALE_RULE_SHARE, $result->tiers->wholesaleRule);

        // Com a fracao a 10% e o chao que manda.
        app(SettingService::class)->set(PricingSettings::KEY_WHOLESALE_SHARE_OF_RECOMMENDED_BP, 1_000);
        $low = $this->realCase();

        $this->assertSame(PriceTiers::WHOLESALE_RULE_FLOOR, $low->tiers->wholesaleRule);
        $this->assertGreaterThanOrEqual($floor, $low->wholesalePriceMicros);
    }

    public function test_the_filament_reference_warns_above_fifteen_percent(): void
    {
        // 66 g a 16,99 EUR/kg = 1,12 EUR (com IVA, como o slicer). O Bambu
        // Studio disse 1,32: 15,05% de diferenca.
        $bambu = $this->part(grams: 66, minutes: 277, quote: true, referenceCents: 132);

        $this->assertSame(1_121_340, $bambu->filamentJobCostAsWrittenMicros);
        $this->assertSame(1_505, $bambu->filamentReferenceDiffBp());
        $this->assertTrue($bambu->filamentReferenceExceeded());

        $close = $this->part(grams: 66, minutes: 277, quote: true, referenceCents: 120);
        $this->assertFalse($close->filamentReferenceExceeded());

        $this->assertNull($this->realCase()->filamentReferenceDiffBp(), 'sem referencia, sem comparacao');
    }

    /**
     * O caso de referencia do preco de mercado: o porta-utensilios canelado,
     * 130 g de PLA a 16,99 EUR/kg, 5h30 na A1 por omissao, IVA a 23%. A marca
     * portuguesa vende-o a 22,90; o IKEA tem um a 2,99.
     */
    private function utensilHolder(?int $marketCents = null, int $minutes = 330): PricingResult
    {
        return $this->part(grams: 130, minutes: $minutes, marketCents: $marketCents);
    }

    /**
     * Sem preco de mercado nada muda: os tres niveis e a revenda sao os de
     * antes desta regra existir, ao micro, e o candidato do mercado e null.
     */
    public function test_without_a_market_price_the_tiers_are_todays(): void
    {
        $result = $this->utensilHolder();
        $tiers = $result->tiers;

        // O retrato de hoje, tirado do main antes da regra do mercado.
        $this->assertSame(12_990_000, $tiers->minimum->priceMicros);
        $this->assertSame(16_490_000, $tiers->recommended->priceMicros);
        $this->assertSame(19_490_000, $tiers->premium->priceMicros);
        $this->assertSame(8_490_000, $tiers->wholesalePriceMicros);
        $this->assertSame(
            [10_560_976, 13_406_504, 15_845_528],
            [$tiers->minimum->priceExVatMicros, $tiers->recommended->priceExVatMicros, $tiers->premium->priceExVatMicros],
        );
        $this->assertSame(
            [PriceTier::RULE_PER_HOUR, PriceTier::RULE_PER_HOUR, PriceTier::RULE_PER_HOUR],
            [$tiers->minimum->rule, $tiers->recommended->rule, $tiers->premium->rule],
        );

        foreach ($tiers->all() as $tier) {
            $this->assertNull($tier->candidatesExVatMicros['market']);
            $this->assertFalse($tier->raisedForOrder);
        }

        $this->assertNull($result->marketPriceMicros);
        $this->assertNull($result->marketWarning());

        // Zero e "sem referencia", nao um mercado que paga zero.
        $this->assertEquals($result, $this->utensilHolder(marketCents: 0));
    }

    public function test_a_market_above_the_cost_rules_raises_recommended_and_premium_but_never_minimum(): void
    {
        $today = $this->utensilHolder()->tiers;
        $result = $this->utensilHolder(marketCents: 2_290);
        $tiers = $result->tiers;

        $this->assertSame(PriceTier::RULE_MARKET, $tiers->recommended->rule);
        $this->assertSame(PriceTier::RULE_MARKET, $tiers->premium->rule);
        // 22,90 sem IVA e de volta, ate a terminacao seguinte.
        $this->assertSame(22_990_000, $tiers->recommended->priceMicros);
        $this->assertSame($result->retailPriceMicros, $tiers->recommended->priceMicros);

        // O Minimo e o chao do custo: o mercado nem e candidato nele.
        $this->assertEquals($today->minimum, $tiers->minimum);
        $this->assertNull($tiers->minimum->candidatesExVatMicros['market']);

        $this->assertLessThan($tiers->recommended->priceMicros, $tiers->minimum->priceMicros);
        $this->assertLessThan($tiers->premium->priceMicros, $tiers->recommended->priceMicros);

        // A revenda sai do Recomendado, e sobe com ele.
        $this->assertGreaterThan($today->wholesalePriceMicros, $tiers->wholesalePriceMicros);
        $this->assertSame(Micros::ceilToEnding(Micros::applyBp($tiers->recommended->priceMicros, 5_000)), $tiers->wholesalePriceMicros);

        $this->assertNull($result->marketWarning(), 'o Minimo cabe no mercado');
    }

    /** Um mercado ja numa terminacao nao sobe meio euro na ida e volta do IVA. */
    public function test_a_market_price_on_an_ending_stays_there(): void
    {
        $this->assertSame(22_990_000, $this->utensilHolder(marketCents: 2_299)->tiers->recommended->priceMicros);
        $this->assertSame(24_490_000, $this->utensilHolder(marketCents: 2_449)->tiers->recommended->priceMicros);
    }

    public function test_the_premium_market_candidate_is_the_market_plus_fifteen_percent(): void
    {
        $premium = $this->utensilHolder(marketCents: 2_290)->tiers->premium;
        $marketExVat = intdiv(22_900_000 * Rate::PER_UNIT, Rate::PER_UNIT + 2_300);

        $this->assertSame(PriceTier::RULE_MARKET, $premium->rule);
        $this->assertSame(Micros::applyBp($marketExVat, 11_500), $premium->candidatesExVatMicros['market']);
        $this->assertSame(
            Micros::ceilToEnding(Micros::divRound(Micros::applyBp($marketExVat, 11_500) * (Rate::PER_UNIT + 2_300), Rate::PER_UNIT)),
            $premium->priceMicros,
        );
        $this->assertSame(26_490_000, $premium->priceMicros);
    }

    /** O mercado so ganha quando paga estritamente mais do que o custo pede. */
    public function test_a_market_below_the_cost_rules_changes_nothing(): void
    {
        $today = $this->utensilHolder()->tiers;
        $tiers = $this->utensilHolder(marketCents: 1_390)->tiers;

        $this->assertSame(PriceTier::RULE_PER_HOUR, $tiers->recommended->rule);
        $this->assertSame($today->recommended->priceMicros, $tiers->recommended->priceMicros);
        $this->assertSame($today->premium->priceMicros, $tiers->premium->priceMicros);
    }

    public function test_a_market_below_the_minimum_is_flagged_as_not_viable(): void
    {
        $today = $this->utensilHolder()->tiers;
        $result = $this->utensilHolder(marketCents: 299);
        $tiers = $result->tiers;

        $this->assertTrue($result->marketBelowMinimum());
        $this->assertSame([
            'code' => 'market_below_minimum',
            'message' => 'O mercado paga 2,99 € e o teu Mínimo é 12,99 €: com este tempo de impressão o produto não é viável. Corta tempo, acrescenta valor (nome, conjunto) ou retira-o.',
        ], $result->marketWarning());

        // Os niveis continuam validos e por ordem; o Minimo nao desce.
        $this->assertSame($today->minimum->priceMicros, $tiers->minimum->priceMicros);
        $this->assertLessThan($tiers->recommended->priceMicros, $tiers->minimum->priceMicros);
        $this->assertLessThan($tiers->premium->priceMicros, $tiers->recommended->priceMicros);
        $this->assertSame(PriceTier::RULE_PER_HOUR, $tiers->recommended->rule);
    }

    /**
     * A pergunta inversa e exata: o tempo devolvido cabe no alvo, e um minuto
     * a mais ja nao cabe.
     */
    public function test_max_print_minutes_is_the_last_minute_that_fits(): void
    {
        foreach ([12_990_000, 9_990_000, 22_900_000, 8_490_000] as $target) {
            $input = $this->input(grams: 130, minutes: 330);
            $max = $this->calculator->maxPrintMinutesFor($input, $target);

            $this->assertNotNull($max, 'alvo '.self::euros($target));
            $this->assertLessThanOrEqual($target, $this->calculator->calculate($input->withMinutes($max))->tiers->minimum->priceMicros);
            $this->assertGreaterThan($target, $this->calculator->calculate($input->withMinutes($max + 1))->tiers->minimum->priceMicros);
        }

        // Os 5h30 de hoje dao 12,99: tem de caber.
        $this->assertGreaterThanOrEqual(330, $this->calculator->maxPrintMinutesFor($this->input(grams: 130, minutes: 330), 12_990_000));
    }

    public function test_max_print_minutes_is_null_when_not_even_zero_minutes_fit(): void
    {
        $input = $this->input(grams: 130, minutes: 330);
        $zero = $this->calculator->calculate($input->withMinutes(0))->tiers->minimum->priceMicros;

        // O IKEA a 2,99: nem sem impressora nenhuma.
        $this->assertNull($this->calculator->maxPrintMinutesFor($input, 2_990_000));
        $this->assertNull($this->calculator->maxPrintMinutesFor($input, 5_490_000));
        $this->assertNull($this->calculator->maxPrintMinutesFor($input, $zero - 1));
        // No proprio Minimo a zero minutos ja cabe (e pode caber mais algum
        // tempo, ate o arredondamento saltar a terminacao seguinte).
        $this->assertNotNull($this->calculator->maxPrintMinutesFor($input, $zero));
    }

    /** Em lote, os minutos sao os da MESA, como o tempo que se escreve. */
    public function test_max_print_minutes_follows_the_batch_mode(): void
    {
        $input = $this->input(grams: 1_300, minutes: 3_300, quantity: 10, mode: PricingInput::MODE_BATCH);
        $max = $this->calculator->maxPrintMinutesFor($input, 9_990_000);

        $this->assertNotNull($max);
        $this->assertLessThanOrEqual(9_990_000, $this->calculator->calculate($input->withMinutes($max))->tiers->minimum->priceMicros);
        $this->assertGreaterThan(9_990_000, $this->calculator->calculate($input->withMinutes($max + 1))->tiers->minimum->priceMicros);
    }

    /** O mercado nao mexe no Minimo, logo tambem nao mexe na resposta. */
    public function test_max_print_minutes_ignores_the_market_price(): void
    {
        $this->assertSame(
            $this->calculator->maxPrintMinutesFor($this->input(grams: 130, minutes: 330), 12_990_000),
            $this->calculator->maxPrintMinutesFor($this->input(grams: 130, minutes: 330, marketCents: 2_290), 12_990_000),
        );
    }
}
