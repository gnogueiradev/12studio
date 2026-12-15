<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;

/**
 * Atras da Cloudflare, o IP do cliente e o que a Cloudflare viu.
 *
 * O caminho em producao e cliente -> Cloudflare -> NPM -> app. O NPM junta ao
 * X-Forwarded-For o IP de quem lhe falou (um servidor da Cloudflare), e o
 * TrustProxies so confia no NPM: sem isto, o ip() de toda a gente era o do
 * servidor da Cloudflare (pen testing de 2026-12-09).
 *
 * So se mexe quando as duas pontas se confirmam: o pedido chega de um dos
 * nossos proxies (o NPM, que escreveu o ultimo IP do cabecalho) e esse ultimo
 * IP e da Cloudflare. Ai o CF-Connecting-IP e de confianca: a Cloudflare
 * reescreve-o sempre, e um cliente nao o escolhe. Quem fale com o servidor
 * sem passar pela Cloudflare fica com o IP de sempre, e um Cloudflare Worker
 * fica com o IP do Worker — nunca com o que escreveu no X-Forwarded-For.
 *
 * Corre antes do TrustProxies (prepend no bootstrap/app.php), que depois le
 * o cabecalho ja so com o cliente.
 */
class CloudflareClientIp
{
    /** Atributo do pedido: o pedido veio mesmo pela Cloudflare. */
    public const TRUSTED = 'cloudflare.trusted';

    public function handle(Request $request, Closure $next): Response
    {
        if (config('trustedproxy.cloudflare') === true) {
            $this->useCloudflareClient($request);
        }

        return $next($request);
    }

    private function useCloudflareClient(Request $request): void
    {
        $connecting = trim((string) $request->headers->get('CF-Connecting-IP', ''));
        $forwarded = (string) $request->headers->get('X-Forwarded-For', '');

        if ($forwarded === '' || filter_var($connecting, FILTER_VALIDATE_IP) === false) {
            return;
        }

        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) config('trustedproxy.proxies')))));
        $remote = (string) $request->server->get('REMOTE_ADDR', '');

        if (! in_array('*', $proxies, true) && ! IpUtils::checkIp($remote, $proxies)) {
            return;
        }

        $hops = array_map('trim', explode(',', $forwarded));
        $peer = (string) end($hops);

        /** @var array<int, string> $cloudflare */
        $cloudflare = (array) config('trustedproxy.cloudflare_ranges');

        if (filter_var($peer, FILTER_VALIDATE_IP) === false || ! IpUtils::checkIp($peer, $cloudflare)) {
            return;
        }

        $request->headers->set('X-Forwarded-For', $connecting);

        // Marca de que as duas pontas se confirmaram: so assim os cabecalhos
        // da Cloudflare (CF-IPCountry) valem como verdade.
        $request->attributes->set(self::TRUSTED, true);
    }
}
