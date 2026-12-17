<?php

namespace Tests\Feature\Shop;

use App\Services\OrderTotalsCalculator;
use App\Shop\ShippingZones;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ShippingZonesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'shop.shipping.national_cents' => 450,
            'shop.shipping.free_above_cents' => 2500,
            'shop.shipping.zones.eu.cents' => 990,
            'shop.shipping.zones.world.cents' => null,
        ]);
    }

    /**
     * @return array<string, array{0: string|null, 1: string|null, 2: string}>
     */
    public static function addresses(): array
    {
        return [
            'sem pais e Portugal' => [null, null, ShippingZones::IBERIA],
            'Portugal' => ['PT', '4400-123', ShippingZones::IBERIA],
            'Portugal em minusculas' => ['pt', null, ShippingZones::IBERIA],
            'Espanha peninsular' => ['ES', '28013', ShippingZones::IBERIA],
            'Espanha sem codigo postal' => ['ES', null, ShippingZones::IBERIA],
            'Canarias' => ['ES', '35001', ShippingZones::WORLD],
            'Tenerife' => ['ES', '38001', ShippingZones::WORLD],
            'Ceuta' => ['ES', '51001', ShippingZones::WORLD],
            'Melilla' => ['ES', '52001', ShippingZones::WORLD],
            'Franca' => ['FR', '75001', ShippingZones::EU],
            'Alemanha' => ['DE', null, ShippingZones::EU],
            'Grecia' => ['GR', null, ShippingZones::EU],
            'Reino Unido' => ['GB', null, ShippingZones::WORLD],
            'Suica' => ['CH', null, ShippingZones::WORLD],
            'Estados Unidos' => ['US', null, ShippingZones::WORLD],
        ];
    }

    #[DataProvider('addresses')]
    public function test_the_zone_comes_from_the_address(?string $country, ?string $postalCode, string $zone): void
    {
        $this->assertSame($zone, ShippingZones::zone($country, $postalCode));
    }

    public function test_spain_pays_like_portugal_including_free_shipping(): void
    {
        $calculator = app(OrderTotalsCalculator::class);

        $this->assertSame(450, $calculator->suggestedShippingTo(2499, 'ES', '28013'));
        $this->assertSame(0, $calculator->suggestedShippingTo(2500, 'ES', '28013'));
        $this->assertSame(450, $calculator->suggestedShippingTo(2499, 'PT'));
        $this->assertSame(0, $calculator->suggestedShippingTo(2500, null));
    }

    public function test_the_rest_of_the_eu_pays_its_own_rate_and_never_ships_free(): void
    {
        $calculator = app(OrderTotalsCalculator::class);

        $this->assertSame(990, $calculator->suggestedShippingTo(1000, 'FR'));
        $this->assertSame(990, $calculator->suggestedShippingTo(100000, 'DE'));
    }

    public function test_a_zone_without_a_rate_is_left_to_agree_with_the_customer(): void
    {
        $calculator = app(OrderTotalsCalculator::class);

        $this->assertNull($calculator->suggestedShippingTo(1000, 'US'));
        $this->assertNull($calculator->suggestedShippingTo(1000, 'ES', '35001'));
    }
}
