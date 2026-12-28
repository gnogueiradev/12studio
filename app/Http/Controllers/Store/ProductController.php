<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Marketing\ProductViews;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductReview;
use App\Models\ProductSlugRedirect;
use App\Models\Variant;
use App\PageBuilder\Pages;
use App\Services\BrandSettings;
use App\Services\SettingService;
use App\Shop\LeadTime;
use App\Shop\ShopGate;
use App\Store\ProductDetail;
use App\Store\Seo;
use App\Store\StorePage;
use App\Support\LocalizedUrl;
use App\Support\VariantSizes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * A pagina de um produto: o template "product" do construtor com o produto
 * como prop de topo. Um produto que nao esta a venda (rascunho, arquivado,
 * sem variantes) da 404 — menos ao admin, que o ve com o aviso de rascunho.
 * Um endereco antigo do produto (ProductSlugRedirect) responde 301 para o atual.
 */
class ProductController extends Controller
{
    public function __invoke(Request $request, Pages $pages, StorePage $store, string $slug): Response|RedirectResponse
    {
        $moved = $this->movedTo($slug);

        if ($moved !== null) {
            $query = $request->getQueryString();

            return redirect(LocalizedUrl::path('/produtos/'.$moved->slug).($query === null ? '' : '?'.$query), 301);
        }

        return $this->show($request, $pages, $store, $slug);
    }

    /**
     * A pagina do produto com este endereco (a pre-visualizacao do construtor
     * chama-a direto, com um endereco que sabe ser atual).
     */
    public function show(Request $request, Pages $pages, StorePage $store, string $slug): Response
    {
        $product = Product::query()->visibleInStore()->where('slug', $slug)->with(ProductDetail::with())->first();
        $preview = false;

        if ($product === null && $request->user()?->isAdmin()) {
            $product = Product::query()->where('slug', $slug)->with(ProductDetail::with())->first();
            $preview = $product !== null;
        }

        abort_if($product === null, 404);

        // So a pagina a venda e aberta de verdade (nem o rascunho do admin
        // nem a pre-visualizacao do construtor); nunca falha a pagina.
        if (! $preview && $request->attributes->get(StorePage::PREVIEW) !== true) {
            app(ProductViews::class)->record($request, $product);
        }

        $locale = app()->getLocale();
        // Os dados de compra so para quem pode comprar. A pre-visualizacao do
        // construtor (PreviewController) fica com a pagina sem compras.
        $shop = $request->attributes->get(StorePage::PREVIEW) !== true
            && app(ShopGate::class)->allows($request->user());
        $detail = ProductDetail::make($product, $locale, $shop);
        $name = (string) $detail['name'];
        $title = $product->translation('seo_title', $locale) ?? $name;
        $image = $product->images->sortBy([['is_primary', 'desc'], ['sort_order', 'asc']])->first()?->og_url;

        return $store->render(
            $pages->system('product'),
            $request,
            props: [
                'title' => $title,
                'product' => $detail + ['preview' => $preview],
                'productReviews' => ProductReview::query()->where('product_id', $product->id)->where('status', 'approved')
                    ->latest('moderated_at')->latest('id')->paginate(10, ['*'], 'avaliacoes')
                    ->withQueryString()->through(fn (ProductReview $review): array => [
                        'id' => $review->id, 'rating' => $review->rating, 'comment' => $review->comment,
                    ]),
            ],
            product: $product,
            seo: Seo::make(
                path: '/produtos/'.$product->slug,
                title: $title,
                // Sem descricao neste idioma, uma frase sobre a peca nele, e
                // nao a portuguesa (ver Seo::make).
                description: $product->translation('seo_description', $locale)
                    ?? $product->translation('description', $locale)
                    ?? (string) trans('seo.product_description', ['product' => $name, 'brand' => app(BrandSettings::class)->name()]),
                image: $image,
                type: 'product',
                jsonLd: [$this->jsonLd($product, $detail, $image), Seo::breadcrumb(array_values(array_filter([
                    ['label' => trans('store.nav.catalog'), 'href' => LocalizedUrl::path('/produtos')],
                    $product->category ? ['label' => $product->category->translated('name', $locale), 'href' => LocalizedUrl::path('/categoria/'.$product->category->slug)] : null,
                    ['label' => $name, 'href' => null],
                ])))],
                index: ! $preview,
            ),
        );
    }

