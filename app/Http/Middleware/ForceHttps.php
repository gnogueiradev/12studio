<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Em producao, todo o pedido que chegue em http volta para https.
 *
 * Ate aqui so o Nginx Proxy Manager fazia o redirect, e so se o "Force SSL"
 * estivesse ligado no proxy host: um proxy host novo sem ele, ou um vizinho
 * das redes Docker partilhadas a falar direto com o container, servia a loja
 * em http, com cookies e formularios em claro. Agora a app recusa-o ela
 * propria, dentro da imagem e guardada por testes (ForceHttpsTest).
 *
 * Corre depois do TrustProxies (append no global): o isSecure() so diz a
 * verdade com o X-Forwarded-Proto do proxy ja lido.
 *
 * 308 e nao 301: o browser repete o MESMO metodo e corpo. Um POST (um
 * formulario, um aviso do Stripe ou da Etsy) com 301 virava GET e perdia-se.
 *
 * O localhost fica de fora: o health check do Docker e do Jenkins bate em
 * http://localhost/up de dentro do container, sem proxy nenhum.
 *
 * O destino usa o Host do pedido so quando e o dominio do APP_URL (ou um
 * subdominio, como o www). Outro Host qualquer vai para o APP_URL: um Host
 * forjado nao transforma isto num redirect para o dominio de outra pessoa.
 *
 * Atencao a Cloudflare: o modo SSL tem de ser "Full" ou "Full (strict)". Em
 * "Flexible" a Cloudflare fala http com o NPM, o proto chega http, e o site
 * entra num ciclo de redirects. Travao: FORCE_HTTPS=false no .env.
 */
class ForceHttps
{
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->shouldRedirect($request)) {
            return $next($request);
        }

        return redirect()->away($this->secureUrl($request), 308);
    }

    private function shouldRedirect(Request $request): bool
    {
        return config('security.force_https')
            && app()->isProduction()
            && ! $request->isSecure()
            && ! in_array(strtolower($request->getHost()), self::LOCAL_HOSTS, true);
    }

    private function secureUrl(Request $request): string
    {
        $host = strtolower($request->getHost());
        $appHost = strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));

        $trusted = $appHost !== '' && ($host === $appHost || str_ends_with($host, '.'.$appHost));

        return 'https://'.($trusted || $appHost === '' ? $host : $appHost).$request->getRequestUri();
    }
}
