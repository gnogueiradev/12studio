<?php

namespace App\Services;

use App\Email\Templates\TemplateCatalog;
use App\Images\ImageVariants;
use App\Jobs\GenerateImageVariants;
use App\Models\EmailTemplate;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\Page;
use App\PageBuilder\PageDocument;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * A biblioteca de imagens dos blocos da montra. Carregar grava no disco
 * `public` e poe as versoes reduzidas na fila (as mesmas das fotografias de
 * produto); apagar recusa uma imagem que alguma pagina, o tema ou um email
 * ainda usam.
 */
class MediaService
{
    public function __construct(
        private ImageVariants $variants,
        private ThemeSettings $theme,
    ) {}

    public function store(UploadedFile $file, ?string $alt = null): Media
    {
        $path = $file->storeAs('media', Str::uuid().'.'.strtolower($file->extension()), 'public');

        if ($path === false) {
            throw new RuntimeException("Nao foi possivel guardar {$file->getClientOriginalName()}.");
        }

        // O original e publico: a localizacao GPS da foto sai ja aqui. As
        // dimensoes e o tamanho leem-se depois, ja do ficheiro limpo (com a
        // orientacao da camara aplicada).
        try {
            $this->variants->stripMetadata('public', $path);
        } catch (Throwable $exception) {
            Storage::disk('public')->delete($path);

            throw $exception;
        }

        $stored = (string) Storage::disk('public')->get($path);
        [$width, $height] = @getimagesizefromstring($stored) ?: [null, null];

        $media = Media::query()->create([
            'path' => $path,
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 200),
            'alt' => $alt,
            'mime' => $file->getMimeType(),
            'size' => strlen($stored),
            'width' => $width,
            'height' => $height,
        ]);

        dispatch(GenerateImageVariants::for($media))->afterCommit();

