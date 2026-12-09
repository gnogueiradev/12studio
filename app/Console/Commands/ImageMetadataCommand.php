<?php

namespace App\Console\Commands;

use App\Images\ImageVariants;
use App\Jobs\GenerateImageVariants;
use App\Models\Media;
use App\Models\ProductImage;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ImageMetadataCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'images:strip-metadata {--dry-run : So conta as fotografias com metadados, sem mexer em nada}';

    /**
     * @var string
     */
    protected $description = 'Tira os metadados (localizacao GPS, telemovel, data) das fotografias ja carregadas';

    /**
     * Marcas dos blocos de metadados: EXIF (JPEG e WebP), eXIf (PNG), XMP e
     * IPTC. So se reencoda o que as tem: um original limpo fica como esta.
     */
    private const MARKERS = ["Exif\0\0", 'eXIf', '<x:xmpmeta', 'Photoshop 3.0'];

    /**
     * Pen testing de 2026-12-09: os originais sao publicos e guardavam-se tal
     * e qual, com a localizacao de quem tirou a foto. Os uploads novos ja
     * chegam limpos; este comando trata dos de antes. Corre-se uma vez depois
     * do deploy. Reencoda o original (qualidade 92) e refaz as versoes
     * reduzidas, que no Imagick tambem levavam os metadados.
     */
    public function handle(ImageVariants $variants): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $found = 0;
        $failed = 0;

        foreach ([ProductImage::class, Media::class] as $model) {
            $model::query()->orderBy('id')->chunkById(100, function ($rows) use ($variants, $dryRun, &$found, &$failed): void {
                foreach ($rows as $row) {
                    /** @var ProductImage|Media $row */
                    if (! $this->hasMetadata($row->path)) {
                        continue;
                    }

                    $found++;

                    if ($dryRun) {
                        $this->line("  {$row->path}");

                        continue;
                    }

                    try {
                        $variants->stripMetadata('public', $row->path);
                        $this->refreshSize($row);
                        dispatch(GenerateImageVariants::for($row));
                    } catch (Throwable $exception) {
                        $failed++;
                        $this->warn("  {$row->path}: {$exception->getMessage()}");
                    }
                }
            });
        }

        $this->info(match (true) {
            $found === 0 => 'Nenhuma fotografia tem metadados.',
            $dryRun => "{$found} fotografia(s) com metadados. Corre sem --dry-run para os tirar.",
            default => ($found - $failed).' fotografia(s) limpas; versoes reduzidas na fila.'.($failed > 0 ? " {$failed} falharam." : ''),
        });

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function hasMetadata(string $path): bool
    {
        $disk = Storage::disk('public');

        if (! $disk->exists($path)) {
            return false;
        }

        $bytes = (string) $disk->get($path);

        foreach (self::MARKERS as $marker) {
            if (str_contains($bytes, $marker)) {
                return true;
            }
        }

        return false;
    }

    /** A biblioteca de imagens guarda o tamanho do ficheiro: passa a ser o do limpo. */
    private function refreshSize(Model $row): void
    {
        if ($row instanceof Media) {
            $row->forceFill(['size' => Storage::disk('public')->size($row->path)])->save();
        }
    }
}
