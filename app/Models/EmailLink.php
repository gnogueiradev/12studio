<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EmailLinkFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um link para o proprio site num email da caixa de saida, que sai trocado
 * por `/e/{token}` (App\Email\Tracking\TrackedLinks). Um por (email, URL):
 * guarda quantos cliques e quando, nunca cada clique.
 *
 * O token e aleatorio (32 caracteres `[A-Za-z0-9]`) e nao leva o id da
 * linha; `url` e o URL exato que o email levava, ja sem as entidades do HTML
 * (`&amp;` volta a `&`). Sai aos 24 meses, como os emails.
 *
 * @property int $id
 * @property int $outbound_email_id
 * @property string $token
 * @property string $url
 * @property string $url_hash
 * @property int $clicks
 * @property CarbonImmutable|null $first_clicked_at
 * @property CarbonImmutable|null $last_clicked_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property-read OutboundEmail|null $outboundEmail
 */
#[Fillable([
    'outbound_email_id', 'token', 'url', 'url_hash', 'clicks', 'first_clicked_at', 'last_clicked_at',
])]
class EmailLink extends Model
{
    /** @use HasFactory<EmailLinkFactory> */
    use HasFactory, Prunable;

    /** O tamanho do token de `/e/{token}`. */
    public const TOKEN_LENGTH = 32;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'outbound_email_id' => 'integer',
            'clicks' => 'integer',
            'first_clicked_at' => 'datetime',
            'last_clicked_at' => 'datetime',
        ];
    }

    /** O hash com que se procura um URL (o `url` e texto, sem indice). */
    public static function hashOf(string $url): string
    {
        return hash('sha256', $url);
    }

    /** @return BelongsTo<OutboundEmail, $this> */
    public function outboundEmail(): BelongsTo
    {
        return $this->belongsTo(OutboundEmail::class);
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()
            ->where('created_at', '<', now()->subMonths(OutboundEmail::RETENTION_MONTHS));
    }
}
