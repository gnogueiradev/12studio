<?php

namespace App\Email\Locale;

use App\Services\StoreSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * Os links assinados dos emails (sair da newsletter, preferencias, recusar
 * as ofertas): sem prazo, assinados sobre o caminho, com o host do APP_URL e
 * nunca o do pedido.
 *
 * - `make()`: na lingua do email, se a loja a tiver ligada e nao for a de
 *   omissao, a rota `i18n.*` (`/en/newsletter/sair/...`), assinada com o
 *   prefixo; senao, a rota sem idioma. Desligar uma lingua depois de o email
 *   sair nao parte o link: essas rotas caem na lingua de omissao
 *   (`SetStoreLocale::FALLS_BACK`).
 * - `withoutPrefix()`: o mesmo link sem prefixo, para o `List-Unsubscribe`
 *   (e o POST de um clique do RFC 8058), que nunca depende da lingua.
 */
final class SignedMailUrl
{
    /**
     * Os caminhos de saida que o `List-Unsubscribe` leva, com a rota sem
     * idioma e o nome do parametro.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const UNSUBSCRIBE_PATHS = [
        'newsletter/sair' => ['store.newsletter.unsubscribe', 'subscription'],
        'ofertas/sair' => ['store.offers.unsubscribe', 'user'],
        'lembretes/sair' => ['store.reminders.unsubscribe', 'run'],
    ];

    /**
     * @param  array<string, int|string>  $parameters
     */
    public static function make(string $route, array $parameters, ?string $locale = null): string
    {
        $prefixed = self::prefixed($locale);

        return self::base().URL::signedRoute(
            $prefixed ? "i18n.{$route}" : $route,
            $prefixed ? ['locale' => $locale, ...$parameters] : $parameters,
            absolute: false,
        );
    }

    /**
     * Um link de saida com prefixo (`/en/newsletter/sair/7?signature=...`),
     * de assinatura valida, volta a sair sem ele, assinado de novo. Qualquer
     * outro (sem prefixo, outro caminho, outro host, a assinatura errada)
     * fica como esta.
     */
    public static function withoutPrefix(string $url): string
    {
        $base = self::base();

        if (! str_starts_with($url, $base.'/')) {
            return $url;
        }

        $relative = substr($url, strlen($base));
        $path = (string) parse_url($relative, PHP_URL_PATH);

        foreach (self::UNSUBSCRIBE_PATHS as $segment => [$route, $parameter]) {
            if (preg_match('#^/([^/]+)/'.preg_quote($segment, '#').'/(\d+)$#', $path, $match) !== 1
                || ! MailLocale::isKnown($match[1])
                || MailLocale::isDefault($match[1])
                || ! URL::hasValidRelativeSignature(Request::create($relative))) {
                continue;
            }

            return self::make($route, [$parameter => (int) $match[2]]);
        }

        return $url;
    }

    private static function prefixed(?string $locale): bool
    {
        return $locale !== null
            && MailLocale::isKnown($locale)
            && ! MailLocale::isDefault($locale)
            && app(StoreSettings::class)->hasLocale($locale);
    }

    private static function base(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
