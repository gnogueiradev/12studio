<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A prova do consentimento dado na caixa do passo 1 do checkout (desde a
 * versao 2 do texto: novidades, ofertas e lembretes; na 1, so o lembrete do
 * carrinho): uma linha por cada vez que a caixa foi marcada (`granted`) ou
 * retirada (`withdrawn`), com o email, a versao do texto mostrado, a lingua e
 * a origem. So se acrescenta; sai ao fim de RETENTION_DAYS (o carrinho e o
 * email dele saem muito antes).
 *
 * @property int $id
 * @property int $cart_id
 * @property string $email
 * @property int $text_version
 * @property string $locale
 * @property string $action
 * @property bool $verified O email era o da conta com sessao (so assim levanta o opt-out)
 * @property string|null $source De onde veio (SOURCE_CHECKOUT); nula nas linhas antigas
 * @property CarbonImmutable $created_at
 */
#[Fillable(['cart_id', 'email', 'text_version', 'locale', 'action', 'verified', 'source', 'created_at'])]
class CartReminderConsent extends Model
{
    use MassPrunable;

    /** Tres anos: cobre o prazo em que alguem pode contestar um consentimento. */
    public const RETENTION_DAYS = 1095;

    public const ACTION_GRANTED = 'granted';

    public const ACTION_WITHDRAWN = 'withdrawn';

    /**
     * Desfazer a recusa do antigo modo opt_out (a rota (b), que saiu). Nao e
     * um consentimento; so existe em linhas antigas.
     */
    public const ACTION_UNREFUSED = 'unrefused';

    /**
     * A versao do texto da caixa que o cliente viu: 1 era so o lembrete do
     * carrinho; 2 e "novidades, ofertas e lembretes de compra". A caixa so
     * volta marcada com um tique desta versao (ReminderOffer). A partir de
     * que versao o tique inscreve na newsletter e outra constante,
     * CheckoutSignup::MARKETING_TEXT_VERSION: subir esta obriga a rever a
     * outra.
     */
    public const TEXT_VERSION = 2;

    /** A caixa do passo 1 do checkout. */
    public const SOURCE_CHECKOUT = 'checkout';

    public const UPDATED_AT = null;

    protected $table = 'cart_reminder_consents';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'cart_id' => 'integer',
            'text_version' => 'integer',
            'verified' => 'boolean',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
