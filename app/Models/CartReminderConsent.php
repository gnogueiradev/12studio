<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * A prova do consentimento para UM lembrete do carrinho: uma linha por cada
 * vez que a caixa foi marcada (`granted`) ou retirada (`withdrawn`), com o
 * email, a versao do texto mostrado e a lingua. So se acrescenta; sai ao fim
 * de RETENTION_DAYS (o carrinho e o email dele saem muito antes).
 *
 * @property int $id
 * @property int $cart_id
 * @property string $email
 * @property int $text_version
 * @property string $locale
 * @property string $action
 * @property bool $verified O email era o da conta com sessao (so assim levanta o opt-out)
 * @property CarbonImmutable $created_at
 */
#[Fillable(['cart_id', 'email', 'text_version', 'locale', 'action', 'verified', 'created_at'])]
class CartReminderConsent extends Model
{
    use MassPrunable;

    /** Tres anos: cobre o prazo em que alguem pode contestar um consentimento. */
    public const RETENTION_DAYS = 1095;

    public const ACTION_GRANTED = 'granted';

    public const ACTION_WITHDRAWN = 'withdrawn';

    /** Desfazer a recusa do modo opt_out (nao e um consentimento). */
    public const ACTION_UNREFUSED = 'unrefused';

    /** A versao do texto da caixa (rota a) que o cliente viu. */
    public const TEXT_VERSION = 1;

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
