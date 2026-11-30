<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\NewsletterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uma newsletter mensal. So se escreve enquanto e rascunho; depois de sair
 * fica como foi enviada.
 *
 * @property int $id
 * @property string $subject
 * @property string|null $preheader
 * @property array<int, array<string, mixed>> $sections
 * @property string $status
 * @property string|null $html
 * @property string|null $text
 * @property int $recipients_count
 * @property int $sent_count
 * @property int $failed_count
 * @property int $unknown_count
 * @property int|null $created_by
 * @property CarbonImmutable|null $started_at
 * @property CarbonImmutable|null $finished_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'subject', 'preheader', 'sections', 'status', 'html', 'text',
    'recipients_count', 'sent_count', 'failed_count', 'unknown_count',
    'created_by', 'started_at', 'finished_at',
])]
class Newsletter extends Model
{
    /** @use HasFactory<NewsletterFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sections' => 'array',
            'recipients_count' => 'integer',
            'sent_count' => 'integer',
            'failed_count' => 'integer',
            'unknown_count' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<NewsletterDelivery, $this> */
    public function deliveries(): HasMany
    {
        return $this->hasMany(NewsletterDelivery::class);
    }

    public function isEditable(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    /**
     * Quantos emails ha em cada estado, contados agora nas linhas de envio.
     * `pending` junta os que esperam e os que estao a sair.
     *
     * @return array{recipients: int, pending: int, sent: int, failed: int, unknown: int, skipped: int}
     */
    public function deliveryCounts(): array
    {
        /** @var array<string, int> $byStatus */
        $byStatus = $this->deliveries()
            ->toBase()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total)
            ->all();

        return [
            'recipients' => array_sum($byStatus),
            'pending' => ($byStatus[NewsletterDelivery::STATUS_QUEUED] ?? 0) + ($byStatus[NewsletterDelivery::STATUS_SENDING] ?? 0),
            'sent' => $byStatus[NewsletterDelivery::STATUS_SENT] ?? 0,
            'failed' => $byStatus[NewsletterDelivery::STATUS_FAILED] ?? 0,
            'unknown' => $byStatus[NewsletterDelivery::STATUS_UNKNOWN] ?? 0,
            'skipped' => $byStatus[NewsletterDelivery::STATUS_SKIPPED] ?? 0,
        ];
    }
}
