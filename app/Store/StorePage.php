<?php

namespace App\Store;

use App\Models\Page;
use App\Models\Product;
use App\PageBuilder\PageRenderer;
use App\PageBuilder\RenderContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Renderiza uma pagina de blocos da montra.
 *
 * O publico ve o que esta publicado (e, numa landing, dentro das datas). O
 * admin ve tambem o que ainda nao esta: o rascunho, com uma faixa a dize-lo —
 * e assim que confere uma pagina antes de a publicar.
 */
class StorePage
{
    /**
     * Atributo do pedido que o PreviewController poe: a pagina e a do iframe
     * do editor — mostra sempre o rascunho, sem faixa, e o React fica a
     * escutar os blocos que o editor lhe manda.
     */
    public const PREVIEW = 'pagebuilder.preview';

    public function __construct(
        private PageRenderer $renderer,
    ) {}

    /**
     * @param  array<string, mixed>  $props  Props extra (o produto, os filtros do catalogo).
     * @param  array<string, mixed>  $subject
     * @param  array<string, mixed>|null  $seo  As meta tags (Seo::make); por omissao, as da pagina.
     */
    public function render(Page $page, Request $request, array $props = [], ?Product $product = null, array $subject = [], ?array $seo = null): Response
    {
        $admin = (bool) $request->user()?->isAdmin();
        $live = $page->isLive();
        $preview = $admin && $request->attributes->get(self::PREVIEW) === true;

        if (! $live && ! $admin) {
            abort(404);
        }

        // O admin num pagina ja publicada ve o publicado (o que o cliente ve);
        // o rascunho confere-se pela pre-visualizacao do editor.
        $draft = ! $live;
        $blocks = $draft || $preview ? $page->draft_blocks : (array) $page->published_blocks;
        // O SEO acompanha os blocos: o publico (so paginas no ar) le sempre o
        // publicado.
        $pageSeo = $draft || $preview ? $page->draftSeo() : (array) $page->seo;

        $locale = app()->getLocale();
        $default = (string) config('locales.default');
        $context = new RenderContext($locale, $default, $request, $product, $subject);

        $title = $props['title'] ?? $this->title($page, $pageSeo, $locale, $default);
        unset($props['title']);

        // A pagina inicial e a que mais pesa no Google, e nasce sem titulo
        // SEO: sem ele o <title> era so o nome da marca, sem uma palavra sobre
        // o que a loja vende. Fica uma frase por omissao ate o dono escrever a
        // sua no editor. O mesmo para a descricao.
        $home = $page->key === 'home';
        if ($home && $title === '') {
            $title = (string) trans('seo.home_title');
        }
        $description = $this->description($pageSeo, $locale, $default);
        if ($home && ($description === null || trim($description) === '')) {
            $description = (string) trans('seo.home_description');
        }

        $seo ??= Seo::make(
            path: $page->path() ?? '/',
            title: $title,
            description: $description,
            jsonLd: $home ? [Seo::organization(), Seo::website()] : [],
            index: ! $draft && ! $preview,
        );

        return Inertia::render('store/page', [
            'page' => [
                'key' => $page->key ?? $page->slug,
                'title' => $title,
                'draft' => $draft && ! $preview,
                'preview' => $preview,
                'blocks' => $this->renderer->render($blocks, $context),
            ],
            ...$props,
        ])->withViewData(['seo' => $seo]);
    }

    /**
     * @param  array<string, array{title?: string, description?: string}>  $seo
     */
    private function description(array $seo, string $locale, string $default): ?string
    {
        // Sem a do idioma, nada: o Seo::make poe a frase da loja nesse idioma.
        // A portuguesa numa pagina /en/ e das que o Google rastreia e nao
        // indexa (o mesmo cuidado do Seo::make com a frase da marca).
        return $seo[$locale]['description'] ?? null;
    }

    /**
     * @param  array<string, array{title?: string, description?: string}>  $seo
     */
    private function title(Page $page, array $seo, string $locale, string $default): string
    {
        // A pagina inicial noutro idioma sem titulo proprio fica com a frase
        // da loja nesse idioma (seo.home_title), e nao com o titulo portugues.
        if ($page->key === 'home' && $locale !== $default && ! isset($seo[$locale]['title'])) {
            return '';
        }

        return (string) ($seo[$locale]['title'] ?? $seo[$default]['title'] ?? ($page->isLanding() ? $page->name : ''));
    }
}
