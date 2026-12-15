<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Um contador diario do site: quantas vezes, num dia, aconteceu uma metrica
 * (entrada, vista de pagina, carrinho...) para uma dimensao e valor (ou o
 * total, com ambos vazios). Escreve-se por App\Stats\DailyCounter.
 *
 * @property int $id
 * @property CarbonImmutable $day
 * @property string $metric
 * @property string $dimension
 * @property string $value
 * @property int $count
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['day', 'metric', 'dimension', 'value', 'count'])]
class SiteDailyCount extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'day' => 'date',
            'count' => 'integer',
        ];
    }
}
