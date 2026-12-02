<?php

namespace App\Http\Middleware;

use App\Services\StoreSettings;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * O idioma das paginas da montra (alias `store.locale`).
 *
 * Vem do prefixo do URL ('/en/...') e nunca da sessao: cada idioma tem o seu
 * endereco, que e o que os motores de busca indexam e o que se partilha. Sem
 * prefixo e o de omissao. Um idioma que esta loja desligou da 404 (salvo nas
 * rotas dos links dos emails, `FALLS_BACK`).
 *
 * Partilha com o frontend o idioma e os textos da montra. Corre como
 * middleware de rota — depois do HandleInertiaRequests, que vive no grupo
 * `web` e ainda nao sabe o idioma —, e so nas rotas da montra: o backoffice
 * nao leva estes textos.
 */
class SetStoreLocale
{
    /**
     * A marca (`->defaults(SetStoreLocale::FALLS_BACK, true)`) das rotas dos
     * links dos emails (sair, preferencias, recusar ofertas, confirmar a
     * newsletter): com o prefixo de uma lingua conhecida que a loja desligou
     * depois de o email sair, abrem na lingua de omissao em vez de dar 404.
     * Uma lingua desconhecida nem chega aqui (o `{locale}` das rotas so
     * aceita as do config), e as outras rotas continuam a dar 404.
     */
    public const FALLS_BACK = 'locale_falls_back';

    public function __construct(
        private StoreSettings $store,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $default = (string) config('locales.default');
        $locale = $request->route('locale') ?? $default;

        if (is_string($locale) && ! $this->store->hasLocale($locale) && $this->fallsBack($request, $locale)) {
            $locale = $default;
        }

        if (! is_string($locale) || ! $this->store->hasLocale($locale)) {
            abort(404);
        }

        // Os controladores nao recebem o idioma (nem a marca) como argumento:
        // o mesmo controlador serve '/produtos/x' e '/en/produtos/x'.
        $request->route()?->forgetParameter('locale');
        $request->route()?->forgetParameter(self::FALLS_BACK);

        $this->apply($locale);

        return $next($request);
    }

    private function fallsBack(Request $request, string $locale): bool
    {
        return ($request->route()?->defaults[self::FALLS_BACK] ?? false) === true
            && array_key_exists($locale, (array) config('locales.available'));
    }

    /**
     * Poe o idioma em vigor e partilha-o com o frontend, com os textos da
     * montra. Tambem usado pelas paginas de erro (StoreErrorPage), que nao
     * passam por este middleware.
     */
    public function apply(string $locale): void
    {
        app()->setLocale($locale);

        Inertia::share('locale', [
            'current' => $locale,
            'default' => (string) config('locales.default'),
            'available' => collect($this->store->locales())
                ->map(fn (string $code): array => [
                    'code' => $code,
                    'name' => (string) config("locales.available.$code.name"),
                    'intl' => (string) config("locales.available.$code.intl"),
                    // O <html lang> que o Blade escreve na primeira carga: o
                    // StoreLayout repoe-no quando o idioma muda sem recarregar.
                    'hreflang' => (string) config("locales.available.$code.hreflang"),
                ])
                ->all(),
        ]);

        // Uma vez por idioma: o cliente guarda os textos e so os volta a pedir
        // quando muda de lingua (a chave muda com ela).
        Inertia::share('i18n', Inertia::once(fn (): array => (array) trans('store', [], $locale))
            ->as("i18n.$locale"));
    }
}
