<?php

namespace App\Console\Commands;

use App\Images\HasImageVariants;
use App\Images\ImageVariants;
use App\Jobs\GenerateImageVariants;
use App\Models\Media;
use App\Models\ProductImage;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Model;

class ImageVariantsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'images:variants {--force : Refaz tambem as imagens que ja tem as versoes certas}';

    /**
     * @var string
     */
    protected $description = 'Poe na fila as versoes reduzidas (WebP e Open Graph) das fotografias de produto e da biblioteca da montra';

    /**
     * Corre em cada deploy (Jenkinsfile). Apanha as imagens sem versoes
     * reduzidas (anteriores a elas, ou cujo job falhou) e as que ficaram
     * atras das ImageVariants::WIDTHS de hoje: quando entrou a largura de
     * 480px, o deploy seguinte refez as que a deviam ter, sem passo a mao.
     * Normalmente sao zero. --force refaz todas.
     */
    public function handle(ImageVariants $variants): int
    {
        $count = 0;

        foreach ([ProductImage::class, Media::class] as $model) {
            $model::query()->orderBy('id')->chunkById(100, function ($images) use ($variants, &$count): void {
                foreach ($images as $image) {
                    /** @var Model&HasImageVariants $image */
                    if ($this->option('force') || $this->outdated($image, $variants)) {
                        dispatch(GenerateImageVariants::for($image));
                        $count++;
                    }
                }
            });
        }

        $this->info($count === 0
            ? 'Todas as imagens ja tem as versoes reduzidas certas.'
            : "{$count} imagem(ns) na fila.");

        return self::SUCCESS;
    }

    /**
     * Sem versoes, sem medidas, ou com larguras diferentes das que o
     * original pede hoje.
     */
    private function outdated(Model $image, ImageVariants $variants): bool
    {
        $webp = $image->getAttribute('variants')['webp'] ?? null;
        $width = $image->getAttribute('width');

        if (! is_array($webp) || $webp === [] || ! is_int($width)) {
            return true;
        }

        return array_map('intval', array_keys($webp)) !== $variants->widthsFor($width);
    }
}
