<?php

namespace App\Stats;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

/**
 * Quantos separadores estao ativos agora (ultimos 120 s). Vive so na cache:
 * `stats:online` = [tab => [expiresAt, onProduct]]. O `tab` e um id aleatorio
 * da memoria do navegador, nao e um dado pessoal e nunca vai para uma tabela.
 * `touch` nunca estraga quem o chama.
 */
final class OnlineNow
{
    public const KEY = 'stats:online';

    public const WINDOW = 120;

    public const MAX_ENTRIES = 2000;

    public static function touch(string $tab, bool $onProduct, ?CarbonInterface $at = null): void
    {
        $now = ($at ?? now())->getTimestamp();

        try {
            Cache::lock('stats:online:lock', 5)->block(2, static function () use ($tab, $onProduct, $now): void {
                $entries = self::live(Cache::get(self::KEY, []), $now);

                // Sai e volta a entrar: a ordem do array e a ordem da ultima atividade.
                unset($entries[$tab]);
                $entries[$tab] = [$now + self::WINDOW, $onProduct];

                if (count($entries) > self::MAX_ENTRIES) {
                    $entries = array_slice($entries, -self::MAX_ENTRIES, null, true);
                }

                // Um pouco acima da janela: a chave some sozinha quando ninguem esta online.
                Cache::put(self::KEY, $entries, self::WINDOW + 10);
            });
        } catch (LockTimeoutException) {
            // O proximo ping atualiza.
        } catch (Throwable $e) {
            report(new RuntimeException('Online por atualizar: '.class_basename($e)));
        }
    }

    /**
     * @return array{total: int, product: int}
     */
    public static function count(?CarbonInterface $at = null): array
    {
        $now = ($at ?? now())->getTimestamp();
        $entries = self::live(Cache::get(self::KEY, []), $now);

        return [
            'total' => count($entries),
            'product' => count(array_filter($entries, static fn (array $e): bool => $e[1])),
        ];
    }

    /**
     * @param  mixed  $entries
     * @return array<array{0: int, 1: bool}>
     */
    private static function live($entries, int $now): array
    {
        if (! is_array($entries)) {
            return [];
        }

        $live = [];

        foreach ($entries as $tab => $entry) {
            if (is_array($entry) && is_int($entry[0] ?? null) && $entry[0] > $now) {
                $live[$tab] = [$entry[0], (bool) ($entry[1] ?? false)];
            }
        }

        return $live;
    }
}
