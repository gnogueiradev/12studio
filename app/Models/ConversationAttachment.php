<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Um ficheiro enviado numa conversa (modelo 3D, fotografia, PDF). Fica no
 * disco privado e so se descarrega com o link da conversa ou como admin.
 * Sai seis meses depois de a conversa fechar — a conversa fica.
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $conversation_message_id
 * @property string $path
 * @property string $original_name
 * @property string|null $mime
 * @property int $size
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['conversation_id', 'conversation_message_id', 'path', 'original_name', 'mime', 'size'])]
class ConversationAttachment extends Model
{
    use Prunable;

    /** Meses que os anexos ficam depois de a conversa fechar. */
    public const KEEP_MONTHS = 6;

    /**
     * Os cabecalhos de qualquer download de um anexo (cliente, backoffice,
     * producao, orcamento). O ficheiro vem de um cliente: nunca sai com o
     * tipo que o finfo adivinha (um ".obj" com um script saia como
     * application/javascript, do dominio da loja, e servia de `<script src>`
     * por cima do CSP), e se um browser o abrir na mesma, abre numa sandbox
     * sem poder carregar nada. Revisao de seguranca de 2026-12-10.
     *
     * @var array<string, string>
     */
    public const DOWNLOAD_HEADERS = [
        'Content-Type' => 'application/octet-stream',
        'Cache-Control' => 'no-store, private',
        'Content-Security-Policy' => "sandbox; default-src 'none'",
        'X-Content-Type-Options' => 'nosniff',
    ];

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    /** @return BelongsTo<ConversationMessage, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(ConversationMessage::class, 'conversation_message_id');
    }

    /** @param Builder<$this> $query */
    public function scopeRetainedByQuote(Builder $query): void
    {
        $query->whereIn('id', self::retainedIds());
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        $cutoff = Carbon::now()->subMonths(self::KEEP_MONTHS);

        return static::query()->whereNotIn('id', self::retainedIds())
            ->whereHas('conversation', fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('status', 'closed')->where('closed_at', '<', $cutoff))
                ->orWhere('last_message_at', '<', $cutoff));
    }

    private static function retainedIds(): \Illuminate\Database\Query\Builder
    {
        return DB::table('order_quote_attachments')->select('conversation_attachment_id')
            ->whereIn('order_quote_id', OrderQuote::query()->retainsAttachments()->select('id'));
    }

    protected function pruning(): void
    {
        Storage::disk('local')->delete($this->path);
    }
}
