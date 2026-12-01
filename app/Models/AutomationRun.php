<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AutomationRunFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Uma corrida de uma automacao: um sujeito (a encomenda, o checkout, o
 * utilizador...) num passo. Unica por (`automation`, `subject_type`,
 * `subject_id`, `step`): e isso que impede dois emails quando duas
 * varreduras se cruzam.
 *
 * Com `family`, a corrida tem uma linha na caixa de saida
 * (`outbound_emails.automation_run_id`). Sem ela (sem base legal), fica so a
 * corrida, com o motivo em `skip_reason`, e nunca se volta a tentar.
 *
 * Sai ao fim de 24 meses, e antes larga a linha da caixa de saida (a coluna
 * nao tem chave estrangeira, ver a migracao).
 *
 * @property int $id
 * @property string $automation
 * @property string $subject_type
 * @property int $subject_id
 * @property int $step
 * @property string $email
 * @property string|null $family
 * @property string|null $skip_reason
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['automation', 'subject_type', 'subject_id', 'step', 'email', 'family', 'skip_reason'])]
class AutomationRun extends Model
{
    /** @use HasFactory<AutomationRunFactory> */
    use HasFactory, Prunable;

    public const RETENTION_MONTHS = 24;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'subject_id' => 'integer',
            'step' => 'integer',
        ];
    }

    /** @return HasOne<OutboundEmail, $this> */
    public function outboundEmail(): HasOne
    {
        return $this->hasOne(OutboundEmail::class, 'automation_run_id');
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subMonths(self::RETENTION_MONTHS));
    }

    /** O `nullOnDelete` que a coluna nao tem. */
    protected function pruning(): void
    {
        OutboundEmail::query()
            ->where('automation_run_id', $this->id)
            ->update(['automation_run_id' => null, 'updated_at' => now()]);
    }
}
