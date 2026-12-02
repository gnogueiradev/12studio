<?php

namespace App\Mcp\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockTimeoutException;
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
 * nao bate certo. Gasta-la e serializado por um cadeado: o `Cache::pull` e
 * um get e um forget (na cache da base de dados, nao atomicos), e dois
 * pedidos com o mesmo token passariam os dois.
 */
final class ConfirmationTokens
{
    /** Quanto tempo vale uma confirmacao. */
    public const MINUTES = 10;

    /** O cadeado de gastar: quanto dura e quanto se espera por ele. */
    private const LOCK_SECONDS = 5;

    private const LOCK_WAIT_SECONDS = 2;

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

    /**
     * Gasta a confirmacao: true so se ainda valia e a impressao e a mesma.
     * Se outro pedido a estiver a gastar (o cadeado nao vem a tempo), recusa.
     */
    public function consume(string $purpose, string $token, string $fingerprint): bool
    {
        try {
            // Uso unico: sai da cache mesmo quando nao bate certo.
            $expected = Cache::lock(self::lockName($purpose, $token), self::LOCK_SECONDS)
                ->block(self::LOCK_WAIT_SECONDS, fn (): mixed => Cache::pull($this->cacheKey($purpose, $token)));
        } catch (LockTimeoutException) {
            return false;
        }

        return is_string($expected) && hash_equals($expected, $fingerprint);
    }

    /** O nome do cadeado de gastar um token (so o hash, como a chave). */
    public static function lockName(string $purpose, string $token): string
    {
        return "mcp-confirm:{$purpose}:".hash('sha256', $token);
    }

    private function cacheKey(string $purpose, string $token): string
    {
        return "mcp:{$purpose}:".hash('sha256', $token);
    }
}
