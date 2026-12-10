<?php

namespace App\Rules;

use App\Images\ImageVariants;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Um ficheiro de uma conversa: a extensao tem de estar na lista e o conteudo
 * tem de bater com ela (os primeiros bytes). Um ".stl" que e um script, ou um
 * ".jpg" que e outra coisa, nao entra. SVG nunca: pode levar <script>.
 *
 *   3MF  zip ("PK\3\4")
 *   STL  binario: 84 + 50 * n bytes (n no offset 80); ou texto a comecar por "solid"
 *   OBJ  texto em que cada linha e um comentario ("#", mas nunca "#!") ou
 *        comeca por uma palavra do formato ("v", "f", "o", "mtllib"...), e
 *        sem "<" (revisao de seguranca de 2026-12-10: antes bastava nao ter
 *        bytes nulos, e um script com shebang ou uma pagina HTML entravam
 *        como ".obj")
 *   STEP texto a comecar por "ISO-10303-21"
 *   JPG, PNG, WebP e PDF pela assinatura de cada um; as imagens paradas e
 *        dentro do teto de megapixeis, porque a loja as reencoda para lhes
 *        tirar o EXIF/GPS (ConversationService; revisao de seguranca de
 *        2026-12-10)
 */
class ConversationFile implements ValidationRule
{
    public const EXTENSIONS = ['stl', '3mf', 'obj', 'step', 'stp', 'jpg', 'jpeg', 'png', 'webp', 'pdf'];

    /** As que a loja reencoda ao chegar, para tirar os metadados. */
    public const IMAGE_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp'];

    /** Por ficheiro (cabe no upload_max_filesize do docker/php.ini). */
    public const MAX_KB = 20 * 1024;

    /** Todos juntos (cabe no post_max_size, com folga para os campos). */
    public const MAX_TOTAL_KB = 20 * 1024;

    public const MAX_FILES = 3;

    /**
     * O que um cliente pode juntar a uma conversa, ao todo, e o que todos os
     * clientes juntos podem enviar num dia (segunda ronda da revisao de
     * seguranca de 2026-11-27): sem isto, respostas com 20 MB de anexos
     * enchiam o disco da BD e a loja parava. Ver ConversationService.
     */
    public const MAX_CONVERSATION_KB = 60 * 1024;

    public const MAX_DAILY_KB = 2 * 1024 * 1024;

    /**
     * As palavras com que uma linha de um OBJ pode comecar (Wavefront OBJ,
     * geometria, agrupamento, materiais e curvas/superficies livres).
     */
    private const OBJ_KEYWORDS = [
        'v', 'vt', 'vn', 'vp', 'f', 'l', 'p', 'g', 'o', 's', 'mg', 'mtllib', 'usemtl', 'maplib', 'usemap',
        'cstype', 'deg', 'bmat', 'step', 'curv', 'curv2', 'surf', 'parm', 'trim', 'hole', 'scrv', 'sp', 'end',
        'con', 'bevel', 'c_interp', 'd_interp', 'lod', 'shadow_obj', 'trace_obj', 'ctech', 'stech', 'call', 'csh',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile || ! $value->isValid()) {
            $fail(__('validation.uploaded', ['attribute' => $attribute]));

            return;
        }

        $extension = strtolower($value->getClientOriginalExtension());

        if (! in_array($extension, self::EXTENSIONS, true) || ! $this->matches($extension, $value)) {
            $fail(trans('store.conversation.file_type'));

            return;
        }

        if (in_array($extension, self::IMAGE_EXTENSIONS, true) && ! $this->isStillImage($value)) {
            $fail(trans('store.conversation.file_type'));
        }
    }

    private function matches(string $extension, UploadedFile $file): bool
    {
        $path = $file->getRealPath();

        if ($path === false) {
            return false;
        }

        $head = (string) file_get_contents($path, false, null, 0, 1024);
        $size = (int) $file->getSize();

        return match ($extension) {
            '3mf' => str_starts_with($head, "PK\x03\x04"),
            'stl' => $this->isStl($head, $size),
            'obj' => $this->isObj($head),
            'step', 'stp' => str_starts_with(ltrim($head), 'ISO-10303-21'),
            'jpg', 'jpeg' => str_starts_with($head, "\xFF\xD8\xFF"),
            'png' => str_starts_with($head, "\x89PNG\r\n\x1A\n"),
            'webp' => str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP',
            'pdf' => str_starts_with($head, '%PDF-'),
            default => false,
        };
    }

    /**
     * Os primeiros 1024 bytes tem de se ler como OBJ, linha a linha. Um
     * ficheiro so servido como download nao corre, mas o que a loja guarda
     * tem de ser o que diz ser: um "#!/usr/bin/env node" ou um "<script>"
     * com extensao .obj ficam a porta.
     */
    private function isObj(string $head): bool
    {
        if ($head === '' || str_contains($head, "\0") || str_contains($head, '<')) {
            return false;
        }

        $truncated = strlen($head) >= 1024;

        if (str_starts_with($head, "\xEF\xBB\xBF")) {
            $head = substr($head, 3);
        }

        $lines = preg_split('/\r\n|\r|\n/', $head) ?: [];

        // A ultima linha pode vir cortada a meio pelos 1024 bytes.
        if ($truncated && count($lines) > 1) {
            array_pop($lines);
        }

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            if (str_starts_with($line, '#')) {
                if (str_starts_with($line, '#!')) {
                    return false;
                }

                continue;
            }

            if (preg_match('/^([a-z_][a-z0-9_]*)(?:\s|$)/', $line, $match) !== 1
                || ! in_array($match[1], self::OBJ_KEYWORDS, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Uma imagem que o Imagick pode descodificar sem rebentar: as dimensoes
     * dentro do teto de megapixeis (poucos MB de PNG descomprimem para GB) e
     * uma imagem so (os animados descodificam-se todos de uma vez).
     */
    private function isStillImage(UploadedFile $file): bool
    {
        $path = (string) $file->getRealPath();
        $size = @getimagesize($path);

        if ($size === false) {
            return false;
        }

        $max = (float) config('mcp.images.max_megapixels');

        if ($max * 1_000_000 < $size[0] * $size[1]) {
            return false;
        }

        return ! ImageVariants::isAnimated((string) file_get_contents($path, false, null, 0, 256 * 1024));
    }

    private function isStl(string $head, int $size): bool
    {
        if (str_starts_with(ltrim($head), 'solid') && ! str_contains($head, "\0")) {
            return true;
        }

        if ($size < 84 || strlen($head) < 84) {
            return false;
        }

        /** @var array{1: int} $count */
        $count = unpack('V', substr($head, 80, 4));

        return $size === 84 + 50 * $count[1];
    }
}
