<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um email de uma newsletter para uma inscricao. Antes um email perdido do que
 * um repetido:
 *
 * - `queued`: a espera;
 * - `sending`: reservado de forma atomica mesmo antes de ir ao servidor;
 * - `sent`: o servidor aceitou;
 * - `failed`: falhou de vez (o admin pode repor as `failed`);
 * - `unknown`: ficou em `sending` mais do que `newsletter.stale_minutes` (um
 *   crash a meio). Nunca se reenvia;
 * - `skipped`: a pessoa saiu entre o "Enviar" e a vez dela.
 *
 * @property int $id
 * @property int $newsletter_id
 * @property int $newsletter_subscription_id
 * @property string $status
 * @property int $attempts
 * @property CarbonImmutable|null $reserved_at
 * @property CarbonImmutable|null $sent_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['newsletter_id', 'newsletter_subscription_id', 'status', 'attempts', 'reserved_at', 'sent_at'])]
class NewsletterDelivery extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNKNOWN = 'unknown';

    public const STATUS_SKIPPED = 'skipped';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'reserved_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Newsletter, $this> */
    public function newsletter(): BelongsTo
    {
        return $this->belongsTo(Newsletter::class);
    }

    /** @return BelongsTo<NewsletterSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(NewsletterSubscription::class, 'newsletter_subscription_id');
    }
}
