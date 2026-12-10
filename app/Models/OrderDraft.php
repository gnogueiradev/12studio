<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Encomenda manual guardada a meio, no formato em que o formulario a envia.
 *
 * O `payload` e a autoridade; `customer_name` e `total_cents` sao copias para
 * a listagem nao ter de abrir o JSON de cada linha.
 *
 * Retencao (RGPD, revisao de seguranca de 2026-12-10): o `payload` leva nome,
 * email, telefone, NIF e morada de quem ainda nao comprou. Um rascunho que
 * ninguem mexe ha 12 meses ja nao vai dar encomenda: sai no `model:prune`.
 * A conversa que o criou fica com `order_draft_id` a null (`nullOnDelete`).
 *
 * @property int $id
 * @property int $created_by_user_id
 * @property string|null $customer_name
 * @property int $total_cents
 * @property array<string, mixed> $payload
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['created_by_user_id', 'customer_name', 'total_cents', 'payload'])]
class OrderDraft extends Model
{
    use Prunable;

    /** Meses sem mexer ate o rascunho sair. */
    public const KEEP_MONTHS = 12;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'total_cents' => 'integer',
            'payload' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('updated_at', '<', Carbon::now()->subMonths(self::KEEP_MONTHS));
    }
}
