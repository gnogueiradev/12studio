<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Stats\VisitRecorder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * O beacon das visitas (`POST /v`): o JS da montra manda um pedaco de JSON a
 * cada pagina vista e um "ainda aqui" a cada 45 s. Sem sessao nem CSRF.
 * Responde sempre 204 vazio: quando regista, quando recusa e quando o corpo
 * e invalido (um beacon estragado nao merece um 422 nem um redirect).
 */
class VisitBeaconController extends Controller
{
    private const ID = ['regex:/^[A-Za-z0-9_-]{8,40}$/'];

    public function __invoke(Request $request, VisitRecorder $recorder): Response
    {
        // O sendBeacon do browser pode mandar o JSON como text/plain.
        $body = json_decode((string) $request->getContent(), true);

        $validator = Validator::make(is_array($body) ? $body : [], [
            'k' => ['required', 'string', 'in:view,ping'],
            'path' => ['required', 'string', 'min:1', 'max:300', 'starts_with:/'],
            'entry' => ['sometimes', 'boolean'],
            'ref' => ['nullable', 'string', 'max:500'],
            'utm' => ['nullable', 'string', 'max:80'],
            'tab' => ['required', 'string', ...self::ID],
            'visit' => ['nullable', 'string', ...self::ID],
        ]);

        if (! $validator->fails()) {
            /** @var array{k: string, path: string, entry?: bool, ref?: ?string, utm?: ?string, tab: string, visit?: ?string} $beacon */
            $beacon = $validator->validated();
            $recorder->record($request, $beacon);
        }

        return response()->noContent();
    }
}