    /**
     * O produto que ja teve este endereco, se ainda estiver a venda. So quando
     * o endereco nao e de nenhum produto (nem rascunho nem apagado): um
     * endereco em uso e sempre do dono, mesmo que esse de 404. Um produto que
     * saiu de venda continua 404 — redirecionar so mudava o erro de sitio.
     */
    private function movedTo(string $slug): ?Product
    {
        // Primeiro a tabela, quase sempre sem linha para o endereco: a pagina
        // de um produto normal paga uma consulta pela chave unica e mais nada.
        $productId = ProductSlugRedirect::query()->where('slug', $slug)->value('product_id');

        if ($productId === null || Product::query()->withTrashed()->where('slug', $slug)->exists()) {
            return null;
        }

        return Product::query()->visibleInStore()->whereKey($productId)->first(['id', 'slug']);
    }

    /**
     * O produto em schema.org: e daqui que o Google tira o preco, a
     * disponibilidade e as estrelas que mostra no resultado, e o que o deixa
     * entrar nas listagens gratuitas de produtos.
     *
     * Uma so variante e um Product com a sua Offer (preco exato). Com varias,
     * um ProductGroup com uma Offer por variante (o formato que o Google pede
     * para variantes), cada uma no endereco que abre a pagina nela
     * (?variante=). As pecas personalizadas nao levam preco: sao sempre
     * orcamentadas.
     *
     * @param  array<string, mixed>  $detail
     * @return array<string, mixed>
     */
    private function jsonLd(Product $product, array $detail, ?string $image): array
    {
        $url = url((string) $detail['href']);
        $variants = $product->variants;
        $priced = ! $product->isCustom() && $variants->isNotEmpty();
        $group = $priced && $variants->count() > 1;

        $schema = [
            '@context' => 'https://schema.org',
            '@type' => $group ? 'ProductGroup' : 'Product',
            'productGroupID' => $group ? (string) $product->id : null,
            'name' => $detail['name'],
            'description' => Seo::plainText((string) $detail['description']) ?: null,
            'image' => $image === null ? null : [url($image)],
            'url' => $url,
            'brand' => ['@type' => 'Brand', 'name' => app(BrandSettings::class)->name()],
            'category' => $detail['category']['name'] ?? null,
            'aggregateRating' => $this->rating($product),
        ];

        if ($priced && ! $group) {
            $variant = $variants->first();
            $schema['sku'] = $variant->sku;
            $schema['offers'] = $this->offer($product, $variant, $url);
        }

        if ($group) {
            $locale = app()->getLocale();
            $schema['variesBy'] = array_values(array_filter([
                $variants->pluck('color_id')->filter()->unique()->count() > 1 ? 'https://schema.org/color' : null,
                $variants->pluck('material_id')->filter()->unique()->count() > 1 ? 'https://schema.org/material' : null,
                $variants->pluck('size_label')->filter()->unique()->count() > 1 ? 'https://schema.org/size' : null,
            ])) ?: null;
            $schema['hasVariant'] = $variants->map(function (Variant $variant) use ($product, $detail, $url, $locale, $image): array {
                $color = $variant->color?->translatedName($locale);
                $material = $variant->material?->translatedName($locale);
                $size = VariantSizes::translated($variant->size_label, $locale);
                $label = implode(' / ', array_filter([$color, $material, $size]));

                return array_filter([
                    '@type' => 'Product',
                    'name' => $label === '' ? $detail['name'] : $detail['name'].' - '.$label,
                    'image' => $this->variantImage($product, $variant, $image),
                    'sku' => $variant->sku,
                    'color' => $color,
                    'material' => $material,
                    'size' => $size,
                    'offers' => $this->offer($product, $variant, $url.'?variante='.$variant->id),
                ], fn (mixed $value): bool => $value !== null && $value !== '');
            })->values()->all();
        }

        return array_filter($schema, fn (mixed $value): bool => $value !== null);
    }

