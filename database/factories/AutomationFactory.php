<?php

namespace Database\Factories;

use App\Models\Automation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Automation>
 */
class AutomationFactory extends Factory
{
    /**
     * Uma automacao desligada, sem definicoes.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'key' => fake()->unique()->lexify('automacao_????'),
            'enabled_at' => null,
            'enabled_by' => null,
            'settings' => null,
        ];
    }

    public function enabled(): static
    {
        return $this->state(fn (): array => ['enabled_at' => now()]);
    }
}
