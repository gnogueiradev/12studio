<?php

namespace Tests\Unit;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplateDefinition;
use App\Email\Templates\TemplateText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Os textos dos emails (`lang/{pt,es,en,fr}/emails.php`). Fora de `templates`
 * as quatro linguas tem as mesmas chaves; em `templates`, o es, o en e o fr
 * traduzem cada texto por omissao do catalogo (o portugues fica no
 * catalogo), com as variaveis do template e nada mais.
 */
class EmailTranslationsTest extends TestCase
{
    // O catalogo le o nome da loja das definicoes.
    use RefreshDatabase;

    private const LOCALES = ['pt', 'es', 'en', 'fr'];

    /**
     * @return array<string, array{string}>
     */
    public static function translated(): array
    {
        return ['es' => ['es'], 'en' => ['en'], 'fr' => ['fr']];
    }

    public function test_every_language_has_the_same_keys_outside_templates(): void
    {
        $reference = $this->keysOutsideTemplates('pt');

        foreach (array_slice(self::LOCALES, 1) as $locale) {
            $keys = $this->keysOutsideTemplates($locale);

            $this->assertSame([], array_values(array_diff($reference, $keys)), "Faltam chaves em lang/$locale/emails.php");
            $this->assertSame([], array_values(array_diff($keys, $reference)), "Chaves a mais em lang/$locale/emails.php");
        }
    }

    /**
     * Cada texto da moldura leva os mesmos `:marcadores` e o mesmo negrito
     * (`**`) nas quatro linguas: um marcador que falte deixa o email com o
     * buraco, um a mais aparece tal e qual ao cliente.
     */
    public function test_every_chrome_string_has_the_same_placeholders_and_bold_in_all_languages(): void
    {
        $portuguese = $this->chromeStrings('pt');
        $this->assertNotSame([], $portuguese);

        foreach (array_slice(self::LOCALES, 1) as $locale) {
            $strings = $this->chromeStrings($locale);

            foreach ($portuguese as $key => $text) {
                $translated = $strings[$key] ?? null;
                $this->assertIsString($translated, "Falta {$key} em lang/{$locale}/emails.php");

                $this->assertSame($this->placeholders($text), $this->placeholders($translated), "{$key} ({$locale}): marcadores diferentes do português");
                $this->assertSame(substr_count($text, '**'), substr_count($translated, '**'), "{$key} ({$locale}): negrito diferente do português");
            }
        }
    }

    public function test_portuguese_templates_stay_in_the_catalog(): void
    {
        $this->assertSame([], $this->lines('pt')['templates'] ?? null);
    }

    /**
     * Os recursos das variaveis (`variables.<nome>.fallback`): em portugues, os
     * do catalogo, que e de onde o portugues os le; noutras linguas, um texto
     * que nao esta vazio.
     */
    public function test_variable_fallbacks_match_the_catalog_in_portuguese(): void
    {
        $variables = $this->lines('pt')['variables'] ?? null;
        $this->assertIsArray($variables);
        $this->assertNotSame([], $variables);

        $catalog = [];
        foreach (TemplateCatalog::all() as $definition) {
            foreach ($definition->variables as $name => $variable) {
                $catalog[$name] = $variable['fallback'];
            }
        }

        foreach ($variables as $name => $variable) {
            $this->assertArrayHasKey($name, $catalog, "A variavel {$name} nao existe no catalogo.");
            $this->assertSame($catalog[$name], $variable['fallback'], "O recurso de {$name} difere do catalogo.");

            foreach (['es', 'en', 'fr'] as $locale) {
                $translated = $this->lines($locale)['variables'][$name]['fallback'] ?? null;
                $this->assertIsString($translated);
                $this->assertNotSame('', trim($translated), "variables.{$name}.fallback vazio em {$locale}");
            }
        }
    }

