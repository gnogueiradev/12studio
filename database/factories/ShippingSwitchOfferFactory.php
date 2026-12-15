<?php

namespace Database\Factories;

use App\Models\Order;
use App\Models\ShippingSwitchOffer;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ShippingSwitchOffer>
 */
class ShippingSwitchOfferFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory()->paid(),
            'token' => Str::random(64),
            'amount_cents' => 450,
            'status' => ShippingSwitchOffer::OFFERED,
            'offered_at' => now(),
        ];
    }

    public function withdrawn(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => ShippingSwitchOffer::WITHDRAWN,
            'withdrawn_at' => now(),
        ]);
    }
}
