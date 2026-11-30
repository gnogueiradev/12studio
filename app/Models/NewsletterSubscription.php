<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\NewsletterSubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma inscricao na newsletter mensal. Uma linha por email, em minusculas.
 * `pending` e um pedido ainda por confirmar; so `confirmed` recebe. Uma
 * inscricao por confirmar ha mais de 30 dias sai: e um email, dado pessoal.
 *
 * @property int $id
 * @property string $email
 * @property int|null $user_id
 * @property string $status
 * @property string $source
 * @property int $consent_version
 * @property string|null $confirmation_token_hash
 * @property CarbonImmutable|null $confirmation_sent_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $unsubscribed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'email', 'user_id', 'status', 'source', 'consent_version',
    'confirmation_token_hash', 'confirmation_sent_at', 'confirmed_at', 'unsubscribed_at',
])]
class NewsletterSubscription extends Model
{
    /** @use HasFactory<NewsletterSubscriptionFactory> */
    use HasFactory, Prunable;

    public const STATUS_PENDING = 'pending';

    public const STATUS_CONFIRMED = 'confirmed';

    public const STATUS_UNSUBSCRIBED = 'unsubscribed';

    public const SOURCE_LOGIN_LINK = 'login_link';

    public const SOURCE_GOOGLE = 'google';

    public const SOURCE_PURCHASE = 'purchase';

    public const SOURCE_ACCOUNT = 'account';

    public const SOURCE_WAITLIST = 'waitlist';

    /** A versao do texto da caixa que a pessoa viu ao aceitar. */
    public const CONSENT_VERSION = 1;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'consent_version' => 'integer',
            'confirmation_sent_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()
            ->where('status', self::STATUS_PENDING)
            ->whereRaw('coalesce(confirmation_sent_at, created_at) < ?', [now()->subDays(30)]);
    }
}