    /**
     * A fotografia de uma variante para o JSON-LD: a dela, senao a da sua cor,
     * senao a principal do produto. O Google exige `image` em cada Product de
     * uma listagem, e as variantes saiam sem nenhuma (verificacao de SEO de
     * 2026-12-24).
     *
     * @return array<int, string>|null
     */
    private function variantImage(Product $product, Variant $variant, ?string $fallback): ?array
    {
        $images = $product->images->sortBy([['is_primary', 'desc'], ['sort_order', 'asc']]);

        /** @var ProductImage|null $own */
        $own = $images->firstWhere('variant_id', $variant->id)
            ?? ($variant->color_id === null ? null : $images->firstWhere('color_id', $variant->color_id));

        $path = $own->og_url ?? $fallback;

        return $path === null ? null : [url($path)];
    }

    /**
     * @return array<string, mixed>
     */
    private function offer(Product $product, Variant $variant, string $url): array
    {
        return [
            '@type' => 'Offer',
            'url' => $url,
            'price' => number_format($variant->price_cents / 100, 2, '.', ''),
            'priceCurrency' => app(SettingService::class)->currency(),
            'itemCondition' => 'https://schema.org/NewCondition',
            // So os valores que o Google aceita numa listagem de produto: o
            // MadeToOrder existe no schema.org mas nao esta na lista dele
            // (verificacao de SEO de 2026-12-24). Uma peca feita por
            // encomenda pode sempre comprar-se, por isso e InStock, e o
            // tempo de producao vai no handlingTime dos portes. Sem stock
            // mas com encomenda aceite, BackOrder.
            'availability' => match (true) {
                $product->isMadeToOrder() => 'https://schema.org/InStock',
                $variant->available_stock > 0 => 'https://schema.org/InStock',
                (bool) $product->allow_backorder => 'https://schema.org/BackOrder',
                default => 'https://schema.org/OutOfStock',
            },
            'shippingDetails' => $this->shippingDetails($product, $variant),
        ];
    }

    /**
     * Os portes da montra (config/shop.php: taxa fixa nacional, gratis a
     * partir do limite) e o tempo ate sair: com stock, o prazo do carrinho
     * (READY_DAYS); por encomenda, o de producao da variante. So Portugal, que
     * e para onde a montra vende. Sem tempo de entrega da transportadora: nao
     * ha um valor declarado na loja, e mais vale nao prometer.
     *
     * @return array<string, mixed>
     */
    private function shippingDetails(Product $product, Variant $variant): array
    {
        $free = $variant->price_cents >= (int) config('shop.shipping.free_above_cents');
        $rate = $free ? 0 : (int) config('shop.shipping.national_cents');
        $ready = ! $product->isMadeToOrder() && $variant->available_stock > 0;
        $lead = $ready ? ProductDetail::READY_DAYS : app(LeadTime::class)->forVariant($variant, 1);

        return array_filter([
            '@type' => 'OfferShippingDetails',
            'shippingRate' => [
                '@type' => 'MonetaryAmount',
                'value' => number_format($rate / 100, 2, '.', ''),
                'currency' => app(SettingService::class)->currency(),
            ],
            'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'PT'],
            'deliveryTime' => $lead === null ? null : [
                '@type' => 'ShippingDeliveryTime',
                'handlingTime' => [
                    '@type' => 'QuantitativeValue',
                    'minValue' => $lead[0],
                    'maxValue' => $lead[1],
                    'unitCode' => 'DAY',
                ],
            ],
        ]);
    }

    /**
     * A media das avaliacoes aprovadas (as que a pagina mostra), para as
     * estrelas no resultado do Google. Sem nenhuma, nada.
     *
     * @return array<string, mixed>|null
     */
    private function rating(Product $product): ?array
    {
        $stats = ProductReview::query()
            ->where('product_id', $product->id)
            ->where('status', 'approved')
            ->toBase()
            ->selectRaw('count(*) as total, avg(rating) as average')
            ->first();

        $total = (int) ($stats->total ?? 0);

        if ($total === 0) {
            return null;
        }

        return [
            '@type' => 'AggregateRating',
            'ratingValue' => round((float) $stats->average, 1),
            'ratingCount' => $total,
            'bestRating' => 5,
            'worstRating' => 1,
        ];
    }
}
