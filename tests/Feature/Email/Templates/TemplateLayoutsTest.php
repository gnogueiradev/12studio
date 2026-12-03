<?php

namespace Tests\Feature\Email\Templates;

use App\Email\Templates\TemplateLayouts;
use App\Models\PromoCode;
use App\Newsletter\NewsletterSections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class TemplateLayoutsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  list<array<string, mixed>>  $layout
     * @return array<string, array<int, string>>
     */
    private function errors(string $key, array $layout): array
    {
        try {
            TemplateLayouts::clean($key, $layout);
        } catch (ValidationException $e) {
            return $e->errors();
        }

        $this->fail('O layout devia ter sido recusado.');
    }

    public function test_default_layout_of_every_template_is_valid(): void
    {
        foreach (TemplateLayouts::KEYS as $key) {
            $default = TemplateLayouts::default($key);

            $this->assertNotEmpty($default, $key);
            $this->assertSame($default, TemplateLayouts::clean($key, $default), $key);
        }
    }

    public function test_missing_required_block_is_rejected(): void
    {
        $errors = $this->errors('abandoned_cart', [['type' => 'title'], ['type' => 'cart_items']]);

        $this->assertSame('Falta o bloco obrigatório «Botão para retomar a compra».', $errors['layout'][0]);
    }

    public function test_block_from_another_template_is_rejected(): void
    {
        $errors = $this->errors('win_back', [['type' => 'cart_items']]);

        $this->assertSame('O bloco «cart_items» não existe neste template.', $errors['layout'][0]);
    }

    public function test_duplicate_block_is_rejected(): void
    {
        $errors = $this->errors('win_back', [['type' => 'intro'], ['type' => 'intro']]);

        $this->assertSame('O bloco «intro» só pode aparecer uma vez.', $errors['layout'][0]);
    }

    public function test_review_request_refuses_coupon_and_products(): void
    {
        $errors = $this->errors('review_request', [
            ['type' => 'review_button'],
            ['type' => 'coupon', 'code' => 'X'],
            ['type' => 'products', 'product_ids' => [1]],
        ]);

        $this->assertSame('Este bloco não serve neste template.', $errors['layout.1.type'][0]);
        $this->assertSame('Este bloco não serve neste template.', $errors['layout.2.type'][0]);
    }

    public function test_back_in_stock_refuses_button(): void
    {
        $errors = $this->errors('back_in_stock', [
            ['type' => 'product_button'],
            ['type' => 'button', 'label' => 'Ver', 'url' => '/x'],
        ]);

        $this->assertArrayHasKey('layout.1.type', $errors);
    }

    public function test_win_back_accepts_coupon(): void
    {
        PromoCode::factory()->create(['code' => 'VOLTA10', 'expires_at' => now()->addWeek()]);

        $layout = TemplateLayouts::clean('win_back', [
            ['type' => 'intro', 'extra' => 'fora'],
            ['type' => 'coupon', 'code' => ' volta10 ', 'text' => 'Para ti'],
            ['type' => 'shop_button'],
        ]);

        $this->assertSame([
            ['type' => 'intro'],
            ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Para ti'],
            ['type' => 'shop_button'],
        ], $layout);
    }

    public function test_unsupported_template_refuses_layout(): void
    {
        $errors = $this->errors('order_confirmation', [['type' => 'title']]);

        $this->assertSame('Este template não aceita layout.', $errors['layout'][0]);
    }

    public function test_thirty_one_entries_are_rejected(): void
    {
        $errors = $this->errors('care_tips', array_fill(0, 31, ['type' => 'divider']));

        $this->assertSame('Um layout tem no máximo 30 secções.', $errors['layout'][0]);
    }

    public function test_text_section_is_purified(): void
    {
        $layout = TemplateLayouts::clean('care_tips', [
            ['type' => 'text', 'html' => '<p>Olá</p><script>alert(1)</script>'],
        ]);

        $this->assertStringNotContainsString('script', $layout[0]['html']);
        $this->assertStringContainsString('Olá', $layout[0]['html']);
    }

    public function test_an_empty_layout_is_rejected(): void
    {
        foreach (['care_tips', 'win_back', 'abandoned_cart'] as $key) {
            $errors = $this->errors($key, []);

            $this->assertSame('O layout não pode ficar vazio. Para voltar ao email de origem, manda layout: null.', $errors['layout'][0], $key);
            $this->assertDoesNotMatchRegularExpression('/campanha|newsletter/i', $errors['layout'][0]);
        }
    }

    public function test_a_layout_that_is_not_a_list_or_an_entry_that_is_not_an_object_is_rejected(): void
    {
        try {
            TemplateLayouts::clean('win_back', 'title');
            $this->fail('O layout devia ter sido recusado.');
        } catch (ValidationException $e) {
            $this->assertSame('O layout tem de ser uma lista de secções.', $e->errors()['layout'][0]);
        }

        $errors = $this->errors('win_back', [['type' => 'title'], 'intro', 7]);

        $this->assertSame('Este tipo de secção não existe.', $errors['layout.1.type'][0]);
        $this->assertSame('Este tipo de secção não existe.', $errors['layout.2.type'][0]);
    }

    public function test_an_unknown_variable_in_a_section_is_rejected(): void
    {
        $errors = $this->errors('win_back', [
            ['type' => 'heading', 'text' => 'Olá {{encomenda}}'],
            ['type' => 'columns', 'columns' => [['title' => 'Um'], ['title' => 'Para {{desconto}}']]],
            ['type' => 'button', 'label' => 'Volta, {{nome}}', 'url' => '/loja'],
        ]);

        $this->assertSame('A variável {{encomenda}} não existe neste email. Usa uma das da lista.', $errors['layout.0.text'][0]);
        $this->assertSame('Coluna 2: A variável {{desconto}} não existe neste email. Usa uma das da lista.', $errors['layout.1.columns.1.title'][0]);
        $this->assertArrayNotHasKey('layout.2.label', $errors);
    }

    public function test_malformed_braces_in_a_section_are_rejected(): void
    {
        PromoCode::factory()->create(['code' => 'VOLTA10', 'expires_at' => now()->addWeek()]);

        $errors = $this->errors('win_back', [
            ['type' => 'heading', 'text' => 'Olá {{ nome'],
            ['type' => 'text', 'html' => '<p>Olá {{Nome}}</p>'],
            ['type' => 'button', 'label' => 'Olá {{ nome }}', 'url' => '/loja'],
            ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Para {{nome|'.str_repeat('a', 41).'}}'],
            ['type' => 'columns', 'columns' => [['text' => 'Um {{nome'], ['title' => 'Dois', 'button_label' => '{{nome}', 'button_url' => '/x']]],
        ]);

        $malformed = 'Há chavetas por fechar ou mal escritas. Uma variável escreve-se {{nome}} ou {{nome|texto de recurso}}.';
        $this->assertSame($malformed, $errors['layout.0.text'][0]);
        $this->assertSame($malformed, $errors['layout.1.html'][0]);
        $this->assertSame($malformed, $errors['layout.2.label'][0]);
        $this->assertSame('O texto de recurso de {{nome}} tem no máximo 40 caracteres.', $errors['layout.3.text'][0]);
        $this->assertSame('Coluna 1: '.$malformed, $errors['layout.4.columns.0.text'][0]);
        $this->assertSame('Coluna 2: '.$malformed, $errors['layout.4.columns.1.button_label'][0]);
    }

    public function test_valid_variables_with_fallbacks_are_accepted(): void
    {
        PromoCode::factory()->create(['code' => 'VOLTA10', 'expires_at' => now()->addWeek()]);

        $layout = [
            ['type' => 'heading', 'text' => 'Olá {{nome|amigo}}'],
            ['type' => 'text', 'html' => '<p>A {{marca}} tem saudades, {{nome|amigo}}.</p>'],
            ['type' => 'button', 'label' => 'Volta, {{nome|amigo}}', 'url' => '/loja'],
            ['type' => 'coupon', 'code' => 'VOLTA10', 'text' => 'Para {{nome}}'],
            ['type' => 'columns', 'columns' => [
                ['title' => '{{nome|tu}}', 'text' => 'Da {{marca}}'],
                ['title' => 'Dois', 'button_label' => 'Ver {{marca}}', 'button_url' => '/x'],
            ]],
        ];

        $clean = TemplateLayouts::clean('win_back', $layout);

        $this->assertSame('Olá {{nome|amigo}}', $clean[0]['text']);
        $this->assertSame('Volta, {{nome|amigo}}', $clean[2]['label']);
        $this->assertSame('Ver {{marca}}', $clean[4]['columns'][1]['button_label']);
    }

    public function test_a_personal_code_says_so_by_the_reason_and_campaigns_keep_their_message(): void
    {
        $personal = PromoCode::factory()->create(['email' => 'ana@exemplo.pt'])->code;
        $coupon = ['type' => 'coupon', 'code' => $personal];

        $this->assertSame('Este código é pessoal: só servem códigos públicos.', $this->errors('win_back', [$coupon])['layout.0.code'][0]);

        try {
            NewsletterSections::clean([$coupon]);
            $this->fail('O cupão pessoal devia ter sido recusado.');
        } catch (ValidationException $e) {
            $this->assertSame('Este código é pessoal: a newsletter só leva códigos públicos.', $e->errors()['sections.0.code'][0]);
        }

        // Outro motivo fica com a mensagem do validador, nos dois caminhos.
        $this->assertSame('Este código não existe.', $this->errors('win_back', [['type' => 'coupon', 'code' => 'NAOHA']])['layout.0.code'][0]);
    }

    public function test_section_errors_use_the_layout_index_and_neutral_messages(): void
    {
        $personal = PromoCode::factory()->create(['email' => 'ana@exemplo.pt'])->code;

        $errors = $this->errors('win_back', [
            ['type' => 'title'],
            ['type' => 'heading', 'text' => ''],
            ['type' => 'shop_button'],
            ['type' => 'nope'],
            ['type' => 'coupon', 'code' => $personal],
            ['type' => 'button', 'label' => '', 'url' => 'x'],
            ['type' => 'image', 'media_id' => 999],
            ['type' => 'products', 'product_ids' => []],
            ['type' => 'columns', 'columns' => []],
        ]);

        foreach (['layout.1.text', 'layout.3.type', 'layout.4.code', 'layout.5.label', 'layout.6.media_id', 'layout.7.product_ids', 'layout.8.columns'] as $field) {
            $this->assertArrayHasKey($field, $errors);
        }

        foreach ($errors as $messages) {
            $this->assertDoesNotMatchRegularExpression('/campanha|newsletter/i', $messages[0]);
        }
    }
}
