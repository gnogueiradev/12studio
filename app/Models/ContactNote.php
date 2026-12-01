<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Uma nota da equipa sobre um contacto (`App\Marketing\Contacts`). Prende-se
 * ao email, guardado normalizado, porque o contacto nao tem tabela. O autor
 * (`user_id`) fica a null se a conta sair.
 *
 * @property int $id
 * @property string $email
 * @property int|null $user_id
 * @property string $body
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['email', 'user_id', 'body'])]
class ContactNote extends Model
{
    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Guardado como se compara: minusculas e sem espacos. Uma nota sem email
     * nao e de ninguem.
     *
     * @return Attribute<string, string>
     */
    protected function email(): Attribute
    {
        return Attribute::make(set: function (string $value): string {
            $email = PromoCode::normalizeEmail($value);

            if ($email === null) {
                throw new InvalidArgumentException('Uma nota de contacto precisa de um email.');
            }

            return $email;
        });
    }
}
