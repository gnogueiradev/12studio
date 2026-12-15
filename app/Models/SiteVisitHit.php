<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Prunable;

/**
 * Um passo do percurso de uma visita: a pagina (ou o evento) e quando. So se
 * grava de quem aceitou a categoria "Estatisticas" dos cookies e com o
 * "Percurso das visitas" ligado (App\Stats\VisitStats). O visit_id vive no
 * separador do browser, nao liga a nenhuma conta. Sai 90 dias depois.
 *
 * @property int $id
 * @property string $visit_id
 * @property string $path
 * @property string $kind
 * @property CarbonImmutable $seen_at
 * @property CarbonImmutable $last_seen_at
 */
#[Fillable(['visit_id', 'path', 'kind', 'seen_at', 'last_seen_at'])]
class SiteVisitHit extends Model
{
    use Prunable;

    /** Dias que um percurso fica. */
    public const RETENTION_DAYS = 90;

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('seen_at', '<', now()->subDays(self::RETENTION_DAYS));
    }
}
