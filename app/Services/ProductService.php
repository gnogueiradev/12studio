<?php

namespace App\Services;

use App\Etsy\EtsyHooks;
use App\Models\Product;
use App\Models\ProductSlugRedirect;
use App\Models\Tag;
use App\Shop\Personalization\PersonalizationSchema;
use App\Support\ColorMaterialMatrix;
use App\Support\Money;
use App\Support\Slug;
use App\Support\VariantSku;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Mews\Purifier\Facades\Purifier;

class ProductService
{
    public function __construct(
        private VariantService $variantService,
        private ImageService $imageService,
        private TagService $tagService,
        private EtsyHooks $etsy,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function store(array $data): Product
    {
        $images = $this->pullImages($data);

        // Os ficheiros vao para o disco ANTES de a transacao abrir: escrever
        // dez ficheiros de cinco megabytes com o unico escritor do SQLite na
        // mao era prende-lo o tempo todo do upload. Ver ImageService::put.
        $paths = $this->imageService->put($images);

        return DB::transaction(function () use ($data, $paths): Product {
            $tags = $this->pullTags($data);
            $variants = $this->pullVariantSeed($data);
            $data = $this->sanitizeDescription($data);
            $data = $this->marketPriceToCents($data);
            $data = $this->personalizationToColumns($data, null);

            $data['slug'] = Slug::unique(
                Product::class,
                $this->slugSource($data, (string) $data['name']),
            );

            $product = Product::query()->create($data);

            $this->imageService->attach($product, $paths);
            $this->syncTags($product, $tags ?? []);
            $this->generateVariants($product, $variants);

            return $product;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Product $product, array $data): Product
    {
        return DB::transaction(function () use ($product, $data): Product {
            $tags = $this->pullTags($data);
            $data = $this->sanitizeDescription($data);
            $data = $this->marketPriceToCents($data);
            $data = $this->personalizationToColumns($data, $product);

            // O slug e um URL que ja pode estar partilhado: so mexe quando o
            // pedido o traz. O formulario manda sempre o atual (ou vazio, para
            // o gerar do nome); o MCP so quando o quer mudar. Sem a chave,
            // renomear nao lhe toca — antes, o nome passava por slug e um
            // "Porta comprimido" renomeado mudava de endereco.
            if (array_key_exists('slug', $data)) {
                $slug = $this->slugSource($data, (string) ($data['name'] ?? $product->name));

                if (Str::slug($slug) !== $product->slug) {
                    $data['slug'] = Slug::unique(Product::class, $slug, $product->id);
                    $this->keepOldAddress($product, $data['slug']);
                } else {
                    unset($data['slug']);
                }
            }

            $product->update($data);

            if ($tags !== null) {
                $this->syncTags($product, $tags);
            }

            return $product;
        });
    }

    /**
     * O endereco que o produto deixa fica a apontar para ele (301 na montra):
     * o Google, os links partilhados e os emails ja enviados continuam a
     * chegar. O endereco para onde vai deixa de ser antigo — de ninguem, se o
     * produto volta a um endereco que ja teve.
     */
    private function keepOldAddress(Product $product, string $newSlug): void
    {
        ProductSlugRedirect::query()->where('slug', $newSlug)->delete();
        ProductSlugRedirect::query()->updateOrCreate(['slug' => $product->slug], ['product_id' => $product->id]);
    }

    /**
     * O preco de mercado chega em euros, como os da variante, e grava-se em
     * centimos. So mexe quando o pedido o traz: o MCP manda apenas o que muda,
     * e sem a chave a referencia gravada fica como esta. Null tira-a.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function marketPriceToCents(array $data): array
    {
        if (! array_key_exists('market_price', $data)) {
            return $data;
        }

        $value = $data['market_price'];
        unset($data['market_price']);

        $cents = $value === null || $value === '' ? 0 : Money::fromDecimal((string) $value);

        // Zero e "sem referencia", como na calculadora: gravado como 0 aparecia
        // no formulario e no MCP como 0,00 EUR sem contar para nada.
        $data['market_price_cents'] = $cents > 0 ? $cents : null;

        return $data;
    }

    /**
     * Os campos de personalizacao chegam como lista e a sobretaxa em euros;
     * gravam-se normalizados e em centimos. So mexe nas colunas quando o pedido
     * traz `personalization_fields` (o MCP manda apenas o que muda). A sobretaxa
     * so existe com pelo menos um campo que nao seja uma nota: sem ele, null.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function personalizationToColumns(array $data, ?Product $product): array
    {
        $hasSurcharge = array_key_exists('personalization_surcharge', $data);
        $surcharge = $data['personalization_surcharge'] ?? null;
        unset($data['personalization_surcharge']);

        if (! array_key_exists('personalization_fields', $data)) {
            // Sobretaxa sozinha (o MCP manda so o que muda): aplica-se aos
            // campos gravados; sem nenhum que nao seja nota, fica null.
            if ($hasSurcharge) {
                $charged = $product !== null
                    && array_filter(PersonalizationSchema::fields($product), fn (array $field): bool => $field['type'] !== 'note') !== [];
                $data['personalization_surcharge_cents'] = $this->surchargeCents($charged, $surcharge);
            }

            return $data;
        }

        $fields = PersonalizationSchema::normalize(
            (array) $data['personalization_fields'],
            $product->personalization_fields ?? [],
        );
        $data['personalization_fields'] = $fields;

        $charged = array_filter($fields, fn (array $field): bool => $field['type'] !== 'note') !== [];

        // So os campos a mudar (MCP): a sobretaxa gravada fica, desde que ainda
        // haja um campo que a justifique. Enviada, null ou vazia tira-a.
        if (! $hasSurcharge && $product !== null) {
            $data['personalization_surcharge_cents'] = $charged ? $product->personalization_surcharge_cents : null;

            return $data;
        }

        $data['personalization_surcharge_cents'] = $this->surchargeCents($charged, $surcharge);

        return $data;
    }

    private function surchargeCents(bool $charged, mixed $surcharge): ?int
    {
        $cents = $charged && $surcharge !== null && $surcharge !== '' ? Money::fromDecimal((string) $surcharge) : 0;

        return $cents > 0 ? $cents : null;
    }

    /**
     * Regra global de eliminacao: produtos nunca sao apagados fisicamente —
     * arquivar tira-os da montra mas preserva variantes, movimentos de stock
     * e itens de encomendas (historial comercial).
     */
    public function archive(Product $product): void
    {
        $product->update(['status' => 'archived']);
    }

    /**
     * Desarquivar devolve o produto a rascunho, NAO a ativo: restaurar e uma
     * correcao de arquivo, e pô-lo direto na montra seria republicar sem
     * ninguem ter pedido. Quem o quiser vendavel outra vez publica-o no
     * formulario, com os precos e o stock a vista.
     */
    public function restore(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            // Serve os dois regressos: do arquivo e da reciclagem. Um apagado
            // volta pela mesma porta e pela mesma razao — como rascunho.
            if ($product->trashed()) {
                $product->restore();
            }

            $product->update(['status' => 'draft']);
        });
    }

    /**
     * Apagar: o produto sai da listagem e de todo o lado, mas a linha fica.
     *
     * Continua a valer a regra global — nada com historial comercial se apaga
     * fisicamente. As variantes, os movimentos de stock e os itens de
     * encomenda nao mexem; SKUs e slug continuam reservados.
     *
     * Arquiva ALEM de apagar, e nao por excesso de zelo: o seletor de
     * encomendas manuais, o stock baixo e o painel filtram por estado e chegam
     * ao produto pela variante, que continua a ve-lo (Variant::product() traz
     * os apagados). Com o estado em `archived` excluem-no sem saber que a
     * reciclagem existe.
     */
    public function delete(Product $product): void
    {
        DB::transaction(function () use ($product): void {
            $product->update(['status' => 'archived']);
            $product->delete();
        });

        // O anuncio dele sai da Etsy — la nao se recupera, e quem apaga foi
        // avisado disso. Vai numa tarefa: a Etsy em baixo nao desfaz o apagar.
        $this->etsy->productDeleted($product);
    }

    /**
     * Matriz do modal de novo produto: cor x material x tamanho.
     *
     * Nao e um produto cartesiano — e uma INTERSECCAO. Os eixos escolhidos
     * cruzam-se com o catalogo de bobines (`color_material`), e o par que o dono
     * nao tem cai fora: escolher Rosa+Preto em PLA+Silk gera tres variantes e
     * nao quatro, porque nao ha rosa silk. Sem este filtro nascia uma variante
     * com referencia, preco e stock que ninguem consegue imprimir.
     *
     * Cada combinacao sobrevivente da uma variante, todas com os mesmos tres
     * precos. Sao um molde — o que difere entre variantes (stock, gramagem,
     * tempo de impressao) edita-se depois, uma a uma.
     *
     * Cor e material sao obrigatorios: sao os dois que definem uma peca
     * imprimivel — que tom, e em que filamento. O tamanho e opcional.
     *
     * A ordem dos ciclos (cor por fora, material no meio, tamanho por dentro)
     * vive agora no ColorMaterialMatrix::combos() e e a mesma da
     * pre-visualizacao do modal, em product-create-dialog.tsx. Se uma mudar sem
     * a outra, a matriz que o admin viu deixa de ser a que se gravou.
     *
     * O stock entra sempre a zero: a primeira contagem tem de passar pelo
     * StockService para ficar registada como movimento `initial`.
     *
     * @param  array<string, mixed>|null  $seed
     */
    private function generateVariants(Product $product, ?array $seed): void
    {
        if ($seed === null) {
            return;
        }

        /** @var array<int, int> $colorIds */
        $colorIds = $seed['color_ids'] ?? [];
        /** @var array<int, int> $materialIds */
        $materialIds = $seed['material_ids'] ?? [];

        /** @var array<int, string> $sizes */
        $sizes = $seed['sizes'] ?? [];

        $combos = ColorMaterialMatrix::combos(
            $colorIds,
            $materialIds,
            $sizes,
            ColorMaterialMatrix::availableFor($colorIds),
        );

        /*
         * Nada sobreviveu ao catalogo. O StoreProductRequest ja recusa este
         * caso — isto e a rede por baixo, e tem de estar ANTES do series():
         * com zero, o range() la dentro conta ao contrario e devolvia duas
         * referencias para combinacao nenhuma.
         */
        if ($combos === []) {
            return;
        }

        // Todas as referencias de uma vez: geradas em ciclo, cada uma via as
        // anteriores ja inseridas nesta transacao e a numeracao saltava.
        //
        // Depois do filtro, nunca antes: pedir a serie sobre a matriz por
        // filtrar deixava referencias por atribuir e buracos na numeracao.
        $skus = VariantSku::series($product, count($combos));

        foreach ($combos as $index => $combo) {
            $this->variantService->store($product, [
                ...$combo,
                'sku' => $skus[$index],
                // As chaves que o VariantService::normalizePrices() espera: e
                // la que a promocao troca de lugar com o preco normal.
                'normal_price' => (string) $seed['normal_price'],
                'sale_price' => $seed['sale_price'] ?? null,
                'wholesale_price' => $seed['wholesale_price'] ?? null,
                'stock' => 0,
            ]);
        }
    }

    /**
     * @param  array<int, string>  $names
     */
    public function syncTags(Product $product, array $names): void
    {
        $product->tags()->sync($this->tagService->idsFor(Tag::SCOPE_PRODUCT, $names));
    }

    /**
     * A descricao e HTML vindo do editor e vai acabar renderizada com
     * dangerouslySetInnerHTML na montra. Passa pela lista branca do perfil
     * `product` (config/purifier.php) ANTES de tocar na base de dados — o que
     * fica guardado ja e seguro, e nao ha nenhum ponto de leitura por onde
     * possa escapar sem limpeza.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function sanitizeDescription(array $data): array
    {
        if (! array_key_exists('description', $data)) {
            return $data;
        }

        $html = trim((string) ($data['description'] ?? ''));

        // O TipTap devolve "<p></p>" para um editor vazio — isso e nada.
        $clean = $html === '' ? '' : trim(Purifier::clean($html, 'product'));

        $data['description'] = in_array($clean, ['', '<p></p>'], true) ? null : $clean;

        return $data;
    }

    /**
     * Slug vazio (ou ausente) = "gera a partir do nome" — o comportamento por
     * omissao. O admin so escreve um quando quer um URL especifico.
     *
     * @param  array<string, mixed>  $data
     */
    private function slugSource(array $data, string $name): string
    {
        $slug = trim((string) ($data['slug'] ?? ''));

        return $slug === '' ? $name : $slug;
    }

    /**
     * Tira as tags do payload — nao sao uma coluna de `products`, so podem
     * ser gravadas depois de o produto existir. Null distingue "nao vieram no
     * pedido" (nao mexer) de "vieram vazias" (limpar todas).
     *
     * @param  array<string, mixed>  $data
     * @return array<int, string>|null
     */
    private function pullTags(array &$data): ?array
    {
        if (! array_key_exists('tags', $data)) {
            return null;
        }

        /** @var array<int, string> $tags */
        $tags = $data['tags'] ?? [];
        unset($data['tags']);

        return $tags;
    }

    /**
     * Tira as fotografias do payload, pela mesma razao das etiquetas: nao sao
     * colunas de `products`, e uma imagem so pode ser gravada depois de haver
     * um produto a que pertenca. So o modal de criar as manda — o de editar
     * carrega a galeria a parte, pelo ProductImageController.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, UploadedFile>
     */
    private function pullImages(array &$data): array
    {
        if (! array_key_exists('images', $data)) {
            return [];
        }

        /** @var array<int, UploadedFile> $images */
        $images = $data['images'] ?? [];
        unset($data['images']);

        return $images;
    }

    /**
     * Tira a matriz de variantes do payload, pela mesma razao das etiquetas:
     * nao sao colunas de `products` e so podem ser gravadas depois de o
     * produto existir. Null = nao veio no pedido (o formulario completo de
     * edicao nunca a envia).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private function pullVariantSeed(array &$data): ?array
    {
        if (! array_key_exists('variants', $data)) {
            return null;
        }

        /** @var array<string, mixed>|null $seed */
        $seed = $data['variants'];
        unset($data['variants']);

        return $seed;
    }
}
