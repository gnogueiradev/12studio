<?php

namespace App\Http\Middleware;

use App\Marketing\MetaPixel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cabecalhos de seguranca das respostas que passam pelo PHP.
 *
 * Vivem aqui e nao na configuracao do Nginx Proxy Manager de proposito: assim
 * viajam dentro da imagem, sao guardados por testes, e o rollback do Jenkins
 * reverte-os junto com o codigo a que pertencem. O redirect http -> https dos
 * pedidos ao PHP esta no ForceHttps; o NPM continua a ter de fazer o dos
 * ficheiros estaticos (e o HSTS deles), que nunca chegam ao PHP.
 */
class SecurityHeaders
{
    /**
     * Politica de conteudo. Cada folga esta aqui por uma razao concreta:
     *
     *   style-src 'unsafe-inline' — os primitivos do Radix posicionam-se com
     *     atributos style= inline, e nao ha forma de os evitar sem reescrever a
     *     UI. E a folga de menor risco: um atacante que consiga injetar CSS nao
     *     consegue executar codigo.
     *   img-src blob: — as pre-visualizacoes de upload da galeria de produto
     *     usam URL.createObjectURL.
     *   img-src data: e font-src data: — icones e fontes embutidos pelo Vite.
     *   img-src i.etsystatic.com — as miniaturas dos anuncios em Etsy ->
     *     Anuncios vem do CDN de imagens da Etsy. So esse host, e so imagens.
     *
     * O script-src NAO leva 'unsafe-inline' — seria abdicar da unica coisa
     * para que o CSP aqui serve. O unico script inline da app vai autorizado
     * por hash (ver a constante abaixo).
     */
    private const CONTENT_SECURITY_POLICY = [
        "default-src 'self'",
        "base-uri 'self'",
        "object-src 'none'",
        "frame-ancestors 'none'",
        "form-action 'self'",
        "img-src 'self' data: blob: https://i.etsystatic.com",
        "font-src 'self' data:",
        "style-src 'self' 'unsafe-inline'",
        "script-src 'self' '".self::THEME_SCRIPT_HASH."'",
        "connect-src 'self'",
    ];

    /**
     * O unico script inline da app: o que aplica o tema escuro antes do
     * primeiro pixel, no app.blade.php. Um hash e uma promessa sobre bytes
     * exatos — vale para aquele script e para mais nenhum, ao contrario do
     * 'unsafe-inline', que valeria tambem para um que alguem injetasse.
     *
     * Foi medido, nao adivinhado, e o app.blade.php foi mudado para o tornar
     * possivel: o tema chega ao script por um atributo do <html> em vez de ser
     * interpolado no corpo dele, senao o hash mudava com o cookie e era preciso
     * um por tema.
     *
     * Se o script mudar, o tests/Feature/InlineScriptPolicyTest.php falha com o
     * hash novo na mensagem de erro — e ele que torna isto seguro de manter.
     */
    private const THEME_SCRIPT_HASH = 'sha256-pf99VV58o/7L5eBHhk/Psn3QartrDgXPkddtm+kgaow=';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        // Redundante com o frame-ancestors do CSP, mas fica: os browsers
        // antigos e o travao CSP_REPORT_ONLY (que o poe a so registar)
        // continuam a ter isto contra o clickjacking
        // do backoffice.
        //
        // A excecao: a pre-visualizacao do construtor da montra vive num
        // iframe do proprio editor. So o mesmo site a pode emoldurar.
        $response->headers->set('X-Frame-Options', $this->isFramable($request) ? 'SAMEORIGIN' : 'DENY');
        // Um pedido seguinte ao mesmo host tambem pode registar o Referer.
        if (! $response->headers->has('Referrer-Policy')) {
            $privateLink = $request->routeIs('payment-link.*', 'password.reset', 'verification.verify', 'login-gate', 'admin.etsy.callback');
            $response->headers->set('Referrer-Policy', $privateLink ? 'no-referrer' : 'strict-origin-when-cross-origin');
        }
        // O payment=() sai daqui na Fase 3: o Stripe precisa da Payment Request
        // API para o Apple Pay / Google Pay.
        $response->headers->set(
            'Permissions-Policy',
            'camera=(), microphone=(), geolocation=(), payment=()',
        );

        if ($this->shouldSendStrictTransportSecurity($request)) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        if ($this->isHtml($response)) {
            $response->headers->set(
                // Vale desde a revisao de seguranca de 2026-11-27, depois de
                // uma passagem no browser sem violacoes. CSP_REPORT_ONLY=true
                // no .env volta a so registar, sem deploy.
                config('security.csp_report_only') ? 'Content-Security-Policy-Report-Only' : 'Content-Security-Policy',
                implode('; ', $this->policyFor($request)),
            );
        }

