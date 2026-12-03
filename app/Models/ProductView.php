<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma pagina de produto que um cliente com sessao abriu: quantas vezes e
 * quando (a primeira e a ultima). Uma por (cliente, produto). Escreve-se so
 * com o interruptor `marketing.view_tracking` ligado (App\Marketing\ProductViews)
 * e alimenta o "Viu e nao comprou". Sai 90 dias depois da ultima visita.
 *
 * @property int $id
 * @property int $user_id
 * @property int $product_id
 * @property int $views
 * @property CarbonImmutable $first_viewed_at
 * @property CarbonImmutable $last_viewed_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read User $user
 * @property-read Product|null $product
 */
#[Fillable(['user_id', 'product_id', 'views', 'first_viewed_at', 'last_viewed_at'])]
class ProductView extends Model
{
    use MassPrunable;

    /** Dias que uma visita fica depois da ultima vez. */
    public const RETENTION_DAYS = 90;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'product_id' => 'integer',
            'views' => 'integer',
            'first_viewed_at' => 'datetime',
            'last_viewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Com os apagados: os produtos apagam-se por SoftDeletes, o cascade nunca
     * corre, e as visitas ficam (o exportar da ficha de contacto, por exemplo).
     *
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('last_viewed_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
