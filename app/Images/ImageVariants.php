<?php

namespace App\Images;

use Illuminate\Support\Facades\Storage;
use Imagick;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;
use RuntimeException;

/**
 * As versoes reduzidas de uma imagem: WebP em varias larguras (para o srcset
 * da montra) e um JPEG de 1200 px para o Open Graph, que nem todas as redes
 * leem em WebP.
 *
 * Os metadados (EXIF, XMP, IPTC: localizacao GPS, modelo do telemovel, data)
 * tiram-se de proposito, no original e nas versoes: o original e publico (o
 * src da montra e o das newsletters). Reencodar so por si nao chegava: no
 * GD sai tudo, mas o Imagick (o que corre em producao, na imagem
 * webdevops) guarda-os, e o comentario antigo dizia o contrario (pen testing
 * de 2026-12-09). O perfil de cor (ICC) fica, para as fotos do iPhone em
 * Display P3 nao desbotarem. A orientacao da camara aplica-se antes, por isso
 * a foto tirada ao alto fica ao alto.
 */
class ImageVariants
{
    /**
     * Larguras do srcset. Nunca se amplia: um original estreito fica-se pelas
     * que cabem. A de 480 e a dos cartoes da grelha (362px no ecra largo):
     * entre 320 e 640 o browser levava a de 640, quase o dobro dos bytes
     * (PageSpeed de 2026-12-15).
     */
    public const WIDTHS = [320, 480, 640, 1024, 1600];

    public const OG_WIDTH = 1200;

    private const WEBP_QUALITY = 80;

    private const JPEG_QUALITY = 82;

    /** O original reencoda-se uma vez, ao chegar: qualidade alta, quase sem perda visivel. */
    private const ORIGINAL_QUALITY = 92;

    /**
     * Tira os metadados do original, no sitio. Chama-se logo a seguir a
     * gravar o ficheiro e antes de ele aparecer em lado nenhum.
     */
    public function stripMetadata(string $disk, string $path): void
    {
        $storage = Storage::disk($disk);
        $image = $this->withoutMetadata($this->manager()->read($storage->get($path)));

        $storage->put($path, (string) $image->encodeByMediaType(quality: self::ORIGINAL_QUALITY, strip: true));
    }

    /**
     * @return array{width: int, height: int, variants: array{webp: array<int, string>, og: string}}
     */
    public function generate(string $disk, string $path): array
    {
        $storage = Storage::disk($disk);

        if (! $storage->exists($path)) {
            throw new RuntimeException("A imagem {$path} nao existe no disco {$disk}.");
        }

        // Descodificado uma vez; cada versao trabalha sobre uma copia.
        $source = $this->withoutMetadata($this->manager()->read($storage->get($path)));
        $width = $source->width();
        $height = $source->height();

        $webp = [];
        foreach ($this->widthsFor($width) as $target) {
            $variantPath = $this->variantPath($path, (string) $target, 'webp');
            $image = (clone $source)->scaleDown(width: $target);
            $storage->put($variantPath, (string) $image->toWebp(self::WEBP_QUALITY));
            $webp[$target] = $variantPath;
        }

        $ogPath = $this->variantPath($path, 'og', 'jpg');
        $og = (clone $source)->scaleDown(width: self::OG_WIDTH);
        $storage->put($ogPath, (string) $og->toJpeg(self::JPEG_QUALITY));

        return [
            'width' => $width,
            'height' => $height,
            'variants' => ['webp' => $webp, 'og' => $ogPath],
        ];
    }

    /**
     * Apaga os ficheiros de um resultado antigo do generate().
     *
     * @param  array<string, mixed>|null  $variants
     */
    public function delete(string $disk, ?array $variants): void
    {
        if ($variants === null) {
            return;
        }

        $paths = array_values((array) ($variants['webp'] ?? []));

        if (is_string($variants['og'] ?? null)) {
            $paths[] = $variants['og'];
        }

        if ($paths !== []) {
            Storage::disk($disk)->delete($paths);
        }
    }

