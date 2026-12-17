<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Product;
use App\PageBuilder\Pages;
use App\Services\BrandSettings;
use App\Store\CatalogQuery;
use App\Store\ProductCard;
use App\Store\Seo;
use App\Store\StorePage;
use App\Support\LocalizedUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O catalogo (/produtos) e as categorias (/categoria/{slug}): o mesmo template
 * de blocos, com os produtos filtrados como prop de topo `products` — e assim
 * que o "carregar mais" do Inertia junta as paginas seguintes.
 */
class CatalogController extends Controller
{
    public function __construct(
        private Pages $pages,
        private StorePage $store,
    ) {}

    public function index(Request $request): Response
    {
        return $this->render($request, null);
    }

    public function category(Request $request, string $slug): Response
    {
        // Visivel ou escondida (so por link direto); arquivada nao existe.
        $category = Category::query()
            ->where('slug', $slug)
            ->whereIn('status', ['visible', 'hidden'])
            ->with(Category::withTranslations())
            ->firstOrFail();

        return $this->render($request, $category);
    }

    private function render(Request $request, ?Category $category): Response
    {
        $catalog = CatalogQuery::fromRequest($request, $category);
        $locale = app()->getLocale();
        $page = $this->pages->system('catalog');

        $paginator = $catalog->query()
            ->paginate(CatalogQuery::PER_PAGE)
            ->withQueryString()
            ->through(fn (Product $product): array => ProductCard::make($product, $locale));

        $path = $category === null ? '/produtos' : '/categoria/'.$category->slug;
        $title = $category?->translated('name', $locale) ?? (string) (((array) $page->seo)[$locale]['title'] ?? trans('store.nav.catalog'));

        // Sem descricao propria, uma frase sobre o que ha nesta listagem, e
        // nao a da marca: era a mesma em todas as categorias.
        $description = $category === null
            ? (((array) $page->seo)[$locale]['description'] ?? null)
            : $category->translation('description', $locale);
        if ($description === null || trim(strip_tags($description)) === '') {
            $brand = app(BrandSettings::class)->name();
            $description = $category === null
                ? trans('seo.catalog_description', ['brand' => $brand])
                : trans('seo.category_description', ['category' => $title, 'brand' => $brand]);
        }

        // A partir da segunda pagina, cada uma e uma pagina com o seu
        // endereco, titulo e canonical (e o que o Google pede): e por elas que
        // chega aos produtos que o "Carregar mais" so mostra a quem clica.
        $current = $paginator->currentPage();
        $seoPath = $current > 1 ? $path.'?page='.$current : $path;
        $seoTitle = $current > 1 ? $title.' - '.trans('seo.page', ['page' => $current]) : $title;

        $breadcrumb = [['label' => trans('store.nav.catalog'), 'href' => LocalizedUrl::path('/produtos')]];
        if ($category !== null) {
            $breadcrumb[] = ['label' => (string) $category->translated('name', $locale), 'href' => null];
        }

        return $this->store->render(
            $page,
            $request,
            props: [
                'title' => $seoTitle,
                'products' => Inertia::scroll($paginator),
                'catalog' => [
                    'path' => LocalizedUrl::path($path),
                    'category' => $category?->slug,
                    'filters' => $catalog->filters(),
                    'filtered' => $catalog->isFiltered(),
                    'facets' => $catalog->facets(),
                    'total' => $paginator->total(),
                ],
            ],
            subject: ['category' => $category],
            seo: Seo::make(
                path: $seoPath,
                title: $seoTitle,
                description: $description,
                jsonLd: $category === null ? [] : [Seo::breadcrumb($breadcrumb)],
                // Uma pesquisa ou combinacao de filtros nao e uma pagina para
                // indexar: o canonical aponta para a listagem limpa. Uma pagina
                // para la da ultima tambem nao: vem vazia.
                index: ! $catalog->isFiltered() && $current <= max(1, $paginator->lastPage()),
            ),
        );
    }
}
