<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Page;
use App\Models\Product;
use App\Services\StoreSettings;
use App\Support\LocalizedUrl;
use DateTimeInterface;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * O sitemap da montra, o que se submete no Google Search Console: paginas
 * publicadas, catalogo, categorias visiveis, produtos a venda e landings no
 * ar — cada endereco em todos os idiomas ligados, com as alternates de cada
 * um (e o x-default, como no <head>). Uma hora em cache.
 *
 * Com a montra fechada lista so a pagina inicial, que e a unica publica (a
 * "em breve", em cada idioma): assim o Search Console pode ficar ligado antes
 * do lancamento, e no dia em que a montra abre o resto aparece sozinho.
 */
class SitemapController extends Controller
{
    public const CACHE_KEY = 'store.sitemap';

    public function __invoke(StoreSettings $store): Response
    {
        $open = $store->isOpen();
        $locales = $store->locales();

        // A chave leva o que muda o XML sem passar pela base de dados: abrir
        // ou fechar a montra e ligar idiomas aparecem logo, e um pedido por
        // outro host (www, um IP) nao deixa os seus enderecos na cache dos
        // outros durante uma hora.
        $key = self::CACHE_KEY.':'.md5(implode('|', [$open ? 'open' : 'closed', implode(',', $locales), url('/')]));

        $xml = Cache::remember($key, 3600, fn (): string => $this->build($locales, $open));

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    /**
     * @param  array<int, string>  $locales
     */
    private function build(array $locales, bool $open): string
    {
        $entries = $open ? $this->storeEntries() : [['/', null]];
        $default = (string) config('locales.default');

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n";

        foreach (collect($entries)->unique(fn (array $entry): string => (string) $entry[0]) as [$path, $updated]) {
            $alternates = '';
            foreach ($locales as $code) {
                $alternates .= $this->alternate((string) config("locales.available.$code.hreflang", $code), $path, $code);
            }
            $alternates .= $this->alternate('x-default', $path, $default);

            // As datas da app sao CarbonImmutable (Date::use no
            // AppServiceProvider): a interface apanha-as a todas.
            $lastmod = $updated instanceof DateTimeInterface
                ? '<lastmod>'.$updated->format(DateTimeInterface::ATOM).'</lastmod>'
                : '';

            foreach ($locales as $code) {
                $xml .= '<url><loc>'.e(url(LocalizedUrl::path($path, $code))).'</loc>'.$lastmod.$alternates."</url>\n";
            }
        }

        return $xml.'</urlset>'."\n";
    }

    /**
     * O que a montra aberta mostra a quem visita.
     *
     * @return array<int, array{0: string, 1: DateTimeInterface|null}>
     */
    private function storeEntries(): array
    {
        $entries = [];

        foreach (Page::query()->where('status', 'published')->get() as $page) {
            if ($page->isLive() && $page->path() !== null) {
                $entries[] = [$page->path(), $page->updated_at];
            }
        }

        $entries[] = ['/produtos', null];

        foreach (Category::query()->where('status', 'visible')->get(['slug', 'updated_at']) as $category) {
            $entries[] = ['/categoria/'.$category->slug, $category->updated_at];
        }

        foreach (Product::query()->visibleInStore()->get(['slug', 'updated_at']) as $product) {
            $entries[] = ['/produtos/'.$product->slug, $product->updated_at];
        }

        return $entries;
    }

    private function alternate(string $hreflang, string $path, string $locale): string
    {
        return sprintf(
            '<xhtml:link rel="alternate" hreflang="%s" href="%s"/>',
            e($hreflang),
            e(url(LocalizedUrl::path($path, $locale))),
        );
    }
}
