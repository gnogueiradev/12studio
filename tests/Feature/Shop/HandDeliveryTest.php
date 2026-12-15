<?php

namespace Tests\Feature\Shop;

use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\HandDelivery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

class HandDeliveryTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    /** @param  list<string>  $codes */
    private function save(bool $enabled, array $codes): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_HAND_DELIVERY, [
            'enabled' => $enabled,
            'postal_codes' => $codes,
        ]);
    }

    public function test_it_is_off_until_the_owner_turns_it_on(): void
    {
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');

        $hand = app(HandDelivery::class);

        $this->assertFalse($hand->available());
        $this->assertSame(StoreSettings::HAND_DELIVERY_DEFAULT_POSTAL_CODES, $hand->postalCodes());
    }

    public function test_a_four_digit_code_covers_every_address_in_it(): void
    {
        $this->save(true, ['4400']);
        $hand = app(HandDelivery::class);

        $this->assertTrue($hand->covers('4400-123'));
        $this->assertTrue($hand->covers('4400-999'));
        $this->assertFalse($hand->covers('4420-001'));
    }

    public function test_a_seven_digit_code_covers_only_itself(): void
    {
        $this->save(true, ['4430-001']);
        $hand = app(HandDelivery::class);

        $this->assertTrue($hand->covers('4430-001'));
        $this->assertFalse($hand->covers('4430-002'));
    }

    public function test_it_needs_the_shop_selling(): void
    {
        $this->fakeStripe();
        $this->save(true, ['4400']);

        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'off');
        $this->assertFalse(app(HandDelivery::class)->available());

        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        $this->assertTrue(app(HandDelivery::class)->available());
    }
}
