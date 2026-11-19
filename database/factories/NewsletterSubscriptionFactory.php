<?php

namespace Database\Factories;

use App\Models\NewsletterSubscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NewsletterSubscription>
 */
class NewsletterSubscriptionFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Em minusculas, como o servico grava.
            'email' => mb_strtolower(fake()->unique()->safeEmail()),
            'status' => NewsletterSubscription::STATUS_CONFIRMED,
            'source' => NewsletterSubscription::SOURCE_ACCOUNT,
            'consent_version' => NewsletterSubscription::CONSENT_VERSION,
            'confirmed_at' => now(),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (): array => [
            'status' => NewsletterSubscription::STATUS_PENDING,
            'confirmed_at' => null,
            'confirmation_sent_at' => now(),
        ]);
    }

    public function unsubscribed(): static
    {
        return $this->state(fn (): array => [
            'status' => NewsletterSubscription::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now(),
        ]);
    }
}
