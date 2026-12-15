<?php

namespace App\Marketing;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

/**
 * De onde chegou quem comprou na montra: os parametros `utm_*` do link (os
 * anuncios da Meta, a bio e as stories do Instagram, a Etsy) e o site de onde
 * veio (`Referer`, so o dominio). Serve para saber que publicidade traz
 * vendas, nao para seguir pessoas.
 *
 * Sem cookie novo e sem terceiros: vive na sessao que a loja ja tem (o
 * cookie essencial), passa para o checkout no "Pagar" e dai para a
 * encomenda. Nao guarda o `fbclid` nem o `gclid`: sao identificadores de
 * quem clicou, e so com consentimento de marketing (o Pixel, mais tarde).
 *
 * Ultimo toque: um link novo com UTMs troca a origem; uma visita sem UTMs
 * so grava o site de onde veio quando ainda nao ha origem nenhuma. Sai da
 * encomenda aos RETENTION_MONTHS (`orders:forget-campaign-origin`) e com o
 * pedido de apagamento (ContactPrivacy).
 */
final class CampaignOrigin
{
    public const SESSION_KEY = 'campaign_origin';

    /** Os `utm_*` que se guardam, sem o prefixo. */
    public const FIELDS = ['source', 'medium', 'campaign', 'term', 'content'];

    /** As colunas da encomenda, pela ordem de FIELDS, mais o dominio. */
    public const COLUMNS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'referrer_host'];

    /** O tamanho das colunas. */
    public const MAX_LENGTH = 100;

    /** Uma origem mais velha do que isto ja nao explica a compra. */
    public const MAX_AGE_DAYS = 30;

    /**
     * Sites que devolvem o cliente a loja a meio de uma visita (o pagamento,
     * o login do Google): nao sao de onde ele veio.
     */
    private const IGNORED_REFERRERS = ['stripe.com', 'accounts.google.com'];

    /** Quanto tempo a origem fica na encomenda (a politica de privacidade promete-o). */
    public const RETENTION_MONTHS = 24;

    /**
     * Le o pedido e, se trouxer origem, guarda-a na sessao. So nos GET da
     * montra; nunca estraga a pagina.
     */
    public static function capture(Request $request): void
    {
        if (! $request->isMethod('GET') || ! $request->hasSession()) {
            return;
        }

        $utm = [];

        foreach (self::FIELDS as $field) {
            $value = self::clean($request->query('utm_'.$field));

            if ($value !== null) {
                $utm[$field] = $value;
            }
        }

        $referrer = self::referrerHost($request);
        $session = $request->session();

        // Sem UTMs, o dominio de onde veio so conta se for a primeira pista:
        // nao apaga a campanha de um anuncio clicado antes.
        if ($utm === [] && ($referrer === null || self::fromSession($request) !== null)) {
            return;
        }

        $origin = ['referrer' => $referrer, 'at' => now()->toIso8601String()];

        foreach (self::FIELDS as $field) {
            $origin[$field] = $utm[$field] ?? null;
        }

        $session->put(self::SESSION_KEY, $origin);
    }

    /**
     * A origem guardada nesta sessao, ja validada; null sem nenhuma ou quando
     * e mais velha do que MAX_AGE_DAYS.
     *
     * @return array{source: string|null, medium: string|null, campaign: string|null, term: string|null, content: string|null, referrer: string|null, at: string}|null
     */
    public static function fromSession(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        return self::normalize($request->session()->get(self::SESSION_KEY));
    }

    /**
     * As colunas da encomenda a partir do que o checkout guardou. Tudo null
     * quando nao ha origem (ou nao e valida).
     *
     * @return array{utm_source: string|null, utm_medium: string|null, utm_campaign: string|null, utm_term: string|null, utm_content: string|null, referrer_host: string|null}
     */
    public static function orderColumns(mixed $stored): array
    {
        $origin = self::normalize($stored, checkAge: false);

        return [
            'utm_source' => $origin['source'] ?? null,
            'utm_medium' => $origin['medium'] ?? null,
            'utm_campaign' => $origin['campaign'] ?? null,
            'utm_term' => $origin['term'] ?? null,
            'utm_content' => $origin['content'] ?? null,
            'referrer_host' => $origin['referrer'] ?? null,
        ];
    }

    /**
     * Para a ficha da encomenda: null quando a encomenda nao tem origem.
     *
     * @param  array<string, mixed>  $attributes  Os atributos da encomenda.
     * @return array{source: string|null, medium: string|null, campaign: string|null, term: string|null, content: string|null, referrer: string|null}|null
     */
    public static function present(array $attributes): ?array
    {
        $values = [
            'source' => $attributes['utm_source'] ?? null,
            'medium' => $attributes['utm_medium'] ?? null,
            'campaign' => $attributes['utm_campaign'] ?? null,
            'term' => $attributes['utm_term'] ?? null,
            'content' => $attributes['utm_content'] ?? null,
            'referrer' => $attributes['referrer_host'] ?? null,
        ];

        return array_filter($values, fn (mixed $value): bool => $value !== null) === [] ? null : $values;
    }

    /**
     * @return array{source: string|null, medium: string|null, campaign: string|null, term: string|null, content: string|null, referrer: string|null, at: string}|null
     */
    private static function normalize(mixed $stored, bool $checkAge = true): ?array
    {
        if (! is_array($stored) || ! is_string($stored['at'] ?? null)) {
            return null;
        }

        try {
            $at = CarbonImmutable::parse($stored['at']);
        } catch (Throwable) {
            return null;
        }

        if ($checkAge && $at->lessThan(now()->subDays(self::MAX_AGE_DAYS))) {
            return null;
        }

        $origin = ['referrer' => self::cleanHost($stored['referrer'] ?? null), 'at' => $at->toIso8601String()];

        foreach (self::FIELDS as $field) {
            $origin[$field] = self::clean($stored[$field] ?? null);
        }

        if ($origin['referrer'] === null && array_filter(array_intersect_key($origin, array_flip(self::FIELDS))) === []) {
            return null;
        }

        return $origin;
    }

    /** Texto livre de um link: sem caracteres de controlo, aparado e cortado. */
    private static function clean(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = preg_replace('/[\p{C}]+/u', '', $value);

        if (! is_string($value)) {
            return null;
        }

        $value = trim(mb_substr(trim($value), 0, self::MAX_LENGTH));

        return $value === '' ? null : $value;
    }

    /** O dominio do `Referer`, quando e de outro site. */
    private static function referrerHost(Request $request): ?string
    {
        $referer = $request->headers->get('referer');

        if (! is_string($referer) || $referer === '') {
            return null;
        }

        $host = self::cleanHost(parse_url($referer, PHP_URL_HOST));

        if ($host === null || $host === self::cleanHost($request->getHost())) {
            return null;
        }

        foreach (self::IGNORED_REFERRERS as $ignored) {
            if ($host === $ignored || str_ends_with($host, '.'.$ignored)) {
                return null;
            }
        }

        return $host;
    }

    private static function cleanHost(mixed $host): ?string
    {
        if (! is_string($host)) {
            return null;
        }

        $host = strtolower(trim($host));
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        if ($host === '' || strlen($host) > self::MAX_LENGTH || preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return null;
        }

        return $host;
    }
}
