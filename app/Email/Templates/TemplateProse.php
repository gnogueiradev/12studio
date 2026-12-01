<?php

namespace App\Email\Templates;

use Illuminate\Contracts\Support\Htmlable;
use Stringable;

/**
 * Uma introducao ou um fecho ja resolvidos, prontos para a vista de um email
 * markdown, onde aparecem como `{!! $intro !!}`, sozinhos na sua linha.
 *
 * Na vista sai sempre o HTML (o `<p>` do `TemplateText::html`, que o CommonMark
 * deixa como esta). A parte de texto do email nao o usa: o
 * `UsesEmailTemplate::buildMarkdownText` troca-o antes pelo `plain` (com os
 * `**`, como o markdown de hoje).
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
        return $this->html;
    }
}
