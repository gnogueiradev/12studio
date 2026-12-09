<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;

/**
 * Uma escolha feita no aviso de cookies da montra (App\Store\CookieConsent):
 * a prova do consentimento. So o id aleatorio do cookie, a versao da
 * politica, o que foi oferecido e o que foi aceite — sem IP, browser nem
 * conta. Sai ao fim de RETENTION_DAYS.
 *
 * @property int $id
 * @property string $consent_id
 * @property int $version
 * @property list<string> $categories
 * @property list<string> $offered
 * @property string $action
 * @property CarbonImmutable $created_at
 */
#[Fillable(['consent_id', 'version', 'categories', 'offered', 'action', 'created_at'])]
class CookieConsentLog extends Model
{
    use MassPrunable;

    /** Tres anos: cobre o prazo em que alguem pode contestar um consentimento. */
    public const RETENTION_DAYS = 1095;

    public const UPDATED_AT = null;

    protected $table = 'cookie_consents';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'categories' => 'array',
            'offered' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    /** @return Builder<static> */
    public function prunable(): Builder
    {
        return static::query()->where('created_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
