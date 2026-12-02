<?php

namespace Tests\Feature\Email;

use App\Email\SendingRules;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SendingRulesTest extends TestCase
{
    use RefreshDatabase;

    private function rules(): SendingRules
    {
        return app(SendingRules::class);
    }

    public function test_without_saved_values_it_uses_the_config(): void
    {
        $rules = $this->rules();

        self::assertSame(9, $rules->opens());
        self::assertSame(20, $rules->closes());
        self::assertSame(1, $rules->dailyCap());
        self::assertSame(['opens' => 9, 'closes' => 20, 'daily_cap' => 1], $rules->toArray());
    }

    public function test_update_saves_the_three_values(): void
    {
        $this->rules()->update(10, 18, 2);

        $fresh = new SendingRules(new SettingService);

        self::assertSame(10, $fresh->opens());
        self::assertSame(18, $fresh->closes());
        self::assertSame(2, $fresh->dailyCap());
    }

    public function test_a_saved_value_outside_the_range_falls_back_to_the_default(): void
    {
        app(SettingService::class)->set(SendingRules::KEY_OPENS, 3);
        app(SettingService::class)->set(SendingRules::KEY_CLOSES, 23);
        app(SettingService::class)->set(SendingRules::KEY_DAILY_CAP, 'muitos');

        $fresh = new SendingRules(new SettingService);

        self::assertSame(9, $fresh->opens());
        self::assertSame(20, $fresh->closes());
        self::assertSame(1, $fresh->dailyCap());
    }

    public function test_each_field_falls_back_on_its_own(): void
    {
        app(SettingService::class)->set(SendingRules::KEY_DAILY_CAP, 2);

        $fresh = new SendingRules(new SettingService);

        self::assertSame(9, $fresh->opens());
        self::assertSame(20, $fresh->closes());
        self::assertSame(2, $fresh->dailyCap());
    }
}
