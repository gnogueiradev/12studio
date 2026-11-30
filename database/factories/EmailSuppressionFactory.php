<?php

namespace Database\Factories;

use App\Email\Suppressions;
use App\Models\EmailSuppression;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmailSuppression>
 */
class EmailSuppressionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $email = mb_strtolower(fake()->unique()->safeEmail());

        return [
            'email' => $email,
            'email_hash' => Suppressions::hash($email),
            'reason' => EmailSuppression::REASON_MANUAL,
            'source' => null,
        ];
    }
}
