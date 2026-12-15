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

    private const VISIT = ['regex:/^[A-Za-z0-9_-]{8,36}$/'];

    private const MAX_BODY = 4096;

    public function __invoke(Request $request, VisitRecorder $recorder): Response
    {
        if (! $this->sameSite($request) || strlen((string) $request->getContent()) > self::MAX_BODY) {
            return response()->noContent();
        }

        // O sendBeacon do browser pode mandar o JSON como text/plain.
        $body = json_decode((string) $request->getContent(), true);

        $validator = Validator::make(is_array($body) ? $body : [], [
            'k' => ['required', 'string', 'in:view,ping'],
            'path' => ['required', 'string', 'min:1', 'max:300', 'starts_with:/', 'regex:/^\/[\x21-\x7E]*$/'],
            'entry' => ['sometimes', 'boolean'],
            'ref' => ['nullable', 'string', 'max:500'],
            'utm' => ['nullable', 'string', 'max:80'],
            'tab' => ['required', 'string', ...self::ID],
            'visit' => ['nullable', 'string', ...self::VISIT],
        ]);

        if (! $validator->fails()) {
            /** @var array{k: string, path: string, entry?: bool, ref?: ?string, utm?: ?string, tab: string, visit?: ?string} $beacon */
            $beacon = $validator->validated();
            $recorder->record($request, $beacon);
        }

        return response()->noContent();
    }

    /**
     * Sem CSRF, qualquer pagina de fora podia mandar o beacon dos seus
     * visitantes: so conta quem vem do proprio site.
     */
    private function sameSite(Request $request): bool
    {
        $fetchSite = $request->headers->get('Sec-Fetch-Site');

        if ($fetchSite !== null && $fetchSite !== 'same-origin') {
            return false;
        }

        $origin = $request->headers->get('Origin');

        if ($origin === null) {
            return true;
        }

        $own = parse_url((string) config('app.url'), PHP_URL_HOST);
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($own) && is_string($host) && strcasecmp($own, $host) === 0;
    }
}
