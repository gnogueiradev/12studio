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
 * So o gemeo www: outros subdominios e outros hosts ficam com o ForceHttps e
 * o TrustHosts. Corre antes do ForceHttps, para o http://www ir direto para
 * o https sem www num so salto.
 */
class CanonicalHost
{
    public function handle(Request $request, Closure $next): Response
    {
        $target = $this->canonicalHost($request);

        if ($target === null) {
            return $next($request);
        }

        $scheme = config('security.force_https') ? 'https' : $request->getScheme();

        return redirect()->away($scheme.'://'.$target.$request->getRequestUri(), 301);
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
