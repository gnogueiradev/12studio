<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\DestroyMediaRequest;
use App\Models\Media;
use App\Models\ProductImage;
use App\Services\MediaService;
use App\Support\QueryText;
use App\Support\SearchText;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;

/**
 * A galeria de media: todas as imagens da loja numa pagina, as da biblioteca
 * (blocos da montra, emails, tema) e as fotografias dos produtos.
 *
 * A grelha e uma so consulta (as duas tabelas juntas por UNION, paginadas) e
 * mais uma por origem para as linhas da pagina. Onde cada imagem e usada so se
 * procura no detalhe (`?ver=biblioteca-12`), que chega por um reload parcial.
 * Carregar, mudar o texto alternativo e apagar uma imagem usam as rotas da
 * biblioteca (`admin.montra.media.*`); as fotografias de produto gerem-se na
 * pagina do produto e aqui so se mostram.
 */
class MediaGalleryController extends Controller
{
    public const LIBRARY = 'biblioteca';

    public const PRODUCT = 'produto';

    /** O filtro `origem`: a da biblioteca, a dos produtos, ou nenhum (todas). */
    public const ORIGINS = [self::LIBRARY => 'biblioteca', self::PRODUCT => 'produtos'];

    public function __construct(
        private MediaService $media,
    ) {}

    public function index(Request $request): Response
    {
        // Segunda barreira, por cima do middleware 'admin' das rotas.
        abort_unless($request->user()?->isAdmin(), 403);

        $origin = array_search($request->query('origem'), self::ORIGINS, true);
        $origin = is_string($origin) ? $origin : null;
        $search = trim(QueryText::query($request, 'q', ''));

        return Inertia::render('admin/media/index', [
            'items' => fn () => $this->items($origin, $search),
            'counts' => fn (): array => [
                self::LIBRARY => $this->libraryQuery($search)->count(),
                self::PRODUCT => $this->productQuery($search)->count(),
            ],
            'filters' => ['origem' => $origin === null ? null : self::ORIGINS[$origin], 'q' => $search],
            'detail' => fn (): ?array => $this->detail(QueryText::query($request, 'ver', '')),
        ]);
    }

    /**
     * Apagar varias da biblioteca de uma vez. As que estao em uso ficam, e o
     * erro diz quais e onde.
     */
    public function destroyMany(DestroyMediaRequest $request): RedirectResponse
    {
        /** @var array<int, int> $ids */
        $ids = $request->validated('ids');
        $media = Media::query()->whereKey($ids)->get();

        $kept = $this->media->deleteMany($media);
        $deleted = $media->count() - count($kept);

        if ($deleted > 0) {
            $this->toast($deleted === 1 ? 'Imagem apagada.' : "{$deleted} imagens apagadas.");
        }

        if ($kept === []) {
            return back();
        }

        $list = collect($kept)
            ->map(fn (array $row): string => self::name($row['media']).' ('.implode(', ', $row['usage']).')')
            ->implode('; ');

        return back()->withErrors([
            'media' => count($kept) === 1
                ? "Ficou 1 por estar em uso: {$list}. Tira-a de lá primeiro."
                : 'Ficaram '.count($kept)." por estarem em uso: {$list}. Tira-as de lá primeiro.",
        ]);
    }

    /**
     * A pagina da grelha: as mais recentes primeiro, das duas origens.
     *
     * @return LengthAwarePaginator<int, array<string, mixed>>
     */
    private function items(?string $origin, string $search)
    {
        $query = match ($origin) {
            self::LIBRARY => $this->libraryQuery($search),
            self::PRODUCT => $this->productQuery($search),
            default => $this->libraryQuery($search)->unionAll($this->productQuery($search)),
        };

        $page = DB::query()
            ->fromSub($query, 'gallery')
            ->orderByDesc('created_at')
            ->orderBy('origin')
            ->orderByDesc('id')
            ->paginate(48)
            // Os filtros seguem nas paginas; o `ver` (o detalhe aberto) nao.
            ->appends(array_filter([
                'origem' => $origin === null ? null : self::ORIGINS[$origin],
                'q' => $search,
            ], fn (?string $value): bool => $value !== null && $value !== ''));

        $rows = collect($page->items());
        $media = Media::query()
            ->whereKey($rows->where('origin', self::LIBRARY)->pluck('id')->all())
            ->get()
            ->keyBy('id');
        $images = ProductImage::query()
            ->with('product:id,name,status')
            ->whereKey($rows->where('origin', self::PRODUCT)->pluck('id')->all())
            ->get()
            ->keyBy('id');

        $page->setCollection($rows
            ->map(fn (stdClass $row): ?array => $row->origin === self::LIBRARY
                ? (($item = $media->get($row->id)) ? $this->libraryRow($item) : null)
                : (($item = $images->get($row->id)) ? $this->productRow($item) : null))
            ->filter()
            ->values());

        return $page;
    }

