<?php

namespace App\Http\Middleware;

use App\Services\StoreSettings;
use App\Store\Seo;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * O porteiro da montra publica (alias `store.open`).
 *
 * Fechada: '/' devolve a landing "em breve" e as outras paginas da montra
 * dao 404 — a loja ainda nao existe para quem visita. O admin passa na mesma — e assim que prepara o lancamento —
 * e a montra leva `storePreview` para o StoreLayout mostrar que so ele a ve.
 */
class EnsureStoreOpen
{
    public function __construct(
        private StoreSettings $store,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->store->isOpen()) {
            Inertia::share('storePreview', false);

            return $next($request);
        }

        // A guarda da equipa e nao a por omissao: numa rota `auth:customer`
        // essa e a do cliente, e o admin com as duas sessoes dava 404.
        if (Auth::guard('web')->user()?->isAdmin()) {
            Inertia::share('storePreview', true);

            return $next($request);
        }

        abort_unless($request->routeIs('home', 'i18n.home'), 404);

        // Pelo Router::toResponse e nao so ->toResponse(): e ele que prepara a
        // resposta (Content-Type incluido) como faria a um controlador, e sem
        // isso o SecurityHeaders nao a reconhecia como HTML e saltava o CSP.
        //
        // Enquanto a loja esta fechada, a "em breve" e a unica pagina que o
        // Google ve: leva titulo, descricao, canonical e a marca em JSON-LD,
        // para o nome e o que a loja faz ja ficarem indexados antes do
        // lancamento. So existe em portugues (o texto da pagina e fixo), por
        // isso o canonical de /en, /es e /fr e o da raiz e nao ha hreflang.
        $default = (string) config('locales.default');
        $title = trans('seo.home_title', [], $default);

        return Router::toResponse($request, Inertia::render('coming-soon', ['title' => $title])->withViewData(['seo' => Seo::make(
            path: '/',
            title: $title,
            description: trans('seo.home_description', [], $default),
            jsonLd: [Seo::organization(), Seo::website()],
            localized: false,
        )]));
    }
}
