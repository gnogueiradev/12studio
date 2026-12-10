<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A oferta enviada a quem comprou, para voltar a comprar. Uma por encomenda.
 *
 * Retencao (RGPD, revisao de seguranca de 2026-12-10): o email e a data do
 * envio so servem para nao mandar a oferta duas vezes e para o lembrete. A
 * oferta so sai nos 30 dias a seguir ao envio da encomenda
 * (RepeatOffers::due), por isso aos 24 meses ja nao ha risco de repetir: sai
 * no `model:prune`. O codigo de desconto fica (e o PromoCode, preso as
 * encomendas que o usaram).
 *
 * @property int $id
 * @property int $order_id
 * @property int $promo_code_id
 * @property string $email
 * @property CarbonImmutable $sent_at
 * @property CarbonImmutable|null $reminded_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['order_id', 'promo_code_id', 'email', 'sent_at', 'reminded_at'])]
class RepeatOffer extends Model
{
    use Prunable;

    /** Meses depois do envio ate a oferta sair. */
    public const KEEP_MONTHS = 24;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'reminded_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<PromoCode, $this> */
    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class);
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('sent_at', '<', now()->subMonths(self::KEEP_MONTHS));
    }
}
