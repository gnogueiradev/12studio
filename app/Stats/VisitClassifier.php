<?php

namespace App\Stats;

use App\Http\Middleware\CloudflareClientIp;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Transforma o que o navegador conta de uma visita em valores curtos e
 * limitados (robo ou nao, aparelho, origem, pais, pagina) que servem de
 * chave dos contadores diarios. Sem estado e sem escrever nada.
 *
 * Tudo o que sai daqui tem de ter cardinalidade controlada: o caminho tem
 * no maximo 120 caracteres, a origem uns 45, o pais 2 letras (ou XX).
 */
final class VisitClassifier
{
    private const BOT_PATTERN = '/bot|crawl|spider|slurp|headless|lighthouse|preview|facebookexternalhit|curl|wget|python|monitor/i';

    private const PATH_MAX = 120;

    private const UTM_MAX = 40;

    /** Webmails conhecidos: nao sao "google" nem "outlook", sao email. */
    private const WEBMAIL_HOSTS = [
        'mail.google.com',
        'outlook.live.com',
        'outlook.office.com',
        'outlook.office365.com',
        'mail.yahoo.com',
        'mail.sapo.pt',
    ];

    /** Dominio registavel -> nome da origem. */
    private const SOURCE_DOMAINS = [
        'bing.com' => 'bing',
        'duckduckgo.com' => 'duckduckgo',
        'instagram.com' => 'instagram',
        'facebook.com' => 'facebook',
        'fb.com' => 'facebook',
        'etsy.com' => 'etsy',
        'pinterest.com' => 'pinterest',
        'pin.it' => 'pinterest',
        'tiktok.com' => 'tiktok',
    ];

    public function isBot(?string $userAgent): bool
    {
        $userAgent = trim((string) $userAgent);

        return $userAgent === '' || preg_match(self::BOT_PATTERN, $userAgent) === 1;
    }

    /**
     * @return 'mobile'|'tablet'|'desktop'
     */
    public function device(?string $userAgent): string
    {
        $userAgent = strtolower((string) $userAgent);

        if (str_contains($userAgent, 'ipad') || str_contains($userAgent, 'tablet')) {
            return 'tablet';
        }

        // Android sem "Mobile" no user-agent e tablet.
        if (str_contains($userAgent, 'android')) {
            return str_contains($userAgent, 'mobile') ? 'mobile' : 'tablet';
        }

        if (str_contains($userAgent, 'mobi') || str_contains($userAgent, 'iphone') || str_contains($userAgent, 'ipod')) {
            return 'mobile';
        }

        return 'desktop';
    }

    public function source(?string $referrer, ?string $utmSource, string $ownHost): string
    {
        $utm = Str::limit(Str::slug((string) $utmSource), self::UTM_MAX, '');

        if ($utm !== '') {
            return 'utm:'.$utm;
        }

        $referrer = trim((string) $referrer);

        if ($referrer === '') {
            return 'direct';
        }

        $host = parse_url($referrer, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            return 'other';
        }

        $host = $this->bareHost($host);
        $own = $this->bareHost($ownHost);

        if ($own !== '' && $this->isOrUnder($host, $own)) {
            return 'direct';
        }

        foreach (self::WEBMAIL_HOSTS as $webmail) {
            if ($host === $webmail) {
                return 'email';
            }
        }

        // google.com, google.pt, google.co.uk...
        if (preg_match('/(^|\.)google\.[a-z]{2,3}(\.[a-z]{2})?$/', $host) === 1) {
            return 'google';
        }

        foreach (self::SOURCE_DOMAINS as $domain => $name) {
            if ($this->isOrUnder($host, $domain)) {
                return $name;
            }
        }

        // pinterest.pt, pinterest.fr...
        if (preg_match('/(^|\.)pinterest\.[a-z]{2,3}$/', $host) === 1) {
            return 'pinterest';
        }

        return 'other';
    }

    /**
     * O pais so e de confianca vindo da Cloudflare: sem o pedido marcado
     * como tal, qualquer um escrevia o que quisesse no cabecalho.
     */
    public function country(Request $request): string
    {
        if ($request->attributes->get(CloudflareClientIp::TRUSTED) !== true) {
            return 'XX';
        }

        $country = strtoupper(trim((string) $request->headers->get('CF-IPCountry', '')));

        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : 'XX';
    }

    /**
     * @return array{path: string, kind: string}
     */
    public function page(string $path): array
    {
        // Sem query nem fragmento.
        $path = substr($path, 0, strcspn($path, '?#'));
        $segments = array_values(array_filter(explode('/', strtolower($path)), fn (string $segment): bool => $segment !== ''));

        if ($segments !== [] && in_array($segments[0], $this->localePrefixes(), true)) {
            array_shift($segments);
        }

        $normalized = '/'.implode('/', $segments);

        return [
            'path' => mb_substr($normalized, 0, self::PATH_MAX),
            'kind' => $this->kind($segments),
        ];
    }

    /**
     * @param  array<int, string>  $segments
     */
    private function kind(array $segments): string
    {
        return match ($segments[0] ?? '') {
            '' => 'home',
            'produtos' => count($segments) > 1 ? 'product' : 'catalog',
            'categoria' => 'category',
            'carrinho' => 'cart',
            'finalizar' => 'checkout',
            'conta', 'entrar', 'criar-conta' => 'account',
            default => 'other',
        };
    }

    /**
     * Os idiomas com prefixo: todos os da config menos o por omissao, que
     * vive na raiz.
     *
     * @return array<int, string>
     */
    private function localePrefixes(): array
    {
        $default = (string) config('locales.default');

        return array_values(array_filter(
            array_map('strval', array_keys((array) config('locales.available'))),
            fn (string $code): bool => $code !== $default,
        ));
    }

    private function bareHost(string $host): string
    {
        $host = strtolower(trim($host));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    private function isOrUnder(string $host, string $domain): bool
    {
        return $host === $domain || str_ends_with($host, '.'.$domain);
    }
}
