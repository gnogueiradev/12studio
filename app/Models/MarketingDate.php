<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Uma data do calendario de marketing acrescentada pelo dono
 * (`App\Marketing\SeasonalCalendar`). Repete-se todos os anos; o 29/2 cai a
 * 28/2 nos anos que nao sao bissextos.
 *
 * @property int $id
 * @property string $name
 * @property int $month
 * @property int $day
 * @property int $lead_days
 * @property string|null $subject
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['name', 'month', 'day', 'lead_days', 'subject'])]
class MarketingDate extends Model
{
    public const MAX_LEAD_DAYS = 90;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'month' => 'integer',
            'day' => 'integer',
            'lead_days' => 'integer',
        ];
    }
}
