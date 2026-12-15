<?php

namespace Tests\Feature;

use App\Http\Middleware\CloudflareClientIp;
use App\Http\Middleware\EnsureLoginGate;
use Illuminate\Http\Middleware\TrustHosts;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Teste-guarda de infraestrutura, irmao do ResponseHeaderSizeTest: em producao
 * a app corre atras do Nginx Proxy Manager, que termina o TLS e fala com o
 * container em http simples.
 *
 * Sem o trustProxies() do bootstrap/app.php o Laravel acredita no que ve e
 * perde tres coisas de uma so vez — e nenhuma delas se nota em dev, onde o
 * Herd fala HTTP diretamente com o PHP e nao ha proxy nenhum pelo meio:
 *
 *   1. isSecure() da false e os cookies saem sem a flag Secure;
 *   2. ip() devolve o IP do proxy a TODOS os visitantes, o que achata a
 *      componente de IP dos rate limiters do FortifyServiceProvider;
 *   3. url() gera http:// nos links dos emails de reset e de verificacao.
 */
class TrustedProxiesTest extends TestCase
{
    /**
     * Rota descartavel: as tres perguntas so se podem fazer de dentro de um
     * pedido, e nenhuma rota real da app as expoe.
     */
    private function routeThatReportsTheRequest(): void
    {
        Route::get('_test/proxy', fn (Request $request) => [
            'secure' => $request->isSecure(),
            'ip' => $request->ip(),
            'url' => $request->url(),
        ]);
    }

    public function test_the_forwarded_proto_header_makes_the_request_secure(): void
    {
        $this->routeThatReportsTheRequest();

        $this->get('_test/proxy', ['X-Forwarded-Proto' => 'https'])
            ->assertOk()
            ->assertJsonPath('secure', true);
    }

    public function test_urls_are_generated_over_https_behind_the_proxy(): void
    {
        $this->routeThatReportsTheRequest();

        // O que faz a diferenca entre um email de reset que funciona e um que
        // manda o utilizador para http:// — e, com HSTS ligado, para um aviso
        // do browser.
        $response = $this->get('_test/proxy', ['X-Forwarded-Proto' => 'https']);

        $this->assertStringStartsWith('https://', $response->json('url'));
    }

    public function test_the_visitor_ip_comes_from_the_forwarded_header(): void
    {
        $this->routeThatReportsTheRequest();

        // Sem isto os limitadores de login e de passkeys viam sempre o mesmo
        // IP — o do container do proxy — e deixavam de distinguir visitantes.
        $this->get('_test/proxy', ['X-Forwarded-For' => '203.0.113.7'])
            ->assertOk()
            ->assertJsonPath('ip', '203.0.113.7');
    }

    public function test_a_forwarded_host_header_does_not_change_generated_urls(): void
    {
        $this->routeThatReportsTheRequest();

        // O NPM manda o Host verdadeiro e nao toca no X-Forwarded-Host: o que
        // o cliente pusesse nesse cabecalho chegava ao PHP tal e qual. Visto
        // no pen testing de 2026-11-27: o email de reset do dono saiu com o
        // token num link para o dominio do atacante.
        $response = $this->get('_test/proxy', [
            'X-Forwarded-Host' => 'evil.example',
            'X-Forwarded-Port' => '8443',
        ]);

        $this->assertStringNotContainsString('evil.example', $response->json('url'));
        $this->assertStringNotContainsString('8443', $response->json('url'));
    }

