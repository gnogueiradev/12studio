<?php

namespace App\Models;

use Database\Factories\PromoCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Normalizer;

/**
 * Um codigo de desconto. A fonte de verdade e o backoffice: o Stripe so ve um
 * cupao de uso unico com o valor ja calculado.
 *
 * @property int $id
 * @property string $code
 * @property string $type
 * @property int $value
 * @property int $min_subtotal_cents
 * @property Carbon|null $starts_at
 * @property Carbon|null $expires_at
 * @property int|null $max_uses
 * @property int $uses_count
 * @property bool $single_use_per_email
 * @property string $channel
 * @property string|null $email
 * @property bool $is_active
 * @property Carbon|null $notified_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'code', 'type', 'value', 'min_subtotal_cents', 'starts_at', 'expires_at',
    'max_uses', 'single_use_per_email', 'channel', 'email', 'is_active',
])]
class PromoCode extends Model
{
    /** @use HasFactory<PromoCodeFactory> */
    use HasFactory;

    public const TYPE_FIXED = 'fixed';

    public const TYPE_PERCENT = 'percent';

    public const TYPES = [self::TYPE_FIXED, self::TYPE_PERCENT];

    public const CHANNEL_WELCOME = 'welcome';

    /** O codigo pessoal para voltar a comprar (App\Customers\RepeatOffers). */
    public const CHANNEL_REPEAT = 'repeat';

    // O que se pode escolher a mao. Os de boas-vindas e os de voltar a
    // comprar nascem sozinhos.
    public const MANUAL_CHANNELS = ['instagram', 'vinted', 'referral', 'store', 'other'];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'value' => 'integer',
            'min_subtotal_cents' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'max_uses' => 'integer',
            'uses_count' => 'integer',
            'single_use_per_email' => 'boolean',
            'is_active' => 'boolean',
            'notified_at' => 'datetime',
        ];
    }

    /** @return HasMany<PromoCodeRedemption, $this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(PromoCodeRedemption::class);
    }

    /**
     * Gerado pela loja para um email (boas-vindas, voltar a comprar): no
     * backoffice nao muda de canal nem de email.
     */
    public function isAutomatic(): bool
    {
        return in_array($this->channel, [self::CHANNEL_WELCOME, self::CHANNEL_REPEAT], true);
    }

    /**
     * O desconto sobre um subtotal: o fixo nunca passa do subtotal e o
     * percentual arredonda ao centimo, sem floats.
     */
    public function discountFor(int $subtotalCents): int
    {
        if ($this->type === self::TYPE_PERCENT) {
            return intdiv($subtotalCents * $this->value + 50, 100);
        }

        return min($this->value, $subtotalCents);
    }

    /**
     * A forma unica de comparar emails entre codigos e encomendas.
     *
     * Em NFC antes de baixar: o mesmo "á" pode chegar composto ou
     * decomposto (a + acento), e eram dois emails para um codigo de uma so
     * vez. Num email so ASCII nao muda nada.
     */
    public static function normalizeEmail(?string $email): ?string
    {
        $email = trim((string) $email);
        $email = Str::lower(Normalizer::normalize($email, Normalizer::FORM_C) ?: $email);

        return $email === '' ? null : $email;
    }

    /**
     * A caixa de correio por tras de um email, para os codigos que sao um por
     * pessoa (as boas-vindas): sem o "+etiqueta" e, no Gmail, sem os pontos
     * e com googlemail.com como gmail.com. "ana+1@" e "a.n.a@gmail.com"
     * chegam a mesma caixa e levavam cada um o seu codigo (revisao de
     * seguranca de 2026-11-27). So para comparar: o codigo continua no
     * email com que a pessoa se registou.
     */
    public static function inboxOf(?string $email): ?string
    {
        $email = self::normalizeEmail($email);

        if ($email === null || ! str_contains($email, '@')) {
            return $email;
        }

        [$local, $domain] = explode('@', $email, 2);
        $local = Str::before($local, '+');

        if (in_array($domain, ['gmail.com', 'googlemail.com'], true)) {
            $local = str_replace('.', '', $local);
            $domain = 'gmail.com';
        }

        return $local.'@'.$domain;
    }

    /**
     * Tem limite de usos (contados, um por email ou pessoal): os usos em
     * curso contam, a compra que o aplica fica com a sessao mais curta do
     * Stripe e o "Pagar" passa por um cadeado do codigo.
     */
    public function isLimited(): bool
    {
        return $this->max_uses !== null || $this->single_use_per_email || $this->email !== null;
    }

    public static function normalizeCode(string $code): string
    {
        return Str::upper(trim($code));
    }
}
