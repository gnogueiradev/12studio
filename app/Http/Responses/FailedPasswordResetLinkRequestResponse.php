<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Laravel\Fortify\Contracts\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\FailedPasswordResetLinkRequestResponse as FortifyFailedPasswordResetLinkRequestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Um email que nao existe responde como um link enviado.
 *
 * A recuperacao de password so serve a equipa: a um cliente o User nao envia
 * nada, mas o broker diz "enviado". Se um email desconhecido continuasse a dar
 * "nao ha ninguem com este email", a diferenca dizia a quem pergunta que o
 * email e de um cliente da loja.
 *
 * O "link pedido ha menos de um minuto" tambem: o broker cria o token antes
 * de o User decidir nao enviar, por isso um segundo pedido so dava esse erro
 * a emails que existem — clientes incluidos (2.a ronda de seguranca de
 * 2026-12-10). Continua a sair so um email.
 */
class FailedPasswordResetLinkRequestResponse extends FortifyFailedPasswordResetLinkRequestResponse
{
    public function toResponse($request): Response
    {
        if (in_array($this->status, [Password::INVALID_USER, Password::RESET_THROTTLED], true)) {
            return app(SuccessfulPasswordResetLinkRequestResponse::class, ['status' => Password::RESET_LINK_SENT])
                ->toResponse($request);
        }

        return parent::toResponse($request);
    }
}
