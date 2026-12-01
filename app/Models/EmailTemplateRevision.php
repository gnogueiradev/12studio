<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma gravacao, um restauro ou uma reposicao de um template, para o "Voltar a
 * esta versao".
 *
 * @property int $id
 * @property int $email_template_id
 * @property int $version
 * @property string|null $subject
 * @property string|null $preheader
 * @property array<string, mixed> $content
 * @property int|null $user_id
 * @property CarbonImmutable|null $created_at
 */
#[Fillable(['email_template_id', 'version', 'subject', 'preheader', 'content', 'user_id', 'created_at'])]
class EmailTemplateRevision extends Model
{
    public const UPDATED_AT = null;

    /** Quantas revisoes se guardam por template. */
    public const KEEP = 20;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_template_id' => 'integer',
            'content' => 'array',
            'version' => 'integer',
        ];
    }

    /** @return BelongsTo<EmailTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(EmailTemplate::class, 'email_template_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