        return $response;
    }

    /**
     * A politica, com tres excecoes: a pre-visualizacao do editor de paginas
     * (pode ir num iframe do proprio site), o ecra de consentimento OAuth e o
     * link de pagamento (que acaba no Stripe Checkout).
     *
     * Ali o botao "Autorizar" faz POST e o servidor responde com um redirect
     * para o claude.ai — e o `form-action` aplica-se tambem aos redirects que
     * se seguem ao envio. Com `'self'` so, o browser bloqueava a volta ao
     * Claude (o CSP vale desde 2026-11-27). Os dominios vem
     * do config/mcp.php: sao os mesmos que o registo dinamico aceita.
     *
     * @return array<int, string>
     */
    private function policyFor(Request $request): array
    {
        if ($this->isFramable($request)) {
            return array_map(
                fn (string $directive): string => $directive === "frame-ancestors 'none'" ? "frame-ancestors 'self'" : $directive,
                $this->withVideoFrames(self::CONTENT_SECURITY_POLICY),
            );
        }

        if ($request->routeIs('home', 'store.*', 'i18n.*')) {
            return $this->withMetaPixel($this->withVideoFrames(self::CONTENT_SECURITY_POLICY));
        }

        if ($request->routeIs('payment-link.show')) {
            // O botao "Pagar" acaba num redirect para o Stripe Checkout.
            $domains = ['https://checkout.stripe.com'];
        } elseif ($request->routeIs('passport.authorizations.authorize')) {
            /** @var array<int, string> $domains */
            $domains = array_filter(
                (array) config('mcp.redirect_domains', []),
                fn (mixed $domain): bool => is_string($domain) && str_starts_with($domain, 'https://'),
            );
        } else {
            return self::CONTENT_SECURITY_POLICY;
        }

        return array_map(
            fn (string $directive): string => $directive === "form-action 'self'"
                ? trim("form-action 'self' ".implode(' ', array_map(fn (string $domain): string => rtrim($domain, '/'), $domains)))
                : $directive,
            self::CONTENT_SECURITY_POLICY,
        );
    }

    /**
     * Os elementos de video da montra sao iframes do YouTube (sem cookies) e
     * do Vimeo: so a montra e a pre-visualizacao os podem emoldurar.
     *
     * @param  array<int, string>  $policy
     * @return array<int, string>
     */
    private function withVideoFrames(array $policy): array
    {
        return [...$policy, "frame-src 'self' https://www.youtube-nocookie.com https://player.vimeo.com"];
    }

    /**
     * O Pixel da Meta, so na montra e so com o META_PIXEL_ID posto: o script
     * vem de connect.facebook.net (que tambem serve a configuracao do pixel)
     * e os eventos vao para www.facebook.com/tr, por imagem ou por fetch. O
     * script so carrega com a categoria `marketing` aceite
     * (resources/js/lib/meta-pixel.ts); o CSP so o deixa existir.
     *
     * @param  array<int, string>  $policy
     * @return array<int, string>
     */
    private function withMetaPixel(array $policy): array
    {
        if (! MetaPixel::enabled()) {
            return $policy;
        }

        return array_map(fn (string $directive): string => match (true) {
            str_starts_with($directive, 'script-src ') => $directive.' https://connect.facebook.net',
            str_starts_with($directive, 'img-src ') => $directive.' https://www.facebook.com',
            str_starts_with($directive, 'connect-src ') => $directive.' https://www.facebook.com https://connect.facebook.net',
            default => $directive,
        }, $policy);
    }

    /** As pre-visualizacoes do editor de paginas e da newsletter (so admin — ver as rotas). Os templates usam srcDoc: nao precisam. */
    private function isFramable(Request $request): bool
    {
        return $request->routeIs('admin.montra.preview', 'admin.newsletter.preview');
    }

    /**
     * As DUAS condicoes sao obrigatorias, e a segunda e a que interessa.
     *
     * Um HSTS enviado a partir de localhost fica gravado no browser para TODO o
     * localhost: os outros projetos da maquina passam a exigir HTTPS e so se
     * desfaz a mao, em chrome://net-internals/#hsts. Custa cinco minutos a cada
     * pessoa que corra a app em dev e nao ha aviso nenhum quando acontece.
     *
     * O isSecure() so responde a verdade por causa do trustProxies() do
     * bootstrap/app.php — sem ele o proxy termina o TLS e o PHP ve http.
     */
    private function shouldSendStrictTransportSecurity(Request $request): bool
    {
        return $request->isSecure() && app()->isProduction();
    }

    /**
     * O CSP so vai em respostas HTML.
     *
     * Nao e higiene: e orcamento. O bloco de cabecalhos tem de caber no buffer
     * com que o nginx le a resposta do php-fpm, e uma politica destas ocupa
     * perto de 300 bytes que nao fazem falta nenhuma num redirect do Inertia
     * nem numa resposta de asset. Ver tests/Feature/ResponseHeaderSizeTest.php.
     */
    private function isHtml(Response $response): bool
    {
        return str_contains((string) $response->headers->get('Content-Type'), 'text/html');
    }
}
