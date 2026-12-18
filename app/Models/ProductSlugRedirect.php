<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um endereco que o produto ja teve. O /produtos/<slug> que ja nao e de
 * ninguem responde 301 para o endereco atual do produto (Store\ProductController).
 * Aponta para o produto e nao para o slug seguinte: varias mudancas seguidas
 * dao um so salto, nunca uma cadeia. Escreve-se em ProductService::update.
 *
 * @property int $id
 * @property int $product_id
 * @property string $slug
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read Product|null $product
 */
#[Fillable(['product_id', 'slug'])]
class ProductSlugRedirect extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'product_id' => 'integer',
        ];
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