    public function test_a_client_cannot_choose_its_own_ip(): void
    {
        // Reverificacao de 2026-11-28, visto ao vivo: com '*' o Laravel
        // confiava em 0.0.0.0/0, todos os saltos eram "proxies", e o IP era o
        // que o cliente escrevesse no X-Forwarded-For — todos os limites por
        // IP caiam (o /avisar aceitou 10 pedidos com limite de 6). Por
        // omissao so as redes privadas (onde vive o NPM) sao proxies.
        $this->routeThatReportsTheRequest();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])
            ->get('_test/proxy', ['X-Forwarded-For' => '1.2.3.4'])
            ->assertJsonPath('ip', '203.0.113.50');
    }

    public function test_behind_the_proxy_the_client_is_the_one_the_proxy_saw(): void
    {
        // O NPM junta o IP verdadeiro ao fim do que o cliente mandou: conta o
        // ultimo que nao e um proxy, e nao o primeiro.
        $this->routeThatReportsTheRequest();

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', ['X-Forwarded-For' => '1.2.3.4, 10.0.0.9, 198.51.100.7', 'X-Forwarded-Proto' => 'https'])
            ->assertJsonPath('ip', '198.51.100.7')
            ->assertJsonPath('secure', true);
    }

    public function test_behind_cloudflare_the_client_is_the_one_cloudflare_saw(): void
    {
        // Pen testing de 2026-12-09: o dominio passou a ir pela Cloudflare
        // antes do NPM. O NPM junta ao cabecalho o IP do servidor da
        // Cloudflare que lhe falou, e todos os clientes que entravam pelo
        // mesmo servidor partilhavam o mesmo ip() — e os limites por IP (as
        // compras por pagar, newsletter, login) eram de todos.
        $this->routeThatReportsTheRequest();

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', [
                'X-Forwarded-For' => '198.51.100.7, 162.158.90.12',
                'CF-Connecting-IP' => '198.51.100.7',
                'X-Forwarded-Proto' => 'https',
            ])
            ->assertJsonPath('ip', '198.51.100.7')
            ->assertJsonPath('secure', true);

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', ['X-Forwarded-For' => '2001:db8::7, 2a06:98c1::1', 'CF-Connecting-IP' => '2001:db8::7'])
            ->assertJsonPath('ip', '2001:db8::7');
    }

    public function test_behind_cloudflare_what_the_client_writes_in_the_header_does_not_count(): void
    {
        // A Cloudflare reescreve o CF-Connecting-IP: o que o cliente pos no
        // X-Forwarded-For fica de fora.
        $this->routeThatReportsTheRequest();

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', ['X-Forwarded-For' => '1.2.3.4, 198.51.100.7, 104.23.0.9', 'CF-Connecting-IP' => '198.51.100.7'])
            ->assertJsonPath('ip', '198.51.100.7');
    }

    public function test_a_cloudflare_worker_cannot_choose_its_own_ip(): void
    {
        // Revisao da primeira correcao: confiar nas gamas da Cloudflare como
        // proxies deixava um Worker (que sai dessas gamas) escrever o IP que
        // quisesse no X-Forwarded-For — o Symfony tira da cadeia todos os IPs
        // de confianca. Agora o Worker fica com o IP do proprio Worker.
        $this->routeThatReportsTheRequest();

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', [
                'X-Forwarded-For' => '203.0.113.99, 2a06:98c0:3600::103, 162.158.90.12',
                'CF-Connecting-IP' => '2a06:98c0:3600::103',
            ])
            ->assertJsonPath('ip', '2a06:98c0:3600::103');
    }

    public function test_cf_connecting_ip_counts_only_when_cloudflare_really_was_the_last_hop(): void
    {
        // Quem fala com o servidor sem passar pela Cloudflare escreve o
        // cabecalho que quiser: o ultimo salto (escrito pelo NPM) e o IP dele.
        $this->routeThatReportsTheRequest();

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', ['X-Forwarded-For' => '203.0.113.50', 'CF-Connecting-IP' => '1.2.3.4'])
            ->assertJsonPath('ip', '203.0.113.50');

        // E so quando o pedido vem de um dos nossos proxies.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.60'])
            ->get('_test/proxy', ['X-Forwarded-For' => '162.158.90.12', 'CF-Connecting-IP' => '1.2.3.4'])
            ->assertJsonPath('ip', '203.0.113.60');

        // Lixo no cabecalho nao passa por IP.
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', ['X-Forwarded-For' => '198.51.100.7, 162.158.90.12', 'CF-Connecting-IP' => 'nao-e-um-ip'])
            ->assertJsonPath('ip', '162.158.90.12');
    }

    public function test_o_pedido_so_fica_marcado_como_cloudflare_quando_as_duas_pontas_se_confirmam(): void
    {
        // O pais (CF-IPCountry) so e de confianca vindo da Cloudflare: quem
        // fala com o servidor sem passar por ela escreve o que quiser.
        Route::get('_test/trusted', fn (Request $request) => [
            'trusted' => $request->attributes->get(CloudflareClientIp::TRUSTED, false),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/trusted', ['X-Forwarded-For' => '198.51.100.7, 162.158.90.12', 'CF-Connecting-IP' => '198.51.100.7'])
            ->assertJsonPath('trusted', true);

        // Ultimo salto que nao e da Cloudflare.
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/trusted', ['X-Forwarded-For' => '203.0.113.50', 'CF-Connecting-IP' => '1.2.3.4'])
            ->assertJsonPath('trusted', false);

        // Pedido que nao vem de um dos nossos proxies.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.60'])
            ->get('_test/trusted', ['X-Forwarded-For' => '162.158.90.12', 'CF-Connecting-IP' => '1.2.3.4'])
            ->assertJsonPath('trusted', false);

        // Sem cabecalhos nenhuns.
        $this->get('_test/trusted')->assertJsonPath('trusted', false);

        // Interruptor da Cloudflare desligado.
        config(['trustedproxy.cloudflare' => false]);
        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/trusted', ['X-Forwarded-For' => '198.51.100.7, 162.158.90.12', 'CF-Connecting-IP' => '198.51.100.7'])
            ->assertJsonPath('trusted', false);
    }

    public function test_the_cloudflare_ranges_are_never_trusted_proxies(): void
    {
        $this->assertStringNotContainsString('162.158.0.0/15', (string) config('trustedproxy.proxies'));
    }

    public function test_cloudflare_can_be_switched_off(): void
    {
        config(['trustedproxy.cloudflare' => false]);
        $this->routeThatReportsTheRequest();

        $this->withServerVariables(['REMOTE_ADDR' => '172.18.0.3'])
            ->get('_test/proxy', ['X-Forwarded-For' => '198.51.100.7, 162.158.90.12', 'CF-Connecting-IP' => '198.51.100.7'])
            ->assertJsonPath('ip', '162.158.90.12');
    }

    public function test_the_default_never_trusts_every_address(): void
    {
        $proxies = (string) config('trustedproxy.proxies');

        $this->assertNotSame('*', $proxies);
        $this->assertStringNotContainsString('0.0.0.0/0', $proxies);
    }

    public function test_the_trusted_proxies_can_be_narrowed_to_the_proxy_network(): void
    {
        // Revisao de seguranca de 2026-11-27: o container esta em redes
        // Docker partilhadas com outros projetos; com '*' qualquer vizinho
        // forjava o IP do cliente (e os limites de pedidos por IP).
        // TRUSTED_PROXIES no .env restringe-os a rede do NPM.
        $this->routeThatReportsTheRequest();
        config(['trustedproxy.proxies' => '10.9.8.0/24']);

        $this->get('_test/proxy', ['X-Forwarded-For' => '203.0.113.7', 'X-Forwarded-Proto' => 'https'])
            ->assertOk()
            ->assertJsonPath('ip', '127.0.0.1')
            ->assertJsonPath('secure', false);
    }

    public function test_the_hosts_are_limited_to_the_app_url_and_the_container_itself(): void
    {
        // O Host forjado (um "default site" do proxy que caia nesta app)
        // deixa de chegar aos links. localhost fica: e por ele que o health
        // check do Jenkins e do Docker bate no /up.
        config(['app.url' => 'https://12studio.pt', 'security.trusted_hosts' => 'loja.exemplo.pt']);

        $patterns = app(TrustHosts::class)->hosts();
        $trusted = fn (string $host): bool => collect($patterns)->contains(fn (string $pattern): bool => (bool) preg_match('{'.$pattern.'}i', $host));

        $this->assertTrue($trusted('12studio.pt'));
        $this->assertTrue($trusted('www.12studio.pt'));
        $this->assertTrue($trusted('loja.exemplo.pt'));
        $this->assertTrue($trusted('localhost'));
        $this->assertFalse($trusted('evil.example'));
        $this->assertFalse($trusted('12studio.pt.evil.example'));
        $this->assertFalse($trusted('evil12studio.pt'));
    }

    public function test_without_trusted_hosts_every_host_still_gets_in(): void
    {
        // O deploy de 2026-11-27: o APP_URL de producao nao era o dominio, e
        // a lista (localhost + o host do APP_URL) recusava o proprio site com
        // 400 — montra, backoffice, MCP e webhooks do Stripe. A verificacao
        // so liga com o TRUSTED_HOSTS escrito: lista vazia, o Symfony aceita
        // qualquer Host, como antes.
        config(['app.url' => 'http://localhost', 'security.trusted_hosts' => '']);

        $this->assertSame([], array_values(array_filter(app(TrustHosts::class)->hosts())));
    }

    public function test_the_app_url_alone_does_not_switch_the_check_on(): void
    {
        config(['app.url' => 'https://12studio.pt', 'security.trusted_hosts' => ' ']);

        $this->assertSame([], array_values(array_filter(app(TrustHosts::class)->hosts())));
    }

    public function test_a_plain_http_request_stays_insecure(): void
    {
        $this->routeThatReportsTheRequest();

        // A outra metade da guarda: confiar no proxy nao pode ser o mesmo que
        // dar tudo por seguro. Sem cabecalho encaminhado, http e http.
        $this->get('_test/proxy')
            ->assertOk()
            ->assertJsonPath('secure', false);
    }

    public function test_the_gate_cookie_is_secure_behind_the_proxy(): void
    {
        // A consequencia concreta que motivou tudo isto: o LoginGateController
        // passa $request->isSecure() ao cookie, e ate aqui recebia sempre
        // false em producao.
        config(['access.login_secret' => 'segredo-de-teste']);

        $response = $this->get('/acesso/segredo-de-teste', ['X-Forwarded-Proto' => 'https']);

        $cookie = collect($response->headers->getCookies())
            ->firstWhere(fn ($cookie) => $cookie->getName() === EnsureLoginGate::COOKIE);

        $this->assertNotNull($cookie, 'O cadeado nao gravou cookie nenhum.');
        $this->assertTrue($cookie->isSecure(), 'O cookie do cadeado saiu sem a flag Secure.');
        $this->assertTrue($cookie->isHttpOnly());
    }
}