    private function libraryQuery(string $search): Builder
    {
        return DB::table('media')
            ->selectRaw("'".self::LIBRARY."' as origin, id, created_at")
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = self::like($search);
                // ESCAPE explicito: o SQLite nao tem caractere de escape por
                // omissao (como nas Conversas).
                $query->where(fn (Builder $query) => $query
                    ->whereRaw("original_name LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("alt LIKE ? ESCAPE '\\'", [$like]));
            });
    }

    /**
     * As fotografias dos produtos que nao estao na reciclagem (um apagado nao
     * tem pagina para onde levar).
     */
    private function productQuery(string $search): Builder
    {
        return DB::table('product_images')
            ->join('products', 'products.id', '=', 'product_images.product_id')
            ->whereNull('products.deleted_at')
            ->selectRaw("'".self::PRODUCT."' as origin, product_images.id as id, product_images.created_at as created_at")
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = self::like($search);
                $query->where(fn (Builder $query) => $query
                    ->whereRaw("product_images.alt LIKE ? ESCAPE '\\'", [$like])
                    ->orWhereRaw("products.name LIKE ? ESCAPE '\\'", [$like]));
            });
    }

    /**
     * O detalhe de uma imagem (`biblioteca-12` ou `produto-34`), com onde e
     * usada. Null se a chave nao serve ou a imagem ja nao existe.
     *
     * @return array<string, mixed>|null
     */
    private function detail(string $key): ?array
    {
        if (preg_match('/^('.self::LIBRARY.'|'.self::PRODUCT.')-(\d{1,18})$/', $key, $match) !== 1) {
            return null;
        }

        if ($match[1] === self::LIBRARY) {
            $media = Media::query()->find((int) $match[2]);

            if ($media === null) {
                return null;
            }

            $usages = $this->media->usages($media);

            return $this->libraryRow($media) + [
                'mime' => $media->mime,
                'url' => url($media->url()),
                'usages' => $usages,
                'deletable' => $usages === [],
            ];
        }

        $image = ProductImage::query()
            ->with('product:id,name,status')
            ->whereHas('product')
            ->find((int) $match[2]);

        if ($image === null) {
            return null;
        }

        $disk = Storage::disk('public');

        return [
            ...$this->productRow($image),
            'size' => rescue(fn (): int => $disk->size($image->path), null, false),
            'mime' => rescue(fn (): ?string => $disk->mimeType($image->path) ?: null, null, false),
            'url' => url($image->url),
            'usages' => [],
            'deletable' => false,
            'primary' => $image->is_primary,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function libraryRow(Media $media): array
    {
        return [
            'key' => self::LIBRARY.'-'.$media->id,
            'origin' => self::LIBRARY,
            'id' => $media->id,
            'name' => self::name($media),
            'alt' => $media->alt,
            'width' => $media->width,
            'height' => $media->height,
            'size' => $media->size,
            'createdAt' => $media->created_at?->toIso8601String(),
            'image' => $media->responsive($media->alt ?? ''),
            'product' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productRow(ProductImage $image): array
    {
        // Sempre carregado e nunca na reciclagem: a grelha junta os produtos
        // e o detalhe pede `whereHas`.
        $product = $image->product;

        return [
            'key' => self::PRODUCT.'-'.$image->id,
            'origin' => self::PRODUCT,
            'id' => $image->id,
            'name' => $product->name,
            'alt' => $image->alt,
            'width' => $image->width,
            'height' => $image->height,
            // O tamanho nao esta na tabela: so no detalhe, lido do disco.
            'size' => null,
            'createdAt' => $image->created_at?->toIso8601String(),
            'image' => $image->responsive($product->name),
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'status' => $product->status,
                'href' => route('admin.produtos.edit', $product, false),
            ],
        ];
    }

    private static function name(Media $media): string
    {
        return $media->original_name ?: "Imagem #{$media->id}";
    }

    private static function like(string $search): string
    {
        return SearchText::like($search);
    }
}