        return $media;
    }

    /**
     * Onde a imagem esta a ser usada, so os nomes: as paginas (rascunho ou
     * publicado), "Tema" se for o logotipo ou o favicon, e os emails (layouts
     * dos templates, modelos e campanhas).
     *
     * @return array<int, string>
     */
    public function usage(Media $media): array
    {
        return array_values(array_unique(array_column($this->usages($media), 'label')));
    }

    /**
     * O mesmo que o `usage`, com o tipo de cada sitio e o link do backoffice
     * para la (a galeria de media mostra-os no detalhe).
     *
     * @return list<array{type: string, label: string, href: string|null}>
     */
    public function usages(Media $media): array
    {
        return $this->usageMap([$media->id])[$media->id];
    }

    /**
     * Os usos de varias imagens de uma vez: cada fonte le-se uma so vez, seja
     * uma imagem ou cem (o apagar em lote da galeria).
     *
     * O JSON dos blocos guarda a imagem como "image":12 (e o fundo de um
     * contentor por dispositivo, "bg_image":{"desktop":12}); as seccoes dos
     * emails como "media_id":12. A procura por texto escolhe as linhas que
     * podem usar alguma imagem; a arvore de cada uma confirma quais.
     *
     * @param  array<int, int>  $ids
     * @return array<int, list<array{type: string, label: string, href: string|null}>>
     */
    public function usageMap(array $ids): array
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $map = array_fill_keys($ids, []);

        if ($ids === []) {
            return [];
        }

        $add = function (array $found, string $type, string $label, ?string $href) use (&$map): void {
            foreach (array_unique($found) as $id) {
                if (array_key_exists($id, $map)) {
                    $map[$id][] = ['type' => $type, 'label' => $label, 'href' => $href];
                }
            }
        };

        Page::query()
            ->where(fn ($query) => $query
                ->where('draft_blocks', 'like', '%"image":%')
                ->orWhere('draft_blocks', 'like', '%"bg_image":%')
                ->orWhere('published_blocks', 'like', '%"image":%')
                ->orWhere('published_blocks', 'like', '%"bg_image":%'))
            ->orderBy('id')
            ->get(['id', 'name', 'draft_blocks', 'published_blocks'])
            ->each(fn (Page $page) => $add(
                [...self::pageMediaIds($page->draft_blocks), ...self::pageMediaIds($page->published_blocks ?? [])],
                'page',
                $page->name,
                route('admin.montra.paginas.edit', $page, false),
            ));

        $theme = $this->theme->values();
        $add(array_filter([$theme['logo'], $theme['favicon']]), 'theme', 'Tema', route('admin.montra.tema.edit', [], false));

        // Os layouts dos emails do catalogo (uma linha por lingua) e os
        // modelos de newsletter.
        EmailTemplate::query()
            ->where('content', 'like', '%"media_id":%')
            ->orderBy('id')
            ->get(['id', 'key', 'locale', 'type', 'name', 'content'])
            ->each(function (EmailTemplate $template) use ($add): void {
                if ($template->type === EmailTemplate::TYPE_BLOCKS) {
                    $add(self::sectionMediaIds($template->content), 'email_model', 'Modelo de email «'.$template->name.'»', route('admin.marketing.templates.index', [], false));

                    return;
                }

                $label = rescue(fn (): string => TemplateCatalog::get((string) $template->key)->label, (string) $template->key, false);
                $locale = $template->locale === 'pt' ? '' : ' ('.strtoupper($template->locale).')';
                $add(self::sectionMediaIds($template->content), 'email_template', "Email «{$label}»{$locale}", route('admin.marketing.templates.edit', (string) $template->key, false));
            });

        // As campanhas: as que ainda vao sair e as que ja sairam (o email que
        // as pessoas tem na caixa aponta para o ficheiro). Uma cancelada antes
        // de arrancar nunca saiu.
        Newsletter::query()
            ->where('sections', 'like', '%"media_id":%')
            ->where(fn ($query) => $query
                ->where('status', '!=', Newsletter::STATUS_CANCELLED)
                ->orWhereNotNull('started_at'))
            ->orderBy('id')
            ->get(['id', 'subject', 'status', 'sections', 'started_at'])
            ->each(fn (Newsletter $newsletter) => $add(
                self::sectionMediaIds($newsletter->sections),
                'campaign',
                'Campanha «'.$newsletter->subject.'»',
                route('admin.newsletter.edit', $newsletter, false),
            ));

        return $map;
    }

    /**
     * Os ids de imagem de uma arvore de blocos: os campos "image" de qualquer
     * bloco (tambem os itens de uma galeria e o conteudo de cada lingua) e o
     * fundo dos contentores.
     *
     * @param  array<mixed>  $tree
     * @return list<int>
     */
    private static function pageMediaIds(array $tree): array
    {
        $ids = [];

        array_walk_recursive($tree, function (mixed $value, int|string $key) use (&$ids): void {
            if ($key === 'image' && self::isId($value)) {
                $ids[] = (int) $value;
            }
        });

        PageDocument::walk($tree, function (array $node) use (&$ids): void {
            if (($node['type'] ?? null) === 'container') {
                foreach ((array) ($node['style']['bg_image'] ?? []) as $id) {
                    if (self::isId($id)) {
                        $ids[] = (int) $id;
                    }
                }
            }
        });

        return $ids;
    }

    /**
     * Os "media_id" das seccoes de um email (as imagens e as colunas).
     *
     * @param  array<mixed>  $content
     * @return list<int>
     */
    private static function sectionMediaIds(array $content): array
    {
        $ids = [];

        array_walk_recursive($content, function (mixed $value, int|string $key) use (&$ids): void {
            if ($key === 'media_id' && self::isId($value)) {
                $ids[] = (int) $value;
            }
        });

        return $ids;
    }

    private static function isId(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && ctype_digit($value));
    }

    public function delete(Media $media): void
    {
        $usage = $this->usage($media);

        if ($usage !== []) {
            throw ValidationException::withMessages([
                'media' => 'Esta imagem está a ser usada em: '.implode(', ', $usage).'. Tira-a de lá primeiro.',
            ]);
        }

        $this->remove($media);
    }

    /**
     * Apaga as que nao estao em uso e devolve as que ficaram, com os sitios
     * onde estao (os usos leem-se uma vez para todas).
     *
     * @param  iterable<Media>  $media
     * @return list<array{media: Media, usage: array<int, string>}>
     */
    public function deleteMany(iterable $media): array
    {
        $media = collect($media);
        $usage = $this->usageMap($media->pluck('id')->all());
        $kept = [];

        foreach ($media as $item) {
            $labels = array_values(array_unique(array_column($usage[$item->id] ?? [], 'label')));

            if ($labels !== []) {
                $kept[] = ['media' => $item, 'usage' => $labels];

                continue;
            }

            $this->remove($item);
        }

        return $kept;
    }

    private function remove(Media $media): void
    {
        $media->delete();

        Storage::disk('public')->delete($media->path);
        $this->variants->delete('public', $media->variants);
    }
}
