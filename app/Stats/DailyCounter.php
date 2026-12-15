<?php

namespace App\Stats;

use App\Models\SiteDailyCount;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Soma 1 a um contador diario (`site_daily_counts`). So com `counting` ligado
 * (`VisitStats`). A escrita corre depois do commit: dentro de uma transacao so
 * conta se ela se confirmar. Nunca estraga a pagina: um erro vai ao relatorio
 * so com a classe da excecao.
 */
final class DailyCounter
{
    public const ENTRY = 'entry';

    public const PAGE_VIEW = 'page_view';

    public const PRODUCT_VIEW = 'product_view';

    public const CART = 'cart';

    public const CHECKOUT = 'checkout';

    public const ACCOUNT = 'account';

    public const ORDER = 'order';

    public static function bump(string $metric, string $dimension = '', string $value = '', ?CarbonInterface $at = null): void
    {
        $at ??= now();

        DB::afterCommit(static function () use ($metric, $dimension, $value, $at): void {
            try {
                if (! app(VisitStats::class)->countingEnabled()) {
                    return;
                }

                $now = now();

                SiteDailyCount::query()->upsert(
                    [[
                        'day' => $at->toDateString(),
                        'metric' => $metric,
                        'dimension' => $dimension,
                        'value' => $value,
                        'count' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]],
                    ['day', 'metric', 'dimension', 'value'],
                    ['count' => DB::raw('count + 1'), 'updated_at' => $now],
                );
            } catch (Throwable $exception) {
                // A excecao original pode trazer dados (a BD).
                report(new RuntimeException('Contador por somar: '.class_basename($exception)));
            }
        });
    }
}
