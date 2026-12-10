<?php

namespace App\Models;

use Database\Factories\NotifySubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Support\Carbon;

/**
 * Email deixado na landing "em breve" para ser avisado na abertura da loja.
 *
 * Retencao (RGPD, revisao de seguranca de 2026-12-10): a promessa e um aviso
 * so. Depois do convite (`newsletter:invite-waitlist`), quem quis ficou com a
 * inscricao da newsletter; a linha daqui sai 30 dias depois. Sem convite, sai
 * aos 12 meses. As duas no `model:prune`.
 *
 * @property int $id
 * @property string $email
 * @property string|null $locale
 * @property Carbon|null $invited_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['email', 'locale'])]
class NotifySubscription extends Model
{
    /** @use HasFactory<NotifySubscriptionFactory> */
    use HasFactory;

    use Prunable;

    /** Dias que a linha fica depois do convite. */
    public const KEEP_DAYS_AFTER_INVITE = 30;

    /** Meses que a linha fica sem convite. */
    public const KEEP_MONTHS = 12;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['invited_at' => 'datetime'];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where(fn (Builder $query) => $query
            ->where('invited_at', '<', now()->subDays(self::KEEP_DAYS_AFTER_INVITE))
            ->orWhere('created_at', '<', now()->subMonths(self::KEEP_MONTHS)));
    }
}
