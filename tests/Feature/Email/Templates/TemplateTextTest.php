<?php

namespace Tests\Feature\Email\Templates;

use App\Email\Templates\TemplateText;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TemplateTextTest extends TestCase
{
    public function test_unknown_variable_and_unclosed_braces_are_field_errors(): void
    {
        $allowed = ['nome', 'encomenda'];

        TemplateText::validate('Olá {{nome}}, a {{encomenda|tua encomenda}} seguiu.', $allowed, 'intro');

        foreach ([
            'Olá {{xpto}}' => 'xpto',
            'Olá {{nome' => '{{',
            'Olá nome}}' => '{{',
            'Olá {{Nome}}' => '{{',
            'Olá {{nome|a|b}}' => '{{',
            'Olá {{nome|'.str_repeat('a', 41).'}}' => '40',
            "Olá {{nome|a\nb}}" => 'linha',
            "Olá {{nome|a\rb}}" => 'linha',
        ] as $text => $hint) {
            try {
                TemplateText::validate($text, $allowed, 'intro');
                $this->fail("Devia recusar: {$text}");
            } catch (ValidationException $e) {
                $this->assertSame(['intro'], array_keys($e->errors()), $text);
                $this->assertStringContainsString($hint, $e->errors()['intro'][0], $text);
            }
        }
    }

    public function test_values_are_escaped_and_never_become_bold(): void
    {
        $this->assertSame(
            '<p><strong>&lt;b&gt;**Zé**&lt;/b&gt;</strong></p>',
            TemplateText::html('**{{nome}}**', ['nome' => '<b>**Zé**</b>'], []),
        );

        // Um valor com linhas em branco nao abre paragrafos novos (nem fecha
        // o bloco HTML que o markdown do email deixa passar tal como esta).
        $this->assertSame(
            '<p>Olá a **b**</p>',
            TemplateText::html('Olá {{nome}}', ['nome' => "a\n\n**b**"], []),
        );
    }

    public function test_template_html_is_escaped(): void
    {
        $this->assertSame(
            '<p>&lt;script&gt;x&lt;/script&gt; <strong>&lt;b&gt;Zé&lt;/b&gt;</strong> &lt;b&gt;y&lt;/b&gt; &amp; &quot;z&quot;</p>',
            TemplateText::html('<script>x</script> **{{nome}}** <b>y</b> & "z"', ['nome' => '<b>Zé</b>'], []),
        );
    }

    public function test_paragraph_format(): void
    {
        $this->assertSame("<p>A<br>\nB</p>\n\n<p>C</p>", TemplateText::html("A\r\nB\n  \nC", [], []));
        $this->assertSame("<p>A</p>\n\n<p>B</p>", TemplateText::html("\n\nA\r\r\r\n\n B \n\n", [], []));
        $this->assertSame('', TemplateText::html(" \n \n", [], []));
        $this->assertSame(
            "<p>Obrigado,<br>\n12studio</p>",
            TemplateText::html("Obrigado,\n{{marca}}", ['marca' => '12studio'], []),
        );
    }

    public function test_plain_keeps_bold_markers_and_line_breaks(): void
    {
        $this->assertSame(
            "Olá <b>Zé</b>, a **2026-0042**.\n\nObrigado,\n12studio",
            TemplateText::plain(
                "Olá {{nome}}, a **{{encomenda}}**.\r\n \n\n\nObrigado,\n{{marca}}",
                ['nome' => '<b>Zé</b>', 'encomenda' => '2026-0042', 'marca' => '12studio'],
                [],
            ),
        );
    }

    public function test_inline_fallback_wins_over_catalog_fallback(): void
    {
        $fallbacks = ['nome' => 'cliente'];

        $this->assertSame('<p>Olá amigo</p>', TemplateText::html('Olá {{nome|amigo}}', ['nome' => '  '], $fallbacks));
        $this->assertSame('<p>Olá cliente</p>', TemplateText::html('Olá {{nome}}', ['nome' => ''], $fallbacks));
        $this->assertSame('<p>Olá Ana</p>', TemplateText::html('Olá {{nome|amigo}}', ['nome' => 'Ana'], $fallbacks));
        $this->assertSame('Olá amigo', TemplateText::plain('Olá {{nome|amigo}}', [], $fallbacks));
        $this->assertSame('Olá &lt;x&gt;', TemplateText::plain('Olá {{nome|&lt;x&gt;}}', [], $fallbacks));
        $this->assertSame('<p>Olá &amp;lt;x&amp;gt;</p>', TemplateText::html('Olá {{nome|&lt;x&gt;}}', [], $fallbacks));
        $this->assertSame('Olá', TemplateText::line('Olá {{marca}}', [], $fallbacks));
    }

    public function test_line_is_one_line_without_html(): void
    {
        $this->assertSame(
            'A tua encomenda <b>2026-0042</b> seguiu viagem',
            TemplateText::line(
                "A tua encomenda **{{encomenda}}**\r\n  seguiu viagem ",
                ['encomenda' => "<b>2026-0042</b>\n"],
                [],
            ),
        );
    }
}
