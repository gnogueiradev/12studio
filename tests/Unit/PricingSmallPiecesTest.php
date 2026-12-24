<?php

namespace Tests\Unit;

use App\Services\PricingCalculator;
use App\Services\PricingSettings;
use App\Services\SettingService;
use App\Support\Micros;
use App\Support\PriceTier;
use App\Support\PricingInput;
use App\Support\PricingResult;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A calibracao das pecas pequenas, LIGADA — o phpunit.xml desliga-a para os
 * testes que fixam a formula ao micro, e aqui volta a ligar-se com config().
 *
 * Os numeros sao os de producao a 24 dez 2026: PLA Mate a 16,99 EUR/kg, a
 * Bambu Lab A1 por omissao, mao de obra a 10 EUR/h e IVA a 23%. Antes dela,
 * as mesmas pecas davam os precos que cada teste diz no comentario.
 */
class PricingSmallPiecesTest extends TestCase
{
    use RefreshDatabase;

    private PricingCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        config(['pricing.small_piece_calibration' => true]);
        app(SettingService::class)->set(PricingSettings::KEY_LABOR_RATE_MICROS_PER_HOUR, 10_000_000);

        $this->calculator = app(PricingCalculator::class);
    }

    private function part(
        int $grams,
        int $minutes,
        ?int $activeLaborMinutes = null,
        bool $quote = false,
        int $colorChanges = 0,
        int $quantity = 1,
        string $mode = PricingInput::MODE_PER_UNIT,
    ): PricingResult {
        return $this->calculator->calculate(new PricingInput(
            mode: $mode,
            weightGrams: $grams,
            minutes: $minutes,
            pricePerKgCents: 1_699,
            printerPowerWatts: 145,
            printerPurchasePriceCents: 40_000,
            printerLifetimeHours: 4_000,
            printerMaintenanceMicrosPerHour: 40_000,
            vatRateBp: 2_300,
            activeLaborMinutes: $activeLaborMinutes,
            quantity: $quantity,
            quote: $quote,
            manualColorChanges: $colorChanges,
        ));
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function cents(PricingResult $result): array
    {
        return [
            Micros::toCents($result->tiers->minimum->priceMicros),
            Micros::toCents($result->tiers->recommended->priceMicros),
            Micros::toCents($result->tiers->premium->priceMicros),
        ];
    }

    public function test_the_default_labor_follows_the_weight_of_the_piece(): void
    {
        $settings = app(PricingSettings::class);

        $this->assertSame(2, $settings->defaultActiveLaborMinutesFor(1));
        $this->assertSame(2, $settings->defaultActiveLaborMinutesFor(15));
        $this->assertSame(3, $settings->defaultActiveLaborMinutesFor(16));
        $this->assertSame(3, $settings->defaultActiveLaborMinutesFor(30));
        $this->assertSame(4, $settings->defaultActiveLaborMinutesFor(31));
        $this->assertSame(4, $settings->defaultActiveLaborMinutesFor(45));
        $this->assertSame(5, $settings->defaultActiveLaborMinutesFor(46));
        $this->assertSame(5, $settings->defaultActiveLaborMinutesFor(5_000), 'nunca acima do tecto das definicoes');
    }

    public function test_the_ladder_never_goes_above_the_setting_and_can_be_switched_off(): void
    {
        $settings = app(PricingSettings::class);

        app(SettingService::class)->set(PricingSettings::KEY_ACTIVE_LABOR_MINUTES, 3);
        $this->assertSame(3, $settings->defaultActiveLaborMinutesFor(200));

        app(SettingService::class)->set(PricingSettings::KEY_ACTIVE_LABOR_MINUTES, 1);
        $this->assertSame(1, $settings->defaultActiveLaborMinutesFor(5), 'o tecto abaixo do degrau de partida ganha');

        app(SettingService::class)->set(PricingSettings::KEY_ACTIVE_LABOR_MINUTES, 5);
        config(['pricing.labor_grams_per_extra_minute' => 0]);
        $this->assertSame(5, $settings->defaultActiveLaborMinutesFor(5), 'as gramas a zero desligam a escada');

        config(['pricing.labor_grams_per_extra_minute' => 15, 'pricing.small_piece_calibration' => false]);
        $this->assertSame(5, $settings->defaultActiveLaborMinutesFor(5));
    }

    public function test_a_keyring_is_priced_like_a_keyring(): void
    {
        // Antes: 5 min de trabalho, 4,49 / 4,99 / 5,49.
        $result = $this->part(grams: 5, minutes: 15);

        $this->assertSame(2, $result->laborMinutes);
        $this->assertSame([299, 349, 399], $this->cents($result));
        $this->assertSame(PriceTier::RULE_MARGIN, $result->tiers->minimum->rule);
    }

    public function test_the_minutes_written_on_the_piece_always_win(): void
    {
        $result = $this->part(grams: 5, minutes: 15, activeLaborMinutes: 5);

        $this->assertSame(5, $result->laborMinutes);
        // Os 5 min de antes, agora so com o degrau fino: 3,99 em vez de 4,49.
        $this->assertSame(399, Micros::toCents($result->tiers->minimum->priceMicros));

        $this->assertSame(0, $this->part(grams: 5, minutes: 15, activeLaborMinutes: 0)->laborMinutes, 'zero e "nao leva trabalho", nao e vazio');
    }

    public function test_medium_and_large_pieces_do_not_move(): void
    {
        // 46 g ja leva os 5 min, e a revenda acima de 3 EUR o degrau de 0,50.
        $this->assertSame([699, 749, 799], $this->cents($this->part(grams: 46, minutes: 90)));
        $this->assertSame([799, 849, 899], $this->cents($this->part(grams: 60, minutes: 120)));
        $this->assertSame([1_549, 1_899, 2_199], $this->cents($this->part(grams: 150, minutes: 360)));
        $this->assertSame([2_949, 3_699, 4_249], $this->cents($this->part(grams: 300, minutes: 720)));
    }

    public function test_a_light_slow_piece_is_still_paid_by_the_hour(): void
    {
        // Antes 6,49: o trabalho desce, o lucro por hora de impressora fica.
        $result = $this->part(grams: 15, minutes: 150);

        $this->assertSame(PriceTier::RULE_PER_HOUR, $result->tiers->minimum->rule);
        $this->assertSame([549, 699, 849], $this->cents($result));
    }

    public function test_in_a_batch_the_ladder_uses_the_weight_of_one_piece(): void
    {
        // Mesa de 10 porta-chaves de 5 g: 5 min de mesa + 2 min por peca.
        $result = $this->part(grams: 50, minutes: 150, quantity: 10, mode: PricingInput::MODE_BATCH);

        $this->assertSame(25, $result->laborMinutes);
        $this->assertSame([299, 349, 399], $this->cents($result));
    }

    public function test_the_quote_extras_are_charged_at_cost_outside_the_margin_chain(): void
    {
        // A etiqueta de 4 g com 2 trocas de cor: antes 19,49 / 19,99 / 20,49,
        // decidido pela margem sobre os 30 min de trabalho.
        $result = $this->part(grams: 4, minutes: 20, quote: true, colorChanges: 2);

        $this->assertSame(30, $result->laborMinutes, 'o trabalho do orcamento continua todo no custo');
        $this->assertGreaterThan(0, $result->quoteExtrasCostMicros);
        $this->assertLessThan($result->productionCostMicros, $result->quoteExtrasCostMicros);
        $this->assertSame([1_299, 1_649, 1_899], $this->cents($result));
        $this->assertSame(PriceTier::RULE_MIN_JOB, $result->tiers->minimum->rule, 'quem garante o lucro do orcamento e o lucro minimo do trabalho');

        // Nenhum nivel fica abaixo do custo todo mais o lucro minimo do trabalho.
        $this->assertGreaterThanOrEqual(
            $result->productionCostMicros + Micros::fromCents(500),
            $result->tiers->minimum->priceExVatMicros,
        );
    }

    public function test_a_catalog_piece_has_no_quote_extras(): void
    {
        $this->assertSame(0, $this->part(grams: 4, minutes: 20, colorChanges: 2)->quoteExtrasCostMicros);
    }

    public function test_a_quote_never_costs_less_than_the_same_piece_in_the_catalog(): void
    {
        foreach ([[5, 15], [30, 90], [150, 360]] as [$grams, $minutes]) {
            $catalog = $this->cents($this->part(grams: $grams, minutes: $minutes));
            $quote = $this->cents($this->part(grams: $grams, minutes: $minutes, quote: true));

            foreach ([0, 1, 2] as $tier) {
                $this->assertGreaterThanOrEqual($catalog[$tier], $quote[$tier], "{$grams} g, nivel {$tier}");
            }
        }

        // 150 g / 6 h em orcamento: antes 22,99 / 23,49 / 24,99.
        $this->assertSame([1_849, 2_249, 2_499], $this->cents($this->part(grams: 150, minutes: 360, quote: true)));
    }

    public function test_switched_off_the_calculator_does_the_old_sum(): void
    {
        config(['pricing.small_piece_calibration' => false]);

        $this->assertSame([449, 499, 549], $this->cents($this->part(grams: 5, minutes: 15)));
        $this->assertSame([1_949, 1_999, 2_049], $this->cents($this->part(grams: 4, minutes: 20, quote: true, colorChanges: 2)));
    }

    public function test_a_longer_print_never_gets_cheaper_across_the_fine_step_boundary(): void
    {
        $previous = 0;

        foreach (range(0, 600, 5) as $minutes) {
            $price = $this->part(grams: 20, minutes: $minutes)->tiers->minimum->priceMicros;
            $this->assertGreaterThanOrEqual($previous, $price, "{$minutes} min");
            $previous = $price;
        }
    }
}
