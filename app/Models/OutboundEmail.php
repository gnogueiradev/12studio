<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\OutboundEmailFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Um email que a loja manda, a uma pessoa. A caixa de saida de todas as
 * familias (`App\Email\EmailFamily`); a newsletter tem uma linha por inscricao.
 * Antes um email perdido do que um repetido:
 *
 * - `queued`: a espera (com `next_attempt_at`, so a partir dessa hora: horas
 *   de silencio ou limite diario, ver `App\Email\OutboxGate`);
 * - `sending`: reservado de forma atomica mesmo antes de ir ao servidor;
 * - `sent`: o servidor aceitou;
 * - `failed`: falhou de vez (o admin pode repor as `failed` da newsletter);
 * - `unknown`: ficou em `sending` mais do que `newsletter.stale_minutes` (um
 *   crash a meio), ou caiu depois de o servidor aceitar o DATA. Nunca se
 *   reenvia;
 * - `skipped`: nao saiu de proposito; o motivo fica em `skip_reason` (os
 *   `REASON_*` de `App\Email\GateDecision`).
 *
 * Sai ao fim de 24 meses, contados do envio (ou da criacao, se nunca saiu).
 *
 * @property int $id
 * @property string $email
 * @property string $family
 * @property string $kind
 * @property string|null $source_type
 * @property int|null $source_id
 * @property int|null $newsletter_subscription_id
 * @property string $status
 * @property string|null $skip_reason
 * @property int $attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $reserved_at
 * @property CarbonImmutable|null $sent_at
 * @property string|null $provider_message_id
 * @property string|null $problem
 * @property int|null $automation_run_id
 * @property int|null $template_version
 * @property string|null $topic
 * @property string|null $locale
 * @property string|null $variant
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'email', 'family', 'kind', 'source_type', 'source_id', 'newsletter_subscription_id',
    'status', 'skip_reason', 'attempts', 'next_attempt_at', 'reserved_at', 'sent_at',
    'provider_message_id', 'problem', 'automation_run_id', 'template_version', 'topic', 'locale', 'variant',
])]
class OutboundEmail extends Model
{
    /** @use HasFactory<OutboundEmailFactory> */
    use HasFactory, Prunable;

    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUS_SKIPPED = 'skipped';

    /** `source_type` das linhas da newsletter; o `source_id` e o id da newsletter. */
    public const SOURCE_NEWSLETTER = 'newsletter';

    /** `source_type` das linhas das automacoes; o `source_id` e o id da corrida (`automation_run_id`). */
    public const SOURCE_AUTOMATION = 'automation';

    public const KIND_NEWSLETTER = 'newsletter';

    public const RETENTION_MONTHS = 24;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'source_id' => 'integer',
            'newsletter_subscription_id' => 'integer',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'reserved_at' => 'datetime',
            'sent_at' => 'datetime',
            'automation_run_id' => 'integer',
            'template_version' => 'integer',
        ];
    }

    /**
     * O Message-ID como se guarda em `provider_message_id`: sem espacos e sem
     * os `<>` a volta, que uns servidores poem e outros nao. Os avisos do
     * servidor de email (bounces, queixas) comparam-se assim.
     */
    public static function normalizeMessageId(?string $messageId): ?string
    {
        $messageId = trim((string) $messageId);

        if (str_starts_with($messageId, '<') && str_ends_with($messageId, '>')) {
            $messageId = trim(substr($messageId, 1, -1));
        }

        return $messageId === '' ? null : $messageId;
    }

    /** @return BelongsTo<NewsletterSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(NewsletterSubscription::class, 'newsletter_subscription_id');
    }

    /**
     * Os links para o proprio site que este email levou com token
     * (App\Email\Tracking\TrackedLinks).
     *
     * @return HasMany<EmailLink, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(EmailLink::class);
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->whereRaw('coalesce(sent_at, created_at) < ?', [now()->subMonths(self::RETENTION_MONTHS)]);
    }
}
