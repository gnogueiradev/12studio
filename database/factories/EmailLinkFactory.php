<?php

namespace Database\Factories;

use App\Models\EmailLink;
use App\Models\OutboundEmail;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<EmailLink>
 */
class EmailLinkFactory extends Factory
{
    /**
     * Um link de um email da caixa de saida, ainda sem cliques.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'outbound_email_id' => OutboundEmail::factory(),
            'token' => Str::random(EmailLink::TOKEN_LENGTH),
            'url' => rtrim((string) config('app.url'), '/').'/produtos/'.fake()->unique()->slug(2),
            'clicks' => 0,
        ];
    }

    /** O `url_hash` segue sempre o `url`. */
    public function configure(): static
    {
        return $this->afterMaking(function (EmailLink $link): void {
            $link->url_hash = EmailLink::hashOf($link->url);
        });
    }
}
