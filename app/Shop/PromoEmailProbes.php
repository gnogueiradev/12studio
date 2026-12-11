<?php

namespace App\Shop;

use App\Models\PromoCode;
use App\Support\ClientIp;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Quantas caixas de correio diferentes cada visitante pode experimentar com
 * os codigos de desconto.
 *
 * Um codigo "um por email" (ou pessoal) responde "este email ja o usou": com
 * um codigo publico qualquer, isso dizia a quem quer que fosse se um email ja
 * era cliente da loja, e ate se estava a comprar naquele momento (revisao de
 * seguranca de 2026-12-10). A resposta nao se pode esconder (aplicado ou
 * recusado ja e o sinal), por isso limita-se o numero de emails: quem compra
 * escreve um ou dois, quem enumera precisa de centenas.
 *
 * A conta e por caixa (PromoCode::inboxOf), por visitante (ClientIp::key) e
 * por carrinho, durante 24 horas.
 */
class PromoEmailProbes
{
    public const PER_CLIENT = 5;

    public const PER_CART = 3;

    private const TTL_SECONDS = 86400;

    /**
     * Regista o email e diz se ainda cabe. Um email ja visto nao conta outra vez.
     */
    public function allow(Request $request, int $cartId, string $email): bool
    {
        // Com chave: a cache (Redis) e partilhada com outros projetos, e um
        // sha256 simples de um email reverte-se com uma lista de emails.
        $inbox = hash_hmac('sha256', (string) PromoCode::inboxOf($email), (string) config('app.key'));

        return $this->fits('promo-emails:client:'.ClientIp::key($request), $inbox, self::PER_CLIENT)
            && $this->fits('promo-emails:cart:'.$cartId, $inbox, self::PER_CART);
    }

    private function fits(string $key, string $inbox, int $max): bool
    {
        try {
            return $this->record($key, $inbox, $max);
        } catch (LockTimeoutException) {
            // Muitos pedidos ao mesmo tempo para a mesma chave: recusa com o
            // erro normal em vez de um 500.
            return false;
        }
    }

    private function record(string $key, string $inbox, int $max): bool
    {
        return Cache::lock($key.':lock', 5)->block(3, function () use ($key, $inbox, $max): bool {
            /** @var list<string> $seen */
            $seen = Cache::get($key, []);

            if (in_array($inbox, $seen, true)) {
                return true;
            }

            if (count($seen) >= $max) {
                return false;
            }

            $seen[] = $inbox;
            Cache::put($key, $seen, self::TTL_SECONDS);

            return true;
        });
    }
}
