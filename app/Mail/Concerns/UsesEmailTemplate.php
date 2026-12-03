<?php

namespace App\Mail\Concerns;

use App\Automations\WinBackAutomation;
use App\Email\Locale\MailLocale;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplateProse;
use App\Email\Templates\TemplateText;
use Closure;
use InvalidArgumentException;

/**
 * Um Mailable cujo assunto, introducao e fecho vem do template (o gravado pelo
 * dono, ou o texto do catalogo, que e o de hoje). O resto fica no Blade.
 *
 * Le-se no envio (no worker, nao quando entra na fila) e sem cache: um email
 * ja na fila sai com o template que estiver gravado.
 */
trait UsesEmailTemplate
{
    use HasMailLocale;

    /** Antes do assunto, fora do template: o "[Teste] " do envio de teste. */
    public string $subjectPrefix = '';

    /** Na pre-visualizacao e no teste, os links levam so a loja (`link()`). */
    public bool $inertLinks = false;

    /**
     * So na pre-visualizacao de um texto por gravar (o template_save do MCP):
     * campo => texto proposto, por cima do que esta gravado. No envio fica
     * vazio.
     *
     * @var array<string, string>
     */
    public array $templateOverrides = [];

    /**
     * So na pre-visualizacao de um layout por gravar: o layout proposto, por
     * cima do gravado (`RendersTemplateLayout`). No envio fica null.
     *
     * @var list<array<string, mixed>>|null
     */
    public ?array $layoutOverride = null;

    /**
     * So na pre-visualizacao de um pedido para tirar o layout: o Blade de
     * hoje, mesmo com um layout gravado (ganha ao `layoutOverride`).
     */
    public bool $withoutLayout = false;

    /** A chave do `TemplateCatalog`. */
    abstract protected function templateKey(): string;

    /** A chave do template, para quem manda o email (a versao gravada vai para a caixa de saida). */
    public function emailTemplateKey(): string
    {
        return $this->templateKey();
    }

    /**
     * Os valores das variaveis deste envio.
     *
     * @return array<string, string>
     */
    abstract protected function templateValues(): array;

    /**
     * A lingua do template: a do email (`->locale()`), senao a de omissao. O
     * texto gravado e o por omissao sao os dessa lingua.
     */
    protected function templateLocale(): string
    {
        return $this->mailLocale();
    }

    /**
     * Os recursos das variaveis na lingua do email (o "cliente" de um nome
     * vazio e portugues).
     *
     * @return array<string, string>
     */
    protected function templateFallbacks(): array
    {
        return TemplateCatalog::fallbacks(TemplateCatalog::get($this->templateKey()), $this->templateLocale());
    }

    protected function templateSubject(string $field = 'subject'): string
    {
        return $this->subjectPrefix.TemplateText::line(
            $this->templateOverrides[$field] ?? app(EmailTemplates::class)->value($this->templateKey(), $field, $this->templateLocale()),
            $this->templateValues(),
            $this->templateFallbacks(),
        );
    }

    protected function templateHtml(string $field): string
    {
        return TemplateText::html(
            $this->templateOverrides[$field] ?? app(EmailTemplates::class)->value($this->templateKey(), $field, $this->templateLocale()),
            $this->templateValues(),
            $this->templateFallbacks(),
        );
    }

    /**
     * Os campos de texto para a vista (`{!! $intro !!}`), numa so leitura da
     * BD: HTML no email em HTML, texto simples na parte de texto.
     *
     * @return array<string, TemplateProse>
     */
    protected function templateProse(string ...$fields): array
    {
        $texts = [...app(EmailTemplates::class)->state($this->templateKey(), $this->templateLocale())['fields'], ...$this->templateOverrides];
        $values = $this->templateValues();
        $fallbacks = $this->templateFallbacks();
        $prose = [];

        foreach ($fields as $field) {
            $text = $texts[$field] ?? throw new InvalidArgumentException("O template {$this->templateKey()} não tem o campo {$field}.");

            $prose[$field] = new TemplateProse(
                TemplateText::html($text, $values, $fallbacks),
                TemplateText::plain($text, $values, $fallbacks),
            );
        }

        return $prose;
    }

    /**
     * O link, ou so o endereco da loja quando o email e uma pre-visualizacao
     * ou um teste: o APP_URL em portugues, a pagina inicial com o prefixo
     * (`/en`) noutra lingua, como a dos emails verdadeiros.
     */
    protected function link(string $url): string
    {
        if (! $this->inertLinks) {
            return $url;
        }

        $locale = $this->mailLocale();

        return MailLocale::isDefault($locale) ? (string) config('app.url') : WinBackAutomation::shopUrl($locale);
    }

    /**
     * A parte de texto do email, como sai no envio: para a pre-visualizacao
     * em texto simples.
     */
    public function textPart(): string
    {
        return $this->withLocale($this->locale, function (): string {
            $this->prepareMailableForDelivery();

            return (string) $this->markdownRenderer()->renderText(
                (string) $this->markdown,
                $this->textViewData($this->buildViewData()),
            );
        });
    }

    /**
     * A parte de texto leva o texto simples do template (com os `**`) e nao o
     * HTML, que o `strip_tags` do layout de texto deixaria sem negrito.
     *
     * @param  array<string, mixed>  $viewData
     * @return Closure
     */
    protected function buildMarkdownText($viewData)
    {
        return parent::buildMarkdownText($this->textViewData($viewData));
    }

    /**
     * Cada `TemplateProse` passa ao seu texto simples, escapado como um
     * `{{ }}`: o layout de texto passa tudo por `strip_tags` e o `renderText`
     * desfaz as entidades no fim, por isso um `<b>` escrito pelo dono chega
     * ao texto tal como esta.
     *
     * As seccoes de um layout (`entries`, do `RendersTemplateLayout`) levam o
     * seu texto no lugar do HTML, escapado da mesma maneira.
     *
     * @param  array<string, mixed>  $viewData
     * @return array<string, mixed>
     */
    private function textViewData(array $viewData): array
    {
        $viewData = array_map(
            fn (mixed $value): mixed => $value instanceof TemplateProse ? e($value->plain) : $value,
            $viewData,
        );

        if (isset($viewData['entries']) && is_array($viewData['entries'])) {
            $viewData['entries'] = array_map(
                fn (mixed $entry): mixed => is_array($entry) && isset($entry['text']) ? [...$entry, 'html' => e((string) $entry['text'])] : $entry,
                $viewData['entries'],
            );
        }

        return $viewData;
    }
}
