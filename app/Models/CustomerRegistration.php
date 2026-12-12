<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * Uma conta criada na montra, a espera de que o email se confirme. Guarda o
 * hash da palavra-passe escolhida e o hash do segredo do link, nunca os dois
 * em claro. Usada ou expirada ha mais de um dia, sai: e um email, dado pessoal.
 *
 * @property int $id
 * @property string $email
 * @property string $name
 * @property string $password
 * @property string $token_hash
 * @property bool $newsletter
 * @property string|null $locale
 * @property string|null $return_to
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $used_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['email', 'name', 'password', 'token_hash', 'newsletter', 'locale', 'return_to', 'expires_at', 'used_at'])]
#[Hidden(['password', 'token_hash'])]
class CustomerRegistration extends Model
{
    use Prunable;

    /**
     * Sem o cast `hashed`: quem cria ja manda o hash (`Hash::make`), e o
     * valor passa tal e qual para `users.password` na confirmacao.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'newsletter' => 'boolean',
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        $limit = now()->subDay();

        return static::query()
            ->where('used_at', '<', $limit)
            ->orWhere('expires_at', '<', $limit);
    }
}