    #[DataProvider('translated')]
    public function test_every_catalog_default_is_translated(string $locale): void
    {
        $templates = $this->lines($locale)['templates'] ?? null;
        $this->assertIsArray($templates);

        $expected = [];

        foreach (TemplateCatalog::all() as $key => $definition) {
            foreach (array_keys($definition->defaults) as $field) {
                $expected[] = "{$key}.{$field}";
                $text = $templates[$key][$field] ?? null;

                $this->assertIsString($text, "Falta templates.{$key}.{$field} em lang/{$locale}/emails.php");
                $this->assertNotSame('', trim($text), "templates.{$key}.{$field} vazio em lang/{$locale}/emails.php");
            }
        }

        // Nada a mais: uma chave sem template (ou com o nome errado) nunca se le.
        $keys = array_keys(Arr::dot($templates));
        sort($expected);
        sort($keys);
        $this->assertSame($expected, $keys, "Chaves a mais em templates de lang/{$locale}/emails.php");
    }

    #[DataProvider('translated')]
    public function test_each_translation_uses_only_the_template_variables(string $locale): void
    {
        $templates = $this->lines($locale)['templates'];

        foreach (TemplateCatalog::all() as $key => $definition) {
            foreach ($definition->defaults as $field => $portuguese) {
                $text = (string) $templates[$key][$field];
                $where = "templates.{$key}.{$field} ({$locale})";

                try {
                    TemplateText::validate($text, array_keys($definition->variables), $field);
                } catch (ValidationException $e) {
                    $this->fail("{$where}: ".$e->errors()[$field][0]);
                }

                // As mesmas variaveis que o portugues e o mesmo negrito.
                $this->assertSame($this->variables($portuguese), $this->variables($text), "{$where}: variáveis diferentes do português");
                $this->assertSame(substr_count($portuguese, '**'), substr_count($text, '**'), "{$where}: negrito diferente do português");

                // Cabe no que o editor aceita, para se poder gravar tal como esta.
                if ($this->kind($definition, $field) === TemplateDefinition::KIND_LINE) {
                    $this->assertStringNotContainsString("\n", $text, $where);
                    $this->assertLessThanOrEqual(EmailTemplates::MAX_LINE, mb_strlen($text), $where);
                } else {
                    $this->assertLessThanOrEqual(EmailTemplates::MAX_TEXT, mb_strlen($text), $where);
                }
            }
        }
    }

    /**
     * @return array<mixed>
     */
    private function lines(string $locale): array
    {
        $this->assertFileExists(lang_path("$locale/emails.php"));

        return require lang_path("$locale/emails.php");
    }

    /**
     * @return array<int, string>
     */
    private function keysOutsideTemplates(string $locale): array
    {
        $lines = $this->lines($locale);
        $this->assertArrayHasKey('templates', $lines);
        unset($lines['templates']);

        $keys = array_keys(Arr::dot($lines));
        sort($keys);

        return $keys;
    }

    /**
     * Os textos de fora de `templates`, com a chave "pontuada".
     *
     * @return array<string, string>
     */
    private function chromeStrings(string $locale): array
    {
        $lines = $this->lines($locale);
        unset($lines['templates']);

        return array_filter(Arr::dot($lines), is_string(...));
    }

    /**
     * Os `:marcadores` do Laravel de um texto, por ordem alfabetica.
     *
     * @return list<string>
     */
    private function placeholders(string $text): array
    {
        preg_match_all('/:[A-Za-z_][A-Za-z0-9_]*/', $text, $matches);
        $placeholders = $matches[0];
        sort($placeholders);

        return $placeholders;
    }

    /**
     * As variaveis usadas, cada uma com o seu recurso, por ordem alfabetica.
     *
     * @return list<string>
     */
    private function variables(string $text): array
    {
        preg_match_all('/\{\{[^{}]*\}\}/', $text, $matches);
        $variables = array_values(array_unique($matches[0]));
        sort($variables);

        return $variables;
    }

    private function kind(TemplateDefinition $definition, string $field): string
    {
        foreach ($definition->fields as $candidate) {
            if ($candidate['name'] === $field) {
                return $candidate['kind'];
            }
        }

        $this->fail("O template {$definition->key} não tem o campo {$field}.");
    }
}
