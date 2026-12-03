<?php

namespace App\Email\Templates;

use App\Newsletter\NewsletterSections;
use Illuminate\Validation\ValidationException;

/**
 * Os layouts dos templates das automacoes: uma lista de seccoes de campanha
 * (as mesmas do editor das newsletters) e de blocos dinamicos, que a loja
 * preenche no envio (artigos do carrinho, botoes, etc.). O registo diz, por
 * template, o que e aceite, o que e obrigatorio e qual e o layout de origem
 * (o que o Blade de hoje mostra, pela mesma ordem).
 *
 * Um bloco dinamico grava-se so como ['type' => 'nome']. O rodape, a saida
 * da familia e o `back_in_stock.why` ficam sempre fora do layout.
 */
final class TemplateLayouts
{
    public const KEYS = [
        'abandoned_cart',
        'abandoned_payment',
        'browse_abandonment',
        'care_tips',
        'review_request',
        'win_back',
        'first_order_anniversary',
        'back_in_stock',
        'newsletter_welcome_1',
        'newsletter_welcome_2',
    ];

    public const MAX = 30;

    public const EMPTY = 'O layout não pode ficar vazio. Para voltar ao email de origem, manda layout: null.';

    private const SHOP_BUTTON = [
        'browse_abandonment',
        'first_order_anniversary',
        'newsletter_welcome_1',
        'newsletter_welcome_2',
        'win_back',
    ];

    private const LABELS = [
        'title' => 'Título',
        'intro' => 'Introdução',
        'outro' => 'Fecho',
        'cart_items' => 'Artigos do carrinho',
        'recover_button' => 'Botão para retomar a compra',
        'viewed_items' => 'Peças vistas',
        'product_button' => 'Botão para o produto',
        'review_button' => 'Botão para deixar a opinião',
        'shop_button' => 'Botão para a loja',
        'best_sellers' => 'Os mais vendidos',
    ];

