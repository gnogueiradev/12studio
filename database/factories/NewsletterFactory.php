<?php

namespace Database\Factories;

use App\Models\Newsletter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Newsletter>
 */
class NewsletterFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subject' => fake()->sentence(4),
            'preheader' => null,
            'sections' => [
                ['type' => 'heading', 'text' => 'Olá'],
                ['type' => 'text', 'html' => '<p>Novidades do mês.</p>'],
            ],
            'status' => Newsletter::STATUS_DRAFT,
        ];
    }
}
