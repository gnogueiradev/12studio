<?php

namespace App\Models;

use App\Campaigns\CampaignType;
use Carbon\CarbonImmutable;
use Database\Factories\NewsletterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Uma campanha: a newsletter mensal ou outro tipo de `CampaignType`. So se
 * escreve enquanto e rascunho ou agendada; depois de sair fica como foi
 * enviada. Uma linha de antes dos tipos (`type` nulo) e uma `newsletter`.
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
 * @property string|null $type
 * @property array<string, mixed>|null $segment
 * @property string|null $locale
 * @property CarbonImmutable|null $scheduled_at
 * @property CarbonImmutable|null $cancelled_at
 * @property string|null $subject_b
 * @property int|null $ab_share
 * @property int|null $ab_wait_hours
 * @property string|null $ab_winner
 * @property CarbonImmutable|null $ab_decided_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable([
    'subject', 'preheader', 'sections', 'status', 'html', 'text',
    'recipients_count', 'sent_count', 'failed_count', 'unknown_count',
    'created_by', 'started_at', 'finished_at',
    'type', 'segment', 'locale', 'scheduled_at', 'cancelled_at',
    'subject_b', 'ab_share', 'ab_wait_hours', 'ab_winner', 'ab_decided_at',
])]
class Newsletter extends Model
{
    /** @use HasFactory<NewsletterFactory> */
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    /** Agendada: arranca sozinha a partir de `scheduled_at`. Ainda se pode mexer. */
    public const STATUS_SCHEDULED = 'scheduled';

    /** Cancelada antes de arrancar. */
    public const STATUS_CANCELLED = 'cancelled';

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
            'segment' => 'array',
            'scheduled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'ab_share' => 'integer',
            'ab_wait_hours' => 'integer',
            'ab_decided_at' => 'datetime',
        ];
    }

    /** O teste A/B do assunto existe quando ha um segundo assunto. */
    public function hasAbTest(): bool
    {
        return filled($this->subject_b);
    }

    /** @return BelongsTo<User, $this> */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * Os emails desta newsletter, na caixa de saida.
     *
     * @return HasMany<OutboundEmail, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(OutboundEmail::class, 'source_id')
            ->where('source_type', OutboundEmail::SOURCE_NEWSLETTER);
    }

    /** O tipo de campanha; as linhas de antes dos tipos sao newsletters. */
    public function campaignType(): string
    {
        return $this->type ?? CampaignType::NEWSLETTER;
    }

    /**
     * As agendadas cuja hora ja chegou em `$now`. As datas guardam-se no
     * fuso da aplicacao (UTC): `$now` converte-se antes de comparar.
     *
     * @param  Builder<Newsletter>  $query
     * @return Builder<Newsletter>
     */
    public function scopeDueAt(Builder $query, CarbonImmutable $now): Builder
    {
        return $query
            ->where('status', self::STATUS_SCHEDULED)
            ->where('scheduled_at', '<=', $now->setTimezone((string) config('app.timezone')));
    }

    /**
     * Ja ha numeros (cliques, compras, o teste A/B): a que esta a sair, a que
     * saiu, e a que se parou a meio (cancelada, mas com `started_at`; uma
     * cancelada antes de arrancar nunca saiu).
     */
    public function hasResults(): bool
    {
        return in_array($this->status, [self::STATUS_SENDING, self::STATUS_SENT], true)
            || ($this->status === self::STATUS_CANCELLED && $this->started_at !== null);
    }

    /** Um rascunho ou uma agendada (que ainda nao arrancou). */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED], true);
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
            'pending' => ($byStatus[OutboundEmail::STATUS_QUEUED] ?? 0) + ($byStatus[OutboundEmail::STATUS_SENDING] ?? 0),
            'sent' => $byStatus[OutboundEmail::STATUS_SENT] ?? 0,
            'failed' => $byStatus[OutboundEmail::STATUS_FAILED] ?? 0,
            'unknown' => $byStatus[OutboundEmail::STATUS_UNKNOWN] ?? 0,
            'skipped' => $byStatus[OutboundEmail::STATUS_SKIPPED] ?? 0,
        ];
    }
}
