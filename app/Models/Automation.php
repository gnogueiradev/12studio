<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\AutomationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * O estado de uma automacao (`App\Automations\Automation`): ligada
 * (`enabled_at` nao nulo), quem a ligou ou desligou por ultimo e as
 * definicoes. Sem linha, esta desligada. Escreve-se so pelo
 * `App\Automations\Automations`.
 *
 * @property int $id
 * @property string $key
 * @property CarbonImmutable|null $enabled_at
 * @property int|null $enabled_by
 * @property array<string, mixed>|null $settings
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['key', 'enabled_at', 'enabled_by', 'settings'])]
class Automation extends Model
{
    /** @use HasFactory<AutomationFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'enabled_at' => 'datetime',
            'enabled_by' => 'integer',
            'settings' => 'array',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function enabledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enabled_by');
    }
}
