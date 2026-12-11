<?php

namespace App\Store;

use App\Services\BrandSettings;
use App\Services\StoreSettings;
use App\Services\ThemeSettings;
use App\Support\LocalizedUrl;
use Illuminate\Support\Str;

/**
 * As meta tags de uma pagina da montra: description, canonical, hreflang,
 * Open Graph e JSON-LD. Vao para o Blade (withViewData) e nao para o React:
 * assim estao no HTML mesmo que o SSR caia, e testam-se com PHPUnit.
 */
final class Seo
{
    /**
     * @param  string  $path  O caminho no idioma por omissao ("/produtos/vaso").
     * @param  array<int, array<string, mixed>>  $jsonLd
     * @param  bool  $localized  Se a pagina existe traduzida. Sem traducao (a
     *                           "em breve", so em portugues), o canonical de
     *                           todos os idiomas e o do idioma por omissao e
     *                           nao ha hreflang: anunciar como inglesa uma
     *                           pagina em portugues era conteudo duplicado.
     * @return array<string, mixed>
     */
    public static function make(
        string $path,
        string $title,
        ?string $description = null,
        ?string $image = null,
        string $type = 'website',
        array $jsonLd = [],
        bool $index = true,
        bool $localized = true,
    ): array {
        $locale = app()->getLocale();
        $default = (string) config('locales.default');
        $brand = app(BrandSettings::class)->name();

        // Sem descricao propria (o catalogo, uma pagina sem SEO preenchido),
        // a frase da marca: uma pagina sem meta description perde no Google.
        if ($description === null || trim(strip_tags($description)) === '') {
            $description = app(BrandSettings::class)->tagline();
        }

        $alternates = [];
        if ($localized) {
            foreach (app(StoreSettings::class)->locales() as $code) {
                $alternates[] = [
                    'hreflang' => (string) config("locales.available.$code.hreflang", $code),
                    'href' => url(LocalizedUrl::path($path, $code)),
                ];
            }
            $alternates[] = ['hreflang' => 'x-default', 'href' => url(LocalizedUrl::path($path, $default))];
        }

        // Sem imagem propria, o logotipo: um link partilhado sem imagem
        // nenhuma passa despercebido nas redes. Vai como cartao pequeno
        // (twitter:card summary), que um logotipo esticado a 1200x630 fica mal.
        $logo = $image === null ? app(ThemeSettings::class)->logoUrl() : null;

        return [
            'title' => $title === '' ? $brand : "{$title} - {$brand}",
            'description' => trim($description) === ''
                ? null
                : Str::limit(trim((string) preg_replace('/\s+/', ' ', strip_tags($description))), 160),
            'canonical' => url(LocalizedUrl::path($path, $localized ? $locale : $default)),
            'alternates' => $alternates,
            'image' => $image === null ? null : url($image),
            'fallbackImage' => $logo === null ? null : url($logo),
            'type' => $type,
            'siteName' => $brand,
            'ogLocale' => str_replace('-', '_', (string) config('locales.available.'.($localized ? $locale : $default).'.intl', $locale)),
            'jsonLd' => $jsonLd,
            'robots' => $index ? null : 'noindex',
        ];
    }

    /**
     * A loja como organizacao (pagina inicial): nome, logotipo, contactos e
     * redes. E daqui que o Google tira o logotipo e os perfis do painel da
     * marca. OnlineStore e o subtipo de Organization para lojas so online.
     *
     * @return array<string, mixed>
     */
    public static function organization(): array
    {
        $store = app(StoreSettings::class)->toForm();
        $social = array_values(array_filter($store['social']));
        $logo = app(ThemeSettings::class)->logoUrl();
        $tagline = trim(app(BrandSettings::class)->tagline());

        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'OnlineStore',
            '@id' => url('/').'#organization',
            'name' => app(BrandSettings::class)->name(),
            'url' => url('/'),
            'logo' => $logo === null ? null : url($logo),
            'description' => $tagline !== '' ? $tagline : null,
            'email' => $store['contact_email'] !== '' ? $store['contact_email'] : null,
            'telephone' => $store['phone'] !== '' ? $store['phone'] : null,
            'address' => $store['address'] !== '' ? $store['address'] : null,
            'sameAs' => $social !== [] ? $social : null,
        ]);
    }

    /**
     * O site (pagina inicial): e daqui que o Google tira o nome do site que
     * mostra por cima de cada resultado, em vez do dominio.
     *
     * @return array<string, mixed>
     */
    public static function website(): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'WebSite',
            '@id' => url('/').'#website',
            'name' => app(BrandSettings::class)->name(),
            'url' => url('/'),
            'inLanguage' => array_map(
                fn (string $code): string => (string) config("locales.available.$code.hreflang", $code),
                app(StoreSettings::class)->locales(),
            ),
            'publisher' => ['@id' => url('/').'#organization'],
        ];
    }

    /**
     * @param  array<int, array{label: string, href: string|null}>  $items
     * @return array<string, mixed>
     */
    public static function breadcrumb(array $items): array
    {
        return [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => array_map(fn (array $item, int $index): array => array_filter([
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $item['label'],
                'item' => $item['href'] === null ? null : url($item['href']),
            ]), $items, array_keys($items)),
        ];
    }
}
