<?php

namespace App\Http\Responses;

use Inertia\Inertia;
use Laravel\Fortify\Http\Responses\LogoutResponse as FortifyLogoutResponse;

/**
 * O logout da equipa (Fortify), mais o Inertia::clearHistory() (revisao de
 * seguranca de 2026-12-10): sem ele, o historico do browser guardava as
 * paginas do backoffice e o botao "voltar" num computador partilhado
 * mostrava clientes e encomendas depois de sair.
 *
 * Corre depois do invalidate() do Fortify, por isso a marca fica na sessao
 * nova e chega a pagina seguinte.
 */
class LogoutResponse extends FortifyLogoutResponse
{
    public function toResponse($request)
    {
        Inertia::clearHistory();

        return parent::toResponse($request);
    }
}
