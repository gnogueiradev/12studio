<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** @property array<string, mixed> $report */
#[Fillable(['scope', 'report'])]
class StripeReconciliationReport extends Model
{
    public $incrementing = false;

    protected $primaryKey = 'scope';

    protected $keyType = 'string';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['report' => 'array'];
    }
}
