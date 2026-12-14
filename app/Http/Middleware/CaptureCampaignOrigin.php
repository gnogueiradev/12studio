<?php

namespace App\Http\Middleware;

use App\Marketing\CampaignOrigin;
use Closure;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Guarda na sessao de onde chegou o visitante da montra (alias
 * `store.campaign`; App\Marketing\CampaignOrigin). Uma falha aqui nunca tira
 * a pagina a ninguem: vai ao relatorio so com a classe da excecao.
 */
class CaptureCampaignOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            CampaignOrigin::capture($request);
        } catch (Throwable $exception) {
            report(new RuntimeException('Origem da visita por guardar: '.class_basename($exception)));
        }

        return $next($request);
    }
}
