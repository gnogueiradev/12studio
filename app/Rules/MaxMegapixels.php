<?php

namespace App\Rules;

use App\Images\ImageVariants;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * O mesmo teto de megapixeis do IncomingImage (MCP), para os uploads do
 * backoffice. Poucos MB de PNG podem descomprimir para varios GB no job das
 * versoes reduzidas, e o `max:5120` so ve o tamanho do ficheiro (pen testing
 * de 2026-12-09).
 *
 * Tambem recusa imagens animadas (WebP, APNG, GIF): cada imagem cabe no
 * teto, mas o Imagick descodifica-as todas (revisao de seguranca de
 * 2026-12-10, ver ImageVariants::isAnimated).
 */
class MaxMegapixels implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $size = @getimagesize($value->getRealPath());

        if ($size === false) {
            return; // a regra `image` ja recusa o que nao e imagem
        }

        $max = (float) config('mcp.images.max_megapixels');

        if ($max * 1_000_000 < $size[0] * $size[1]) {
            $fail("A imagem tem {$size[0]}×{$size[1]} px: passa do máximo de {$max} megapíxeis.");

            return;
        }

        if (ImageVariants::isAnimated((string) file_get_contents($value->getRealPath(), false, null, 0, 256 * 1024))) {
            $fail('A imagem é animada: só se aceitam imagens paradas.');
        }
    }
}
