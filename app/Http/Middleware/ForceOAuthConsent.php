<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Obriga o GET /oauth/authorize a mostrar sempre o ecra de consentimento
 * (revisao de seguranca de 2026-12-10).
 *
 * O AuthorizationController do Passport aprova sozinho, num simples GET, um
 * pedido de um cliente a quem a conta ja deu os mesmos scopes (token ativo),
 * a menos que o `prompt` traga `consent`. Esse GET nao passa pelo
 * NotifyOAuthApproval (so no POST/DELETE): um link aberto por um admin com
 * sessao dava um codigo novo a quem o mandou, sem ecra nem aviso.
 *
 * Junta-se `consent` ao `prompt` e tira-se o `none`: com `none` o Passport
 * ignora tudo o resto e voltava a aprovar calado.
 */
class ForceOAuthConsent
{
    public function handle(Request $request, Closure $next): Response
    {
        $prompt = collect(explode(' ', is_string($value = $request->query('prompt')) ? $value : ''))
            ->map(fn (string $value): string => trim($value))
            ->filter(fn (string $value): bool => $value !== '' && $value !== 'none')
            ->push('consent')
            ->unique()
            ->implode(' ');

        $request->query->set('prompt', $prompt);
        $request->merge(['prompt' => $prompt]);

        return $next($request);
    }
}