    /**
     * As larguras que cabem no original, e sempre pelo menos uma — uma
     * imagem de 200 px fica com uma versao WebP do seu tamanho. Publica para
     * o images:variants saber que imagens ficaram atras das WIDTHS de hoje.
     *
     * @return array<int, int>
     */
    public function widthsFor(int $width): array
    {
        $fitting = array_values(array_filter(self::WIDTHS, fn (int $target): bool => $target <= $width));

        return $fitting !== [] ? $fitting : [$width];
    }

    /** "products/abc.jpg" -> "products/variants/abc-640.webp" */
    private function variantPath(string $path, string $suffix, string $extension): string
    {
        $directory = pathinfo($path, PATHINFO_DIRNAME);
        $name = pathinfo($path, PATHINFO_FILENAME);
        $prefix = $directory === '.' ? '' : "$directory/";

        return "{$prefix}variants/{$name}-{$suffix}.{$extension}";
    }

    /**
     * Um WebP, PNG (APNG) ou GIF com mais de uma imagem. A loja so quer fotos
     * paradas: os uploads recusam-nos (MaxMegapixels, IncomingImage,
     * ConversationFile), porque o Imagick descodifica todas as imagens de
     * uma vez antes de o `decodeAnimation` as deitar fora, e cada uma cabe
     * no teto de megapixeis (revisao de seguranca de 2026-12-10). Le so os
     * cabecalhos: chega o inicio do ficheiro.
     */
    public static function isAnimated(string $bytes): bool
    {
        // WebP: so o formato estendido anima, e o VP8X e entao o primeiro
        // chunk, com a flag de animacao (0x02) no primeiro byte.
        if (str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            return substr($bytes, 12, 4) === 'VP8X' && strlen($bytes) > 20 && (ord($bytes[20]) & 0x02) !== 0;
        }

        // APNG: um chunk acTL antes do primeiro IDAT. Chunk a chunk (tamanho,
        // tipo, dados, CRC), para nao confundir com bytes dos dados.
        if (str_starts_with($bytes, "\x89PNG\r\n\x1A\n")) {
            $offset = 8;

            while ($offset + 8 <= strlen($bytes)) {
                /** @var array{1: int} $length */
                $length = unpack('N', substr($bytes, $offset, 4));
                $type = substr($bytes, $offset + 4, 4);

                if ($type === 'acTL') {
                    return true;
                }

                if ($type === 'IDAT') {
                    return false;
                }

                $offset += 12 + $length[1];
            }

            return false;
        }

        // GIF: a extensao de repeticao do Netscape so existe nos animados.
        if (str_starts_with($bytes, 'GIF8')) {
            return str_contains($bytes, 'NETSCAPE2.0') || str_contains($bytes, 'ANIMEXTS1.0');
        }

        return false;
    }

    /**
     * Imagick quando existe: trabalha fora do memory_limit do PHP, e uma foto
     * de telemovel de 6000 px descomprimida em GD sao uns 100 MB dentro dele.
     */
    private function manager(): ImageManager
    {
        // `strip`: os encoders de JPEG e WebP do Imagick so tiram os
        // metadados com ele ligado (por omissao vem desligado).
        // `decodeAnimation: false`: de um WebP ou GIF animado fica so a
        // primeira imagem, e as versoes reduzidas nao se fazem imagem a
        // imagem (revisao de seguranca de 2026-12-10; os uploads ja os
        // recusam, isto e para o que entrou antes ou por outro caminho).
        return new ImageManager(
            extension_loaded('imagick') ? new ImagickDriver : new GdDriver,
            decodeAnimation: false,
            strip: true,
        );
    }

    /**
     * O `strip` do Intervention nao chega ao PNG no Imagick (o encoder de PNG
     * nao o le). Aqui, direto no Imagick e para todos os formatos: sai tudo
     * menos o ICC. No GD a descodificacao ja deixou os metadados para tras.
     */
    private function withoutMetadata(ImageInterface $image): ImageInterface
    {
        $native = $image->core()->native();

        if ($native instanceof Imagick) {
            $profiles = $native->getImageProfiles('icc', true);
            $native->stripImage();

            if (isset($profiles['icc'])) {
                $native->profileImage('icc', $profiles['icc']);
            }
        }

        return $image;
    }
}
