<?php

namespace Database\Factories;

use App\Models\GiftCampaign;
use App\Models\Variant;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<GiftCampaign>
 */
class GiftCampaignFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Lançamento '.fake()->unique()->numberBetween(1, 99999),
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(7),
            'is_active' => true,
        ];
    }

    public function running(): static
    {
        return $this->state(fn (): array => [
            'starts_at' => now()->subHour(),
            'ends_at' => now()->addHour(),
            'is_active' => true,
        ]);
    }

    public function scheduled(): static
    {
        return $this->state(fn (): array => [
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDays(2),
            'is_active' => true,
        ]);
    }

    public function ended(): static
    {
        return $this->state(fn (): array => [
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subDay(),
            'is_active' => true,
        ]);
    }

    /** Um escalao com as variantes dadas, criado depois da campanha. */
    public function withTier(int $minCents, Variant ...$variants): static
    {
        return $this->afterCreating(function (GiftCampaign $campaign) use ($minCents, $variants): void {
            $tier = $campaign->tiers()->create(['min_cents' => $minCents, 'sort_order' => $minCents]);
            $tier->variants()->attach(array_map(fn (Variant $variant): int => $variant->id, $variants));
        });
    }
}
