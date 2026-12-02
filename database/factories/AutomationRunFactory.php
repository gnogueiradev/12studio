<?php

namespace Database\Factories;

use App\Email\EmailFamily;
use App\Models\AutomationRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AutomationRun>
 */
class AutomationRunFactory extends Factory
{
    /**
     * Uma corrida de `customer` sobre uma encomenda, no passo 1.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'automation' => 'teste',
            'subject_type' => 'order',
            'subject_id' => fake()->unique()->numberBetween(1, 1_000_000),
            'step' => 1,
            'email' => mb_strtolower(fake()->unique()->safeEmail()),
            'family' => EmailFamily::CUSTOMER,
            'skip_reason' => null,
        ];
    }
}
