<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Em producao, o www e o dominio sem www sao o mesmo site: quem chega pelo
 * gemeo que nao e o do APP_URL vai para o do APP_URL, com 301.
 *
 * Sem isto o www servia a loja inteira em duplicado (verificacao de SEO de
 * 2026-12-11: https://www.twelvestudio.pt respondia 200), e como os
 * canonicals, o hreflang e o sitemap usam o host do pedido, cada copia
 * dizia-se a original. O Google dividia os links e a autoridade pelas duas.
 *
 * So GET e HEAD, que e o que um motor de busca e um link pedem. Um POST que
 * chegue ao www (um formulario aberto la, um webhook mal configurado) segue
 * como estava: o Stripe e a Etsy nao seguem redirects, e um aviso perdido
 * custava mais do que uma copia.
 *
 * O mesmo para o "/index.php" a frente do caminho (withoutFrontController).
 *
 * So o gemeo www: outros subdominios e outros hosts ficam com o ForceHttps e
 * o TrustHosts. Corre antes do ForceHttps, para o http://www ir direto para
 * o https sem www num so salto.
 */
class CanonicalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $target = $this->canonicalHost($request);
        $uri = $this->withoutFrontController($request);

        if ($target === null && $uri === null) {
            return $next($request);
        }

        $scheme = config('security.force_https') ? 'https' : $request->getScheme();

        return redirect()->away($scheme.'://'.($target ?? $request->getHttpHost()).($uri ?? $request->getRequestUri()), 301);
    }

    /**
     * O endereco sem o "/index.php" a frente, quando o pedido o traz.
     *
     * O Nginx entrega ao Laravel tanto "/produtos" como "/index.php/produtos",
     * e o segundo servia a loja inteira em duplicado, com canonical e hreflang
     * a apontar para si proprio (verificacao de SEO de 2026-12-24). Em todos
     * os ambientes, que o endereco e errado em qualquer um; so GET e HEAD,
     * pela mesma razao do www.
     */
    private function withoutFrontController(Request $request): ?string
    {
        if (! $request->isMethodSafe()) {
            return null;
        }

        if (preg_match('#^/index\.php(?:/+([^?]*))?(\?.*)?$#', $request->getRequestUri(), $match) !== 1) {
            return null;
        }

        return '/'.($match[1] ?? '').($match[2] ?? '');
    }

    private function canonicalHost(Request $request): ?string
    {
        if (! app()->isProduction() || ! $request->isMethodSafe()) {
            return null;
        }

        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $host = strtolower($request->getHost());

        if ($appHost === '' || $host === $appHost) {
            return null;
        }

        $twin = str_starts_with($appHost, 'www.') ? substr($appHost, 4) : 'www.'.$appHost;

        return $host === $twin ? $appHost : null;
    }
}
