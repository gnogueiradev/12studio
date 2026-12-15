<?php

use App\Alerts\SystemAlerts;
use App\Http\Middleware\CanonicalHost;
use App\Http\Middleware\CaptureCampaignOrigin;
use App\Http\Middleware\CloudflareClientIp;
use App\Http\Middleware\EndStaleCustomerSession;
use App\Http\Middleware\EnsureAccountUsable;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureCustomerUsable;
use App\Http\Middleware\EnsureLoginGate;
use App\Http\Middleware\EnsureMcpToken;
use App\Http\Middleware\EnsureOwner;
use App\Http\Middleware\EnsureProductionAccess;
use App\Http\Middleware\EnsureShopOpen;
use App\Http\Middleware\EnsureStoreOpen;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetStoreLocale;
use App\Http\Middleware\ShareStorefront;
use App\Http\Middleware\ThrottlePasswordReset;
use App\Support\LocalizedUrl;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // Os avisos de fora (a Etsy) entram sem o grupo `web`: sao servidores,
        // nao browsers — sem sessao, sem cookies, sem CSRF. Guarda-os a
        // assinatura de cada pedido.
        then: fn () => Route::group([], __DIR__.'/../routes/webhooks.php'),
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Em producao a app corre ATRAS do Nginx Proxy Manager, que termina o
        // TLS e fala com o container em HTTP simples. Sem esta linha o Laravel
        // acredita no que ve — http, e o IP do proxy — e perde tres coisas de
        // uma so vez:
        //
        //   1. $request->isSecure() da false, e o cookie do cadeado sai SEM a
        //      flag Secure (LoginGateController passa-lhe isSecure()).
        //   2. $request->ip() devolve o IP do container do proxy a TODOS os
        //      visitantes. Os rate limiters do FortifyServiceProvider ficam com
        //      a componente de IP constante — o de passkeys, que e
        //      sessao|ip, degrada para "por sessao", e uma sessao roda-se.
        //   3. route()/url() geram http:// nos links dos emails de reset e de
        //      verificacao.
        //
        // Sem `at:` de proposito: assim o TrustProxies le o
        // config/trustedproxy.php (TRUSTED_PROXIES), por omissao '*'. O
        // servico `app` nao publica portas, mas esta em redes Docker
        // partilhadas com outros projetos, e com '*' qualquer vizinho forjava
        // o X-Forwarded-For (revisao de seguranca de 2026-11-27). Em producao,
        // a sub-rede do NPM, que ao contrario do IP do container nao muda a
        // cada restart.
        //
        // O X-Forwarded-Host e o X-Forwarded-Port ficam de FORA: o NPM manda o
        // Host verdadeiro e nao toca nesses dois, por isso o que o cliente la
        // pusesse chegava ao PHP tal e qual e mudava o dominio dos links. No
        // pen testing de 2026-11-27 o email de reset do dono saiu com o token
        // num link para o dominio do atacante. Sem eles o Symfony le o Host e,
        // com o proto https, a porta 443.
        // Guardado por tests/Feature/TrustedProxiesTest.php.
        // Antes do TrustProxies: atras da Cloudflare, poe no X-Forwarded-For o
        // IP do cliente que a Cloudflare viu (ver config/trustedproxy.php).
        $middleware->prepend(CloudflareClientIp::class);

        // Os cabecalhos de seguranca no global e por fora de tudo: no grupo
        // `web` faltavam nas respostas que nascem antes dele ou dos
        // middlewares que lhe ficam a frente — 404 e 405 do router, 419 do
        // CSRF, 409 do Inertia, 429 dos limitadores (2.a ronda de seguranca
        // de 2026-12-10). A resposta e tratada depois de tudo o resto, com a
        // rota ja resolvida e os proxies ja lidos.
        $middleware->prepend(SecurityHeaders::class);

        $middleware->trustProxies(
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Em producao, o gemeo www do dominio volta para o do APP_URL (301,
        // so GET e HEAD): o mesmo site em dois hosts dividia-o no Google. Antes
        // do ForceHttps, para o http://www ser um so salto.
        //
        // Em producao, http volta para https (308). No fim do global de
        // proposito: tem de correr depois do TrustProxies, senao o isSecure()
        // ainda nao leu o X-Forwarded-Proto do proxy. Inclui o MCP e os
        // webhooks, que nao passam pelo grupo `web`.
        $middleware->append(CanonicalHost::class);
        $middleware->append(ForceHttps::class);

        // Com o TRUSTED_HOSTS escrito, em producao so se aceitam pedidos para
        // esses hosts, para o dominio do APP_URL (e os subdominios dele, como
        // o www) e para localhost (o health check do Jenkins e do Docker bate
        // em http://localhost/up). Um Host forjado (um "default site" do proxy
        // que caisse nesta app) deixa de chegar aos links. Fora de producao e
        // nos testes o Laravel nao o aplica. Lido a cada pedido: o config ja
        // carregou.
        //
        // Sem TRUSTED_HOSTS a lista fica vazia e o Symfony aceita qualquer
        // Host. No deploy de 2026-11-27 o APP_URL de producao nao era o
        // dominio, e a verificacao ligada por omissao recusou o proprio site
        // com 400 (montra, backoffice, MCP e webhooks): so liga quando alguem
        // escreve os hosts e confirma o APP_URL.
        $middleware->trustHosts(at: function (): array {
            $hosts = array_filter(array_map('trim', explode(',', (string) config('security.trusted_hosts'))));

            if ($hosts === []) {
                return [];
            }

            $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

            return [
                '^localhost$',
                '^127\.0\.0\.1$',
                ...(is_string($appHost) && $appHost !== '' ? ['^(.+\.)?'.preg_quote($appHost).'$'] : []),
                ...array_map(fn (string $host): string => '^'.preg_quote($host).'$', $hosts),
            ];
        }, subdomains: false);

        // `_fbp`/`_fbc`: escritos pelo Pixel da Meta no browser (com consentimento),
        // nunca pelo Laravel; encriptados nao se liam (App\Marketing\MetaPixel).
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state', '_fbp', '_fbc']);

        // O AddLinkHeadersForPreloadedAssets do starter kit NAO entra aqui: punha
        // num unico header `Link` os 26 assets que o Vite pre-carrega, 2 439
        // bytes so nesse header. No /login o bloco de headers chegava a 4 725
        // bytes e o nginx, que le a resposta do php-fpm num buffer de 4096
        // (fastcgi_buffer_size), deitava fora um 200 valido e devolvia 502
        // ("upstream sent too big header"). O preload nao se perde: as tags
        // <link rel="modulepreload"> continuam a ir no HTML — so deixa de haver
        // o adianto de as anunciar antes do parse.
        // Guardado por tests/Feature/ResponseHeaderSizeTest.php.
        $middleware->web(append: [
            HandleAppearance::class,
            // Antes do Inertia: a sessao de cliente com uma palavra-passe
            // antiga sai antes de a pagina (e o `storefront.customer`) a ler.
            EndStaleCustomerSession::class,
            HandleInertiaRequests::class,
            // O Fortify limita o login, o 2FA e as passkeys por
            // config/fortify.php, mas nao le limitador nenhum para as rotas de
            // reposicao de password — daí este.
            ThrottlePasswordReset::class,
            // Uma password mudada noutro sitio acaba com esta sessao: quem
            // tivesse roubado a sessao do dono ficava la dentro depois de ele
            // mudar a password (revisao de seguranca de 2026-11-27). A sessao
            // de quem a muda guarda a nova no fim do pedido e continua.
            AuthenticateSession::class,
            // Conta desativada sai; password dada pelo dono tem de ser mudada;
            // dono e admins sem segundo fator vao ativa-lo.
            EnsureAccountUsable::class,
        ]);

        // Quem nao tem sessao: as rotas da conta do cliente mandam para o
        // /entrar da montra; tudo o resto (backoffice, Fortify) segue para o
        // login da equipa como sempre. O idioma sai do prefixo da rota: o
        // `auth` corre antes do SetStoreLocale (a prioridade dos middlewares),
        // e o idioma da aplicacao ainda nao e o da pagina.
        $middleware->redirectGuestsTo(fn (Request $request): string => $request->routeIs('store.account*', 'i18n.store.account*')
            ? LocalizedUrl::path('/entrar', (string) ($request->route('locale') ?? config('locales.default')))
            : route('login'));

        // A assinatura antes do route model binding: ao contrario, um id que
        // nao existe dava 404 e um que existe dava 403, e meia duzia de
        // pedidos sem assinatura contavam os clientes, as encomendas e os
        // inscritos da newsletter (2.a ronda de seguranca de 2026-12-10).
        $middleware->prependToPriorityList(
            before: SubstituteBindings::class,
            prepend: ValidateSignature::class,
        );

        $middleware->alias([
            'admin' => EnsureAdmin::class,
            'production' => EnsureProductionAccess::class,
            'owner' => EnsureOwner::class,
            'mcp.token' => EnsureMcpToken::class,
            // Aplicado a TODAS as rotas do Fortify via config/fortify.php.
            'login-gate' => EnsureLoginGate::class,
            // Montra fechada -> "em breve" (o admin passa, em pre-visualizacao).
            'store.open' => EnsureStoreOpen::class,
            'store.campaign' => CaptureCampaignOrigin::class,
            // Carrinho e compra: 404 enquanto as compras estao desligadas.
            'shop.open' => EnsureShopOpen::class,
            // A area do cliente: desativado ou passado a equipa, sai da guarda `customer`.
            'customer.usable' => EnsureCustomerUsable::class,
            // Idioma da montra pelo prefixo do URL ('/en/...').
            'store.locale' => SetStoreLocale::class,
            // Menus, contactos e redes que o StoreLayout mostra.
            'store.shared' => ShareStorefront::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Tudo o que o Laravel reportaria (os 404, validacoes e afins ja
        // ficaram de fora) vai tambem para o #sistema do Discord. Nao devolve
        // false: o log continua a receber a excecao como sempre.
        $exceptions->report(function (Throwable $exception): void {
            app(SystemAlerts::class)->exception($exception);
        });

        // Um modelo que nao existe e um 404 sem mais: o Laravel punha na
        // mensagem a classe e o id ("No query results for model
        // [App\Models\CartItem] 3"), e o JSON levava-a a quem pedisse
        // (pen testing de 2026-12-10).
        $exceptions->map(
            ModelNotFoundException::class,
            fn (ModelNotFoundException $exception): NotFoundHttpException => new NotFoundHttpException('Not Found.', $exception),
        );

        $exceptions->shouldRenderJsonWhen(
            // mcp e os endpoints OAuth de maquina: clientes de API, que querem
            // JSON e nunca uma pagina de erro HTML (nem, com APP_DEBUG ligado
            // por engano, um trace). O oauth/authorize fica de fora de
            // proposito: e uma pagina para pessoas, e um visitante sem sessao
            // tem de ser mandado para o login, nao receber um 401 em JSON.
            fn (Request $request) => $request->is('api/*', 'mcp', 'mcp/*', 'oauth/token', 'oauth/register', 'webhooks/*') || $request->expectsJson(),
        );
    })->create();
