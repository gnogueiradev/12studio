<?php

namespace App\Email\Templates;

use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Mail\Markdown;
use Illuminate\View\FileViewFinder;
use Stringable;

/**
 * Uma introducao ou um fecho ja resolvidos, prontos para a vista de um email
 * markdown, onde aparecem como `{!! $intro !!}`, sozinhos na sua linha.
 *
 * A mesma vista desenha as duas partes do email e recebe os mesmos dados:
 * - no HTML, sai o `<p>` do `TemplateText::html`, que o CommonMark deixa
 *   como esta;
 * - no texto simples, sai o `TemplateText::plain` (com os `**`, como o
 *   markdown de hoje). Sai escapado, como um `{{ }}`: o layout de texto passa
 *   tudo por `strip_tags` e o `renderText` desfaz as entidades no fim, por
 *   isso um `<b>` escrito pelo dono chega ao texto tal como esta.
 */
final readonly class TemplateProse implements Htmlable, Stringable
{
    public function __construct(
        public string $html,
        public string $plain,
    ) {}

    public function toHtml(): string
    {
        return $this->html;
    }

    public function __toString(): string
    {
        return self::renderingText() ? e($this->plain) : $this->html;
    }

    /**
     * O `Markdown::renderText` aponta o namespace `mail` para os componentes
     * de texto enquanto desenha a vista (e o `render` para os de HTML).
     */
    private static function renderingText(): bool
    {
        $finder = app('view')->getFinder();

        if (! $finder instanceof FileViewFinder) {
            return false;
        }

        $hints = $finder->getHints()['mail'] ?? null;

        return is_array($hints) && array_values($hints) === array_values(app(Markdown::class)->textComponentPaths());
    }
}
