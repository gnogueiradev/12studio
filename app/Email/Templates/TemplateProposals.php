<?php

namespace App\Email\Templates;

use App\Mcp\Support\ConfirmationTokens;
use Illuminate\Support\Facades\Cache;

/**
 * As propostas do `template_save` (MCP) por gravar: o que o primeiro passo
 * validou (campos e layout ja limpos), para a pagina do backoffice do
 * `preview_url` mostrar o email proposto em HTML.
 *
 * Fica na cache com a confirmacao e pelo mesmo tempo (10 minutos), presa ao
 * mesmo token: na chave so vai o hash dele, como no `ConfirmationTokens`. O
 * segundo passo esquece-a, por isso o link morre com a confirmacao.
 *
 * @phpstan-type Proposal array{key: string, locale: string, fields: array<string, string>, layout: list<array<string, mixed>>|null, replace_layout: bool}
 */
final class TemplateProposals
{
    /**
     * @param  Proposal  $proposal
     */
    public static function put(string $token, array $proposal): void
    {
        Cache::put(self::cacheKey($token), $proposal, now()->addMinutes(ConfirmationTokens::MINUTES));
    }

    /**
     * A proposta, ou null se ja nao existe (expirou, foi usada ou nunca existiu).
     *
     * @return Proposal|null
     */
    public static function get(string $token): ?array
    {
        $proposal = Cache::get(self::cacheKey($token));

        // So o que o `put` la pos: outra coisa na cache e como nao haver nada.
        if (! is_array($proposal)
            || ! is_string($proposal['key'] ?? null)
            || ! is_string($proposal['locale'] ?? null)
            || ! is_array($proposal['fields'] ?? null)
            || ! (is_array($proposal['layout'] ?? null) || ($proposal['layout'] ?? null) === null)
            || ! is_bool($proposal['replace_layout'] ?? null)) {
            return null;
        }

        /** @var Proposal $proposal */
        return $proposal;
    }

    public static function forget(string $token): void
    {
        Cache::forget(self::cacheKey($token));
    }

    private static function cacheKey(string $token): string
    {
        return 'mcp:template-proposal:'.hash('sha256', $token);
    }
}
