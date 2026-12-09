<?php

namespace App\Services;

use App\Images\ImageVariants;
use App\Jobs\GenerateImageVariants;
use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class ImageService
{
    public function __construct(
        private ImageVariants $variants,
    ) {}

    /**
     * Guarda o ficheiro no disco `public` e cria a linha.
     */
    public function store(Product $product, UploadedFile $file, ?string $alt = null): ProductImage
    {
        return $this->attach($product, $this->put([$file]), $alt)[0];
    }

    /**
     * Metade "disco" do store, isolada de proposito: gravar ficheiros e criar
     * linhas sao duas coisas, e quem cria um produto COM fotografias precisa
     * de fazer a primeira antes de abrir a transacao. Ver o comentario final
     * do delete() — uma escrita no disco dentro de DB::transaction prende o
     * unico escritor do SQLite o tempo que o upload demorar.
     *
     * @param  array<int, UploadedFile>  $files
     * @return array<int, string>
     */
    public function put(array $files): array
    {
        $paths = [];

        try {
            foreach (array_values($files) as $file) {
                $path = $file->store('products', 'public');

                // `false` e o disco a falhar (sem espaco, sem permissoes).
                // Deixar passar era criar uma linha a apontar para um ficheiro
                // que nunca existiu, e a galeria so daria pelo erro ao
                // renderizar.
                if ($path === false) {
                    throw new RuntimeException("Nao foi possivel guardar {$file->getClientOriginalName()}.");
                }

                $paths[] = $path;

                // O original e publico: a localizacao GPS da foto sai ja aqui.
                $this->variants->stripMetadata('public', $path);
            }
        } catch (Throwable $exception) {
            // Uma foto que nao se deixa ler a meio do lote: as que ja estavam
            // no disco nao ficam la orfas (e publicas, com o GPS).
            Storage::disk('public')->delete($paths);

            throw $exception;
        }

        return $paths;
    }

    /**
     * Metade "base de dados": cria as linhas de ficheiros que ja estao no
     * disco. A primeira imagem de um produto fica automaticamente como
     * principal — sem principal, as listagens, o carrinho, os emails e o OG
     * nao sabem que imagem mostrar.
     *
     * @param  array<int, string>  $paths
     * @return array<int, ProductImage>
     */
    public function attach(Product $product, array $paths, ?string $alt = null): array
    {
        if ($paths === []) {
            return [];
        }

        $images = DB::transaction(function () use ($product, $paths, $alt): array {
            $isFirst = ! $product->images()->exists();
            $order = (int) $product->images()->max('sort_order');

            return array_map(
                fn (string $path, int $index): ProductImage => $product->images()->create([
                    'path' => $path,
                    'alt' => $alt,
                    'sort_order' => $order + $index + 1,
                    'is_primary' => $isFirst && $index === 0,
                ]),
                array_values($paths),
                array_keys(array_values($paths)),
            );
        });

        // As versoes reduzidas para a montra, na fila. Depois do commit: quem
        // chama pode estar dentro de uma transacao maior (criar produto com
        // fotos), e o job nao pode correr antes de a linha existir.
        foreach ($images as $image) {
            dispatch(GenerateImageVariants::for($image))->afterCommit();
        }

        return $images;
    }

    /**
     * Uma imagem com tudo definido de uma vez (o MCP; a galeria carrega primeiro
     * e acerta depois). A primeira de um produto fica principal seja o que for
     * que se peca, pela mesma razao do attach().
     *
     * Se a linha falhar, o ficheiro nao fica no disco sem dono.
     */
    public function add(
        Product $product,
        UploadedFile $file,
        ?string $alt = null,
        ?int $variantId = null,
        ?bool $primary = null,
        ?int $position = null,
    ): ProductImage {
        [$path] = $this->put([$file]);

        try {
            $image = DB::transaction(function () use ($product, $path, $alt, $variantId, $primary, $position): ProductImage {
                $makePrimary = $primary === true || ! $product->images()->exists();

                if ($makePrimary) {
                    $product->images()->where('is_primary', true)->update(['is_primary' => false]);
                }

                $image = $product->images()->create([
                    'path' => $path,
                    'alt' => $alt,
                    'variant_id' => $variantId,
                    'sort_order' => (int) $product->images()->max('sort_order') + 1,
                    'is_primary' => $makePrimary,
                ]);

                if ($position !== null) {
                    $this->moveTo($product, $image, $position);
                }

                return $image;
            });
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($path);

            throw $exception;
        }

        dispatch(GenerateImageVariants::for($image))->afterCommit();

        return $image->refresh();
    }

    /**
     * Muda o que ja existe numa so transacao, com as mesmas regras da principal.
     *
     * @param  array{alt?: string|null, variant_id?: int|null, is_primary?: bool, position?: int}  $changes
     */
    public function change(Product $product, ProductImage $image, array $changes): void
    {
        DB::transaction(function () use ($product, $image, $changes): void {
            $fields = Arr::only($changes, ['alt', 'variant_id']);

            if ($fields !== []) {
                $image->update($fields);
            }

            if (($changes['is_primary'] ?? false) === true) {
                $this->setPrimary($image);
            }

            if (isset($changes['position'])) {
                $this->moveTo($product, $image, $changes['position']);
            }
        });
    }

    /**
     * Poe a imagem na posicao indicada (a contar de 1; para la do fim fica no
     * fim) e renumera a galeria.
     */
    private function moveTo(Product $product, ProductImage $image, int $position): void
    {
        $others = $product->images()->whereKeyNot($image->getKey())->orderBy('id')->pluck('id')->all();

        array_splice($others, max(0, min($position - 1, count($others))), 0, [$image->getKey()]);

        $this->reorder($product, $others);
    }

    /**
     * Promove uma imagem a principal.
     *
     * A ordem importa: o indice unico PARCIAL
     * `product_images_one_primary_per_product` so permite uma linha com
     * is_primary = 1 por produto, por isso desmarca-se a antiga ANTES de
     * marcar a nova — ao contrario, a transacao rebentava a meio.
     */
    public function setPrimary(ProductImage $image): void
    {
        DB::transaction(function () use ($image): void {
            ProductImage::query()
                ->where('product_id', $image->product_id)
                ->whereKeyNot($image->getKey())
                ->where('is_primary', true)
                ->update(['is_primary' => false]);

            $image->update(['is_primary' => true]);
        });
    }

    /**
     * Reordena a galeria. Ids que nao sejam deste produto sao ignorados — a
     * ordem vem do browser e nao e de confiar.
     *
     * @param  array<int, int>  $orderedIds
     */
    public function reorder(Product $product, array $orderedIds): void
    {
        DB::transaction(function () use ($product, $orderedIds): void {
            $owned = $product->images()->pluck('id')->all();

            foreach (array_values($orderedIds) as $position => $id) {
                if (! in_array((int) $id, $owned, true)) {
                    continue;
                }

                ProductImage::query()->whereKey($id)->update(['sort_order' => $position + 1]);
            }
        });
    }

    /**
     * Apagar uma imagem e mesmo apagar: um ficheiro nao tem historial
     * comercial agarrado (ao contrario de produtos, variantes e cores).
     *
     * Se era a principal, a seguinte por ordem assume o lugar — um produto
     * com fotos nunca pode ficar sem principal.
     */
    public function delete(ProductImage $image): void
    {
        DB::transaction(function () use ($image): void {
            $wasPrimary = $image->is_primary;
            $productId = $image->product_id;

            $image->delete();

            if (! $wasPrimary) {
                return;
            }

            $next = ProductImage::query()
                ->where('product_id', $productId)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->first();

            $next?->update(['is_primary' => true]);
        });

        // Fora da transacao de proposito: o disco nao participa nela, e uma
        // escrita externa dentro de DB::transaction prende o unico escritor
        // do SQLite mais tempo do que o preciso.
        Storage::disk('public')->delete($image->path);
        $this->variants->delete('public', $image->variants);
    }
}
