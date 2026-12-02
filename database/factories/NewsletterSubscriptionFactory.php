<?php

namespace Database\Factories;

use App\Models\NewsletterSubscription;
use App\Newsletter\NewsletterTopics;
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
            // Um estado real de producao: o consentimento v2 com os quatro temas.
            'consent_version' => NewsletterSubscription::CONSENT_VERSION,
            'topics' => NewsletterTopics::ALL,
            'confirmed_at' => now(),
        ];
    }

    /** Uma inscricao antiga (v1): sem temas, so aceitou o resumo mensal. */
    public function legacy(): static
    {
        return $this->state(fn (): array => [
            'consent_version' => 1,
            'topics' => null,
        ]);
    }

    /**
     * @param  list<string>  $topics
     */
    public function withTopics(array $topics): static
    {
        return $this->state(fn (): array => [
            'consent_version' => NewsletterSubscription::CONSENT_VERSION,
            'topics' => $topics,
        ]);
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
