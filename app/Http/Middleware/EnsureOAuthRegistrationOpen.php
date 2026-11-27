<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * O registo dinamico de clientes OAuth (/oauth/register) e aberto a quem
 * passar: e assim que o claude.ai cria o conector. Com os conectores ja
 * criados, MCP_OAUTH_REGISTRATION=false fecha-o (revisao de seguranca de
 * 2026-11-27); os clientes que ja existem continuam a funcionar.
 */
class EnsureOAuthRegistrationOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('mcp.oauth_registration'), 404);

        return $next($request);
    }
}
