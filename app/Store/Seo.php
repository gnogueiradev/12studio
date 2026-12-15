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
        // A frase escreve-se so em portugues, por isso noutro idioma vale a
        // descricao da loja nesse idioma: uma pagina francesa com a descricao
        // em portugues era das que o Google rastreia e nao indexa.
        if ($description === null || trim(strip_tags($description)) === '') {
            $tagline = $locale === $default ? trim(app(BrandSettings::class)->tagline()) : '';
            $description = $tagline !== '' ? $tagline : (string) trans('seo.home_description');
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
                : Str::limit(self::plainText($description), 160),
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
     * O HTML de uma descricao em texto corrido, para a meta description e o
     * JSON-LD. Cada bloco (titulo, paragrafo, item de lista, quebra de linha)
     * fica separado do seguinte por um espaco: o strip_tags sozinho colava
     * "Estojo com Flores" a "Protege os teus oculos". As etiquetas dentro da
     * frase (negrito, link) nao ganham espaco, que dava "palavra ,". As
     * entidades passam a caracteres: o Blade e o @json escapam-nas outra vez,
     * e "&amp;" saia "&amp;amp;".
     */
    public static function plainText(string $html): string
    {
        $spaced = (string) preg_replace('#<(?=/?(?:p|h[1-6]|li|ul|ol|div|blockquote|br|tr|td|th)\b)#i', ' <', $html);
        $text = html_entity_decode(strip_tags($spaced), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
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
