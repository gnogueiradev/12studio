<?php

namespace App\Http\Controllers;

use App\Email\Webhooks\BrevoEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Os avisos da Brevo sobre emails que nao chegaram (endereco inexistente) ou
 * que a pessoa marcou como spam.
 *
 * A Brevo nao assina os pedidos: o segredo vai no caminho
 * (/webhooks/email/{secret}) e compara-se em tempo constante. Sem segredo
 * configurado, ou com um errado, a porta nao existe (404).
 *
 * Com o segredo certo responde-se sempre 200, mesmo a eventos ignorados ou a
 * corpos tortos: um erro faria a Brevo repetir para sempre.
 */
class EmailWebhookController extends Controller
{
    public function __invoke(Request $request, string $secret, BrevoEvents $events): Response
    {
        $expected = config('services.brevo.webhook_secret');

        if (! is_string($expected) || $expected === '' || ! hash_equals($expected, $secret)) {
            abort(404);
        }

        $payload = json_decode($request->getContent(), true);

        if (is_array($payload)) {
            $events->handle($payload);
        }

        return response()->noContent(200);
    }
}