    public static function supports(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    /**
     * @return array<string, array{required: bool, label: string}>
     */
    public static function blocks(string $key): array
    {
        if (! self::supports($key)) {
            return [];
        }

        $names = ['title', 'intro', 'outro'];
        $required = [];

        if (in_array($key, ['abandoned_cart', 'abandoned_payment'], true)) {
            $names = [...$names, 'cart_items', 'recover_button'];
            $required = ['cart_items', 'recover_button'];
        }

        if ($key === 'browse_abandonment') {
            $names[] = 'viewed_items';
        }

        if ($key === 'back_in_stock') {
            $names[] = 'product_button';
            $required[] = 'product_button';
        }

        if ($key === 'review_request') {
            $names[] = 'review_button';
            $required[] = 'review_button';
        }

        if (in_array($key, self::SHOP_BUTTON, true)) {
            $names[] = 'shop_button';
        }

        if ($key === 'newsletter_welcome_2') {
            $names[] = 'best_sellers';
        }

        $blocks = [];

        foreach ($names as $name) {
            $blocks[$name] = ['required' => in_array($name, $required, true), 'label' => self::LABELS[$name]];
        }

        return $blocks;
    }

    /**
     * Os tipos de seccao de campanha que o template aceita.
     *
     * @return list<string>
     */
    public static function sections(string $key): array
    {
        if (! self::supports($key)) {
            return [];
        }

        if ($key === 'review_request') {
            return array_values(array_diff(NewsletterSections::TYPES, ['coupon', 'products']));
        }

        if ($key === 'back_in_stock') {
            return ['heading', 'text', 'image', 'divider'];
        }

        return NewsletterSections::TYPES;
    }

    /**
     * O layout de origem, pela ordem do Blade de hoje. A nota dos precos
     * (parte do `cart_items`) segue os artigos, antes do botao.
     *
     * @return list<array{type: string}>
     */
    public static function default(string $key): array
    {
        $types = match ($key) {
            'abandoned_cart', 'abandoned_payment' => ['title', 'intro', 'cart_items', 'recover_button', 'outro'],
            'browse_abandonment' => ['title', 'intro', 'viewed_items', 'shop_button', 'outro'],
            'care_tips' => ['title', 'intro', 'outro'],
            'review_request' => ['title', 'intro', 'review_button', 'outro'],
            'win_back' => ['title', 'intro', 'shop_button', 'outro'],
            'first_order_anniversary' => ['title', 'intro', 'outro', 'shop_button'],
            'back_in_stock' => ['title', 'intro', 'product_button', 'outro'],
            'newsletter_welcome_1' => ['title', 'intro', 'shop_button', 'outro'],
            'newsletter_welcome_2' => ['title', 'intro', 'best_sellers', 'shop_button', 'outro'],
            default => [],
        };

        return array_map(static fn (string $type): array => ['type' => $type], $types);
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public static function clean(string $key, mixed $layout): array
    {
        if (! self::supports($key)) {
            throw ValidationException::withMessages(['layout' => 'Este template não aceita layout.']);
        }

        if (! is_array($layout)) {
            throw ValidationException::withMessages(['layout' => 'O layout tem de ser uma lista de secções.']);
        }

        // Um layout vazio seria um email sem corpo: tirar o layout e o null.
        if ($layout === []) {
            throw ValidationException::withMessages(['layout' => self::EMPTY]);
        }

        if (count($layout) > self::MAX) {
            throw ValidationException::withMessages(['layout' => 'Um layout tem no máximo '.self::MAX.' secções.']);
        }

        $blocks = self::blocks($key);
        $entries = array_values($layout);
        $seen = [];
        $sections = [];

        // As seccoes de campanha vao a validacao delas, com o indice do layout inteiro.
        foreach ($entries as $index => $entry) {
            $type = is_array($entry) ? ($entry['type'] ?? null) : null;

            if (is_string($type) && array_key_exists($type, self::LABELS)) {
                if (! array_key_exists($type, $blocks)) {
                    throw ValidationException::withMessages(['layout' => "O bloco «{$type}» não existe neste template."]);
                }

                if (isset($seen[$type])) {
                    throw ValidationException::withMessages(['layout' => "O bloco «{$type}» só pode aparecer uma vez."]);
                }

                $seen[$type] = true;

                continue;
            }

            $sections[$index] = $entry;
        }

        foreach ($blocks as $name => $block) {
            if ($block['required'] && ! isset($seen[$name])) {
                throw ValidationException::withMessages(['layout' => "Falta o bloco obrigatório «{$block['label']}»."]);
            }
        }

        $cleaned = self::cleanSections($sections, self::sections($key));
        $result = [];

        foreach ($entries as $index => $entry) {
            $result[] = array_key_exists($index, $cleaned) ? $cleaned[$index] : ['type' => $entry['type']];
        }

        self::validateVariables($key, $result);

        return $result;
    }

    /**
     * As variaveis nos textos das seccoes, pelas mesmas regras dos campos
     * (`EmailTemplates::cleanLayered`): so as do template, chavetas bem
     * fechadas e recursos curtos. Um `{{Nome}}` nunca chega ao cliente.
     *
     * @param  list<array<string, mixed>>  $layout
     *
     * @throws ValidationException
     */
    private static function validateVariables(string $key, array $layout): void
    {
        $allowed = array_keys(TemplateCatalog::get($key)->variables);
        $errors = [];

        foreach ($layout as $index => $entry) {
            foreach (self::prose($entry) as $field => [$text, $prefix]) {
                $path = "layout.{$index}.{$field}";

                try {
                    TemplateText::validate($text, $allowed, $path);
                } catch (ValidationException $e) {
                    $errors[$path] = $prefix.$e->errors()[$path][0];
                }
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * O que o dono escreveu numa seccao ja limpa (o que leva as variaveis no
     * envio), por campo, com o prefixo da coluna nas mensagens.
     *
     * @param  array<string, mixed>  $entry
     * @return array<string, array{0: string, 1: string}>
     */
    private static function prose(array $entry): array
    {
        $string = static fn (mixed $value): string => is_string($value) ? $value : '';

        $prose = match ($entry['type'] ?? null) {
            'heading' => ['text' => [$string($entry['text'] ?? null), '']],
            'text' => ['html' => [$string($entry['html'] ?? null), '']],
            'button' => ['label' => [$string($entry['label'] ?? null), '']],
            'coupon' => ['text' => [$string($entry['text'] ?? null), '']],
            default => [],
        };

        if (($entry['type'] ?? null) === 'columns' && is_array($entry['columns'] ?? null)) {
            foreach (array_values($entry['columns']) as $position => $column) {
                foreach (['title', 'text', 'button_label'] as $field) {
                    $prose["columns.{$position}.{$field}"] = [$string(is_array($column) ? ($column[$field] ?? null) : null), 'Coluna '.($position + 1).': '];
                }
            }
        }

        return $prose;
    }

    /**
     * Valida as seccoes de campanha mantendo o indice que tem no layout.
     *
     * @param  array<int, mixed>  $sections
     * @param  list<string>  $allowed
     * @return array<int, array<string, mixed>>
     *
     * @throws ValidationException
     */
    private static function cleanSections(array $sections, array $allowed): array
    {
        if ($sections === []) {
            return [];
        }

        $positions = array_keys($sections);

        try {
            $clean = NewsletterSections::cleanAllowed(array_values($sections), $allowed);
        } catch (ValidationException $e) {
            $errors = [];

            foreach ($e->errors() as $field => $messages) {
                // layout.N.campo: N e o indice entre as seccoes; volta ao do layout.
                $errors[(string) preg_replace_callback(
                    '/^layout\.(\d+)/',
                    static fn (array $m): string => 'layout.'.$positions[(int) $m[1]],
                    $field,
                )] = $messages[0];
            }

            throw ValidationException::withMessages($errors);
        }

        return array_combine($positions, $clean);
    }
}
