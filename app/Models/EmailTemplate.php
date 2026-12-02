<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O texto gravado de um email do catalogo (`layered`) ou um modelo de
 * newsletter (`blocks`). Escreve-se so pelo App\Email\Templates\EmailTemplates.
 *
 * @property int $id
 * @property string|null $key
 * @property string $locale
 * @property string $type
 * @property string|null $name
 * @property string|null $subject
 * @property string|null $preheader
 * @property array<string, mixed> $content
 * @property int $version
 * @property int|null $updated_by
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['key', 'locale', 'type', 'name', 'subject', 'preheader', 'content', 'version', 'updated_by'])]
class EmailTemplate extends Model
{
    public const TYPE_LAYERED = 'layered';

    public const TYPE_BLOCKS = 'blocks';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'content' => 'array',
            'version' => 'integer',
        ];
    }

    /** @return HasMany<EmailTemplateRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(EmailTemplateRevision::class)->latest('id');
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
