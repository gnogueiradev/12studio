<?php

namespace Database\Factories;

use App\Email\EmailFamily;
use App\Models\OutboundEmail;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OutboundEmail>
 */
class OutboundEmailFactory extends Factory
{
    /**
     * Um email direto (sem `source_id`), a espera.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email' => mb_strtolower(fake()->unique()->safeEmail()),
            'family' => EmailFamily::TRANSACTIONAL,
            'kind' => 'order_confirmation',
            'source_type' => null,
            'source_id' => null,
            'status' => OutboundEmail::STATUS_QUEUED,
            'attempts' => 0,
        ];
    }
}
