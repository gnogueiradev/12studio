<?php

namespace App\Mail\Concerns;

use App\Email\Sections\SectionRenderer;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateLayouts;
use App\Email\Templates\TemplateText;
use Closure;
use Illuminate\Mail\Mailables\Content;

/**
 * Um email de automacao que pode sair pelo layout do seu template: as seccoes
 * das campanhas (pelo `SectionRenderer`, com as variaveis do template) e os
 * blocos dinamicos (os partials `mail.automations.blocks.*`, os mesmos do
 * Blade de hoje), pela ordem gravada. Vai com o `UsesEmailTemplate`.
 *
 * Sem layout na lingua do envio (nem `layoutOverride`), com `withoutLayout`,
 * ou com um layout que nada mostra, sai o Blade de hoje, tal e qual. O rodape, a saida da
 * familia e o `back_in_stock.why` ficam sempre fora do layout (a vista `mail.automations.layout` poe-nos no fim).
 *
 * Os blocos usam os links que o email ja da a vista (o `link()`, inerte na
 * pre-visualizacao). As seccoes levam os links absolutos que escreveram, como
 * nas campanhas.
 */
trait RendersTemplateLayout
{
    /**
     * Os dados de cada bloco dinamico para a sua vista, por cima do `with`
     * do email (que o `@include` ja herda): o titulo traduzido, o rotulo de um
     * botao. Um bloco sem nada a mais pode faltar.
     *
     * @return array<string, array<string, mixed>>
     */
    abstract protected function layoutBlocks(): array;

    /**
     * O conteudo do email: pelo layout, se houver um, senao pelo Blade de hoje.
     *
     * @param  array<string, mixed>  $with
     */
    protected function layoutContent(string $fallbackView, array $with): Content
    {
        $layout = $this->templateLayout();

        if ($layout === null) {
            return new Content(markdown: $fallbackView, with: $with);
        }

        $key = $this->templateKey();
        $entries = $this->layoutEntries($key, $layout);

        // Nada para mostrar (um layout vazio, ou so seccoes que morreram: a
        // imagem apagada, o cupao que deixou de servir): o email de hoje, nunca
        // um sem corpo.
        if ($entries === []) {
            return new Content(markdown: $fallbackView, with: $with);
        }

        return new Content(
            markdown: 'mail.automations.layout',
            with: [
                ...$with,
                'entries' => $entries,
                // O CSS que empilha as colunas, so quando ha colunas.
                'head' => in_array('columns', array_column($entries, 'type'), true) ? SectionRenderer::COLUMNS_CSS : '',
                'layoutKey' => $key,
            ],
        );
    }

    /**
     * O layout a usar: o proposto (pre-visualizacao), ou o gravado na lingua
     * exata do envio. Um layout gravado so em portugues nao chega ao ingles.
     *
     * @return list<array<string, mixed>>|null
     */
    private function templateLayout(): ?array
    {
        $key = $this->templateKey();

        if (! TemplateLayouts::supports($key) || $this->withoutLayout) {
            return null;
        }

        return $this->layoutOverride ?? app(EmailTemplates::class)->state($key, $this->templateLocale())['layout'];
    }

    /**
     * Cada entrada ja pronta para a vista: `{type, html, text}` numa seccao,
     * `{type, block, data}` num bloco. O que o template nao aceita (gravado a
     * mao, ou de outro template) e o que nao tem nada para mostrar (um cupao
     * que deixou de servir) saem.
     *
     * @param  array<int, mixed>  $layout
     * @return list<array<string, mixed>>
     */
    private function layoutEntries(string $key, array $layout): array
    {
        $blocks = TemplateLayouts::blocks($key);
        $allowed = TemplateLayouts::sections($key);
        $sections = array_values(array_filter(
            $layout,
            fn (mixed $entry): bool => is_array($entry) && in_array($entry['type'] ?? null, $allowed, true),
        ));

        $renderer = app(SectionRenderer::class);
        $products = $renderer->products($sections);
        $data = $this->layoutBlocks();
        $entries = [];

        foreach ($layout as $entry) {
            $type = is_array($entry) ? ($entry['type'] ?? null) : null;

            if (is_string($type) && array_key_exists($type, $blocks)) {
                $entries[] = ['type' => $type, 'block' => str_replace('_', '-', $type), 'data' => $data[$type] ?? []];

                continue;
            }

            if (! is_array($entry) || ! in_array($type, $allowed, true)) {
                continue;
            }

            $rendered = $renderer->render($entry, $this->templateLocale(), $products, $this->sectionProse($type === 'text'));

            if ($rendered !== null) {
                $entries[] = ['type' => $type, ...$rendered];
            }
        }

        return $entries;
    }

    /**
     * As variaveis do template no que o dono escreveu numa seccao. O texto de
     * uma seccao `text` ja e HTML: o valor entra escapado (um nome `<b>` fica
     * texto). Nas outras o renderizador escapa tudo no fim: o valor entra tal
     * como e, para um `O'Neil` nao sair escapado duas vezes.
     */
    private function sectionProse(bool $html): Closure
    {
        $values = $this->templateValues();
        $fallbacks = $this->templateFallbacks();

        return fn (string $text): string => TemplateText::variables($text, $values, $fallbacks, $html);
    }
}
