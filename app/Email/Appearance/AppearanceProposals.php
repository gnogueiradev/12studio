<?php

namespace App\Email\Appearance;

use App\Mcp\Support\ConfirmationTokens;
use App\Services\EmailAppearance;
use Illuminate\Support\Facades\Cache;

/**
 * As propostas do `email_appearance_save` (MCP) por gravar: o aspeto que o
 * primeiro passo validou, para a pagina do backoffice do `preview_url`
 * mostrar o email de exemplo com ele.
 *
 * Como as `TemplateProposals`: na cache com a confirmacao e pelo mesmo tempo
 * (10 minutos), so com o hash do token na chave, e esquecida no segundo
 * passo, por isso o link morre com a confirmacao.
 *
 * @phpstan-import-type Appearance from EmailAppearance
 */
final class AppearanceProposals
{
    /**
     * @param  Appearance  $appearance
     */
    public static function put(string $token, array $appearance): void
    {
        Cache::put(self::cacheKey($token), $appearance, now()->addMinutes(ConfirmationTokens::MINUTES));
    }

    /**
     * A proposta, ou null se ja nao existe. Passa outra vez pelo `normalize`:
     * o que vem da cache nunca chega ao CSS sem as regras.
     *
     * @return Appearance|null
     */
    public static function get(string $token): ?array
    {
        $appearance = Cache::get(self::cacheKey($token));

        return is_array($appearance) ? EmailAppearance::normalize($appearance) : null;
    }

    public static function forget(string $token): void
    {
        Cache::forget(self::cacheKey($token));
    }

    private static function cacheKey(string $token): string
    {
        return 'mcp:email-appearance-proposal:'.hash('sha256', $token);
    }
}
