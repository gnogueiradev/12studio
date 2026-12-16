<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\CartFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * O carrinho de quem compra sem conta: vive num cookie com o token e na base
 * de dados com as linhas. Nao guarda precos — o CartQuoter le-os sempre.
 *
 * `user_id` e o cliente com sessao que lhe escreveu pela ultima vez (o
 * CartService grava-o; nunca a equipa): e o carrinho abandonado que o
 * procura (App\Automations\AbandonedCartAutomation). Sem chave estrangeira
 * (no SQLite reconstruiria a tabela): apagar o utilizador deixa o id, e a
 * relacao `user` devolve null.
 *
 * `attribution`: o ultimo clique num link de email feito neste browser
 * (`{"link_id", "clicked_at"}`, App\Email\Tracking\Clicks). Passa para o
 * checkout no "Pagar" e sai quando o carrinho se esvazia.
 *
 * @property int $id
 * @property string $token
 * @property int|null $user_id
 * @property string|null $promo_code
 * @property string|null $email O email do passo 1 do checkout (CartEmail); sai ao fim de CartEmail::EMAIL_DAYS
 * @property CarbonImmutable|null $email_at
 * @property int|null $reminder_consent_id O consentimento em vigor para o lembrete (sem chave estrangeira)
 * @property string|null $reminder_mode Sem uso desde que a rota (b) saiu: a caixa que o passo 1 mostrava (`opt_in` ou `opt_out`), so nos carrinhos antigos
 * @property array{link_id?: mixed, clicked_at?: mixed}|null $attribution
 * @property int|null $gift_variant_id O brinde que o cliente escolheu (so vale se estiver no escalao atingido: App\Gifts\GiftResolver)
 * @property array<string, string>|null $gift_personalization
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['promo_code', 'attribution', 'gift_variant_id', 'gift_personalization'])]
class Cart extends Model
{
    /** @use HasFactory<CartFactory> */
    use HasFactory;

    use Prunable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'attribution' => 'array',
            'gift_variant_id' => 'integer',
            'gift_personalization' => 'array',
            'email_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<CartReminderConsent, $this> */
    public function reminderConsent(): BelongsTo
    {
        return $this->belongsTo(CartReminderConsent::class, 'reminder_consent_id');
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<CartItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(CartItem::class)->orderBy('id');
    }

    /**
     * Os carrinhos que ninguem mexe ha mais dias do que o cookie vive.
     *
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('updated_at', '<', now()->subDays((int) config('shop.cart.days')));
    }
}
