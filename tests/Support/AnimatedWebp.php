<?php

namespace Tests\Support;

/**
 * Um WebP animado pequeno, montado a mao a partir de um WebP parado do GD:
 * VP8X com a flag de animacao, ANIM e duas imagens (ANMF) com o mesmo VP8.
 */
final class AnimatedWebp
{
    public static function make(int $width = 64, int $height = 64, int $frames = 2): string
    {
        $image = imagecreatetruecolor($width, $height);
        ob_start();
        imagewebp($image, null, 80);
        $still = (string) ob_get_clean();

        // Os chunks do WebP parado (o VP8 ou VP8L) depois do cabecalho RIFF.
        $bitstream = substr($still, 12);

        $uint24 = fn (int $value): string => substr(pack('V', $value), 0, 3);
        $chunk = function (string $fourcc, string $payload): string {
            $data = $fourcc.pack('V', strlen($payload)).$payload;

            return strlen($payload) % 2 === 1 ? $data."\0" : $data;
        };

        $body = $chunk('VP8X', chr(0x02)."\0\0\0".$uint24($width - 1).$uint24($height - 1))
            .$chunk('ANIM', pack('V', 0).pack('v', 0));

        for ($i = 0; $i < $frames; $i++) {
            $body .= $chunk('ANMF', $uint24(0).$uint24(0).$uint24($width - 1).$uint24($height - 1).$uint24(100)."\0".$bitstream);
        }

        return 'RIFF'.pack('V', 4 + strlen($body)).'WEBP'.$body;
    }
}
