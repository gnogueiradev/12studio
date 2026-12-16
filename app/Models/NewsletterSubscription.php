<?php

namespace App\Models;

use App\Newsletter\NewsletterTopics;
use Carbon\CarbonImmutable;
use Database\Factories\NewsletterSubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma inscricao na newsletter. Uma linha por email, em minusculas.
 * `pending` e um pedido ainda por confirmar; so `confirmed` recebe. Uma
 * inscricao por confirmar ha mais de 30 dias sai: e um email, dado pessoal.
 *
 * `topics` sao os temas que a pessoa aceitou (`NewsletterTopics`). Nulo nas
 * inscricoes v1: so o resumo mensal (`topicList()`).
 *
 * @property int $id
 * @property string $email
 * @property int|null $user_id
 * @property string $status
 * @property string $source
 * @property int $consent_version
 * @property list<string>|null $topics
 * @property string|null $locale
 * @property string|null $confirmation_token_hash
 * @property CarbonImmutable|null $confirmation_sent_at
 * @property CarbonImmutable|null $confirmed_at
 * @property CarbonImmutable|null $unsubscribed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'email', 'user_id', 'status', 'source', 'consent_version', 'topics', 'locale',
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

    /** A caixa do "Criar conta", ligada quando o email se confirma. */
    public const SOURCE_REGISTRATION = 'registration';

    public const SOURCE_PURCHASE = 'purchase';

    public const SOURCE_ACCOUNT = 'account';

    public const SOURCE_WAITLIST = 'waitlist';

    /** O formulario do rodape da montra. */
    public const SOURCE_FOOTER = 'footer';

    /** O centro de preferencias, quem volta a escolher temas depois de sair. */
    public const SOURCE_PREFERENCES = 'preferences';

    /** A caixa de novidades, ofertas e lembretes do finalizar, depois de pagar (CheckoutSignup). */
    public const SOURCE_CHECKOUT = 'checkout';

    /**
     * A versao do texto da caixa que a pessoa viu ao aceitar. A 1 prometia
     * novidades e promocoes, 1 por mes; a 2 fala dos temas e grava-os.
     */
    public const CONSENT_VERSION = 2;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'consent_version' => 'integer',
            'topics' => 'array',
            'confirmation_sent_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /**
     * Os temas que aceitou; sem `topics` (v1), so o resumo mensal.
     *
     * @return list<string>
     */
    public function topicList(): array
    {
        return $this->topics === null ? NewsletterTopics::LEGACY : NewsletterTopics::normalize($this->topics);
    }

    public function accepts(string $topic): bool
    {
        return in_array($topic, $this->topicList(), true);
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
