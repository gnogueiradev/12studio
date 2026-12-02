<?php

namespace App\Mcp\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * As confirmacoes das escritas em dois passos (`template_save`,
 * `automation_enable`): o primeiro passo mostra o que esta em jogo e emite
 * uma confirmacao presa a uma impressao (o que ela autoriza); o segundo so
 * avanca se a impressao de agora for a mesma.
 *
 * Na cache fica so o hash do token (a chave) e a impressao (o valor). Uma
 * confirmacao vale uma vez, durante 10 minutos, e sai da cache mesmo quando
 * nao bate certo.
 */
final class ConfirmationTokens
{
    /** Quanto tempo vale uma confirmacao. */
    public const MINUTES = 10;

    /** Emite uma confirmacao (40 caracteres) para esta impressao. */
    public function issue(string $purpose, string $fingerprint): string
    {
        $token = Str::random(40);

        Cache::put($this->cacheKey($purpose, $token), $fingerprint, now()->addMinutes(self::MINUTES));

        return $token;
    }

    /** Ate quando vale uma confirmacao emitida agora (para mostrar). */
    public function expiresAt(): CarbonInterface
    {
        return now()->addMinutes(self::MINUTES);
    }

    /** Gasta a confirmacao: true so se ainda valia e a impressao e a mesma. */
    public function consume(string $purpose, string $token, string $fingerprint): bool
    {
        // Uso unico: sai da cache mesmo quando nao bate certo.
        $expected = Cache::pull($this->cacheKey($purpose, $token));

        return is_string($expected) && hash_equals($expected, $fingerprint);
    }

    private function cacheKey(string $purpose, string $token): string
    {
        return "mcp:{$purpose}:".hash('sha256', $token);
    }
}
