<?php

namespace App\Models;

use App\Email\Suppressions;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Quem disse "nao quero mais lembretes de carrinho". Guarda so o hash do
 * email (Suppressions::hash): nao e dado pessoal legivel. So uma caixa
 * marcada com o email provado (o cliente com sessao, o email da conta) o
 * levanta (CartEmail::remember, R2): qualquer pessoa escreve o email de
 * outra no checkout. O apagamento RGPD nao o levanta (R14).
 *
 * @property int $id
 * @property string $email_hash
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['email_hash', 'created_at'])]
class ReminderOptOut extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'reminder_opt_outs';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    public static function blocks(string $email): bool
    {
        return static::query()->where('email_hash', Suppressions::hash($email))->exists();
    }

    public static function add(string $email): void
    {
        $hash = Suppressions::hash($email);

        if (! static::query()->where('email_hash', $hash)->exists()) {
            static::query()->create(['email_hash' => $hash, 'created_at' => now()]);
        }
    }

    public static function lift(string $email): void
    {
        static::query()->where('email_hash', Suppressions::hash($email))->delete();
    }

    public static function addedAt(string $email): ?CarbonImmutable
    {
        /** @var static|null $row */
        $row = static::query()->where('email_hash', Suppressions::hash($email))->first();

        return $row?->created_at;
    }
}
