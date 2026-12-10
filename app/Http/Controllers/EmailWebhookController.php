<?php

namespace App\Http\Controllers;

use App\Email\Webhooks\BrevoEvents;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Os avisos da Brevo sobre emails que nao chegaram (endereco inexistente) ou
 * que a pessoa marcou como spam.
 *
 * A Brevo nao assina os pedidos: o segredo vai no caminho
 * (/webhooks/email/{secret}) e compara-se em tempo constante. Sem segredo
 * configurado, ou com um errado, a porta nao existe (404).
 *
 * Um segredo configurado com menos de MIN_SECRET_LENGTH caracteres tambem
 * fecha a porta (revisao de seguranca de 2026-12-10): e a unica coisa que
 * guarda este caminho, e um curto adivinhava-se. Fica no log, para o dono
 * gerar outro (como diz o .env.example).
 *
 * Com o segredo certo responde-se sempre 200, mesmo a eventos ignorados ou a
 * corpos tortos: um erro faria a Brevo repetir para sempre.
 */
class EmailWebhookController extends Controller
{
    public const MIN_SECRET_LENGTH = 32;

    public function __invoke(Request $request, string $secret, BrevoEvents $events): Response
    {
        $expected = config('services.brevo.webhook_secret');

        if (! is_string($expected) || $expected === '') {
            abort(404);
        }

        if (strlen($expected) < self::MIN_SECRET_LENGTH) {
            Log::warning('BREVO_WEBHOOK_SECRET tem menos de '.self::MIN_SECRET_LENGTH.' caracteres: os avisos da Brevo sao recusados ate haver um mais comprido.');

            abort(404);
        }

        if (! hash_equals($expected, $secret)) {
            abort(404);
        }

        $payload = json_decode($request->getContent(), true);

        if (is_array($payload)) {
            $events->handle($payload);
        }

        return response()->noContent(200);
    }
}
