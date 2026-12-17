<?php

namespace App\Models;

use Database\Factories\OrderItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $order_id
 * @property int|null $variant_id
 * @property string $product_name
 * @property string|null $variant_label
 * @property string|null $sku
 * @property int $unit_price_cents
 * @property int|null $catalog_unit_price_cents
 * @property string|null $price_override_reason
 * @property int $personalization_surcharge_cents
 * @property int $qty
 * @property int $line_total_cents
 * @property int $vat_rate
 * @property string|null $image_url
 * @property array<string, mixed>|null $personalization
 * @property string $fulfillment_mode
 * @property string $production_status
 * @property int|null $gift_campaign_id A campanha de brinde que deu esta linha (a 0 €)
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Order $order
 */
#[Fillable([
    'order_id', 'variant_id', 'product_name', 'variant_label', 'sku',
    'unit_price_cents', 'catalog_unit_price_cents', 'price_override_reason',
    'personalization_surcharge_cents', 'qty', 'line_total_cents', 'vat_rate',
    'image_url', 'personalization', 'fulfillment_mode', 'production_status',
    'gift_campaign_id',
])]
class OrderItem extends Model
{
    /** @use HasFactory<OrderItemFactory> */
    use HasFactory;

    // Producao por item: not_required para pecas em stock; o resto e o
    // percurso da impressora. A encomenda auto-avanca para ready_to_ship
    // quando todos os itens ficam ready/not_required (OrderService).
    public const PRODUCTION_STATUSES = [
        'not_required', 'awaiting_production', 'printing', 'quality_check', 'ready',
    ];

    /**
     * Quanto tempo um item pronto fica na coluna "Pronto" do quadro. Depois
     * disso ja nao e trabalho da oficina: a encomenda continua na lista de
     * encomendas ("Pronto a enviar") ate sair.
     */
    public const READY_VISIBLE_HOURS = 24;

    /**
     * Encomendas mortas ou que ja sairam: nao ocupam o quadro, nem com itens
     * ainda por imprimir (estado incoerente que deixava a producao levar os
     * ficheiros de uma encomenda entregue). Nem as por pagar: uma referencia
     * Multibanco gerada e nunca paga punha a peca no quadro (e os dados do
     * cliente a vista da Producao) dias antes de haver dinheiro. Uma
     * encomenda que o dono quer fazer antes de paga avanca-se a mao para
     * "Em producao", com nota.
     */
    public const OFF_BOARD_ORDER_STATUSES = ['pending_payment', 'cancelled', 'refunded', 'shipped', 'delivered'];

    /**
     * Os itens do quadro de producao. O mesmo criterio serve o quadro e as
     * permissoes da equipa de Producao (ficheiros, mudar o estado): ela so
     * mexe no que ve. Eram duas regras parecidas e um item pronto ha dias
     * continuava acessivel (2.a ronda de seguranca de 2026-12-10).
     *
     * @param  Builder<OrderItem>  $query
     */
    public function scopeOnProductionBoard(Builder $query): void
    {
        $since = now()->subHours(self::READY_VISIBLE_HOURS);

        $query->whereIn('production_status', Order::PRODUCTION_BOARD_STATUSES)
            ->whereHas('order', fn (Builder $order) => $order->whereNotIn('status', self::OFF_BOARD_ORDER_STATUSES))
            ->where(fn (Builder $visible) => $visible
                ->where('production_status', '!=', 'ready')
                // Pronto ha menos de READY_VISIBLE_HOURS. "Pronto desde" e a ultima entrada em
                // `ready` no historico; sem historico, a ultima alteracao.
                ->orWhere(fn (Builder $ready) => $ready
                    ->where('production_status', 'ready')
                    ->where(fn (Builder $fresh) => $fresh
                        ->whereHas('statusHistories', fn (Builder $history) => $history
                            ->where('to_status', 'ready')
                            ->where('created_at', '>=', $since))
                        ->orWhere(fn (Builder $legacy) => $legacy
                            ->whereDoesntHave('statusHistories', fn (Builder $history) => $history->where('to_status', 'ready'))
                            ->where('updated_at', '>=', $since)))));
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'unit_price_cents' => 'integer',
            'catalog_unit_price_cents' => 'integer',
            'personalization_surcharge_cents' => 'integer',
            'qty' => 'integer',
            'line_total_cents' => 'integer',
            'vat_rate' => 'integer',
            'personalization' => 'array',
            'gift_campaign_id' => 'integer',
        ];
    }

    /** @return BelongsTo<GiftCampaign, $this> */
    public function giftCampaign(): BelongsTo
    {
        return $this->belongsTo(GiftCampaign::class);
    }

    public function isGift(): bool
    {
        return $this->gift_campaign_id !== null;
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<Variant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(Variant::class);
    }

    /** @return HasMany<OrderItemStatusHistory, $this> */
    public function statusHistories(): HasMany
    {
        return $this->hasMany(OrderItemStatusHistory::class);
    }

    /** @return BelongsToMany<ProductionBatch, $this> */
    public function productionBatches(): BelongsToMany
    {
        return $this->belongsToMany(ProductionBatch::class, 'production_batch_items');
    }

    public function requiresProduction(): bool
    {
        return $this->production_status !== 'not_required';
    }

    public function isReady(): bool
    {
        return in_array($this->production_status, ['not_required', 'ready'], true);
    }
}
