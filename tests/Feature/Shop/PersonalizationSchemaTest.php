<?php

namespace Tests\Feature\Shop;

use App\Models\Product;
use App\Shop\Personalization\PersonalizationSchema;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * As regras e a normalizacao dos campos de personalizacao de um produto.
 * Precisa da aplicacao arrancada (factory e Validator), por isso e Feature.
 */
class PersonalizationSchemaTest extends TestCase
{
    /** @param  array<string, mixed>  $data */
    private function validator(array $data): \Illuminate\Validation\Validator
    {
        $v = Validator::make($data, PersonalizationSchema::rules());
        $v->after(fn ($v) => PersonalizationSchema::after($v, $v->getData()));

        return $v;
    }

    public function test_normalize_generates_keys_from_labels_and_keeps_them_unique(): void
    {
        $out = PersonalizationSchema::normalize([
            ['label' => 'Nome a gravar', 'type' => 'text'],
            ['label' => 'Nome a gravar', 'type' => 'text'],
        ], []);

        $this->assertSame(['nome_a_gravar', 'nome_a_gravar_2'], array_column($out, 'key'));
    }

    public function test_normalize_keeps_an_existing_key_when_the_label_matches_and_no_key_is_sent(): void
    {
        $existing = [['key' => 'nome', 'label' => 'Nome', 'type' => 'text']];

        $out = PersonalizationSchema::normalize([['label' => 'Nome', 'type' => 'text', 'maxLength' => 12]], $existing);

        $this->assertSame('nome', $out[0]['key']);
        $this->assertSame(12, $out[0]['maxLength']);
    }

    public function test_normalize_carries_translations_by_key_and_by_option_value(): void
    {
        $existing = [['key' => 'letra', 'label' => 'Letra', 'label_i18n' => ['en' => 'Font'], 'type' => 'choice',
            'options' => [['value' => 'Redonda', 'label_i18n' => ['en' => 'Rounded']], ['value' => 'Reta', 'label_i18n' => []]]]];

        $out = PersonalizationSchema::normalize([['key' => 'letra', 'label' => 'Letra', 'type' => 'choice',
            'options' => [['value' => 'Redonda'], ['value' => 'Manuscrita']]]], $existing);

        $this->assertSame(['en' => 'Font'], $out[0]['label_i18n']);
        $this->assertSame(['en' => 'Rounded'], $out[0]['options'][0]['label_i18n']);
        $this->assertSame([], $out[0]['options'][1]['label_i18n']);
    }

    public function test_normalize_applies_default_lengths_and_drops_options_from_non_choice(): void
    {
        $out = PersonalizationSchema::normalize([
            ['label' => 'Nome', 'type' => 'text', 'options' => [['value' => 'x']], 'lixo' => 1],
            ['label' => 'Nota', 'type' => 'note'],
        ], []);

        $this->assertSame(40, $out[0]['maxLength']);
        $this->assertArrayNotHasKey('options', $out[0]);
        $this->assertArrayNotHasKey('lixo', $out[0]);
        $this->assertSame(200, $out[1]['maxLength']);
    }

    public function test_fields_reads_legacy_fields_as_text(): void
    {
        $product = Product::factory()->make(['personalization_fields' => [['key' => 'nome', 'label' => 'Nome']]]);

        $this->assertSame('text', PersonalizationSchema::fields($product)[0]['type']);
    }

    public function test_fields_drops_broken_items_and_unknown_types_become_text(): void
    {
        $product = Product::factory()->make(['personalization_fields' => [
            'lixo',
            ['label' => 'sem chave'],
            ['key' => 'a', 'label' => 'A', 'type' => 'estranho'],
            ['key' => 'b', 'label' => 'B', 'type' => 'choice', 'options' => [['value' => 'x'], 'mau', ['value' => '']]],
        ]]);

        $fields = PersonalizationSchema::fields($product);

        $this->assertCount(2, $fields);
        $this->assertSame('text', $fields[0]['type']);
        $this->assertSame([['value' => 'x', 'label_i18n' => []]], $fields[1]['options']);
    }

    public function test_rejects_a_surcharge_when_every_field_is_a_note(): void
    {
        $v = $this->validator([
            'personalization_fields' => [['label' => 'Nota', 'type' => 'note']],
            'personalization_surcharge' => '3',
        ]);

        $this->assertTrue($v->fails());
        $this->assertTrue($v->errors()->has('personalization_surcharge'));
    }

    public function test_accepts_a_surcharge_when_a_field_is_not_a_note(): void
    {
        $v = $this->validator([
            'personalization_fields' => [['label' => 'Nota', 'type' => 'note'], ['label' => 'Nome', 'type' => 'text']],
            'personalization_surcharge' => '3',
        ]);

        $this->assertFalse($v->fails());
    }

    public function test_rejects_repeated_sent_keys(): void
    {
        $v = $this->validator(['personalization_fields' => [
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
            ['key' => 'nome', 'label' => 'Outro', 'type' => 'text'],
        ]]);

        $this->assertTrue($v->fails());
        $this->assertTrue($v->errors()->has('personalization_fields.1.key'));
    }

    public function test_rejects_a_choice_with_one_option(): void
    {
        $v = $this->validator(['personalization_fields' => [
            ['label' => 'Letra', 'type' => 'choice', 'options' => [['value' => 'A']]],
        ]]);

        $this->assertTrue($v->fails());
        $this->assertTrue($v->errors()->has('personalization_fields.0.options'));
    }

    public function test_rejects_a_choice_without_options(): void
    {
        $v = $this->validator(['personalization_fields' => [['label' => 'Letra', 'type' => 'choice']]]);

        $this->assertTrue($v->fails());
        $this->assertTrue($v->errors()->has('personalization_fields.0.options'));
    }

    public function test_rejects_repeated_options_inside_a_field_but_not_across_fields(): void
    {
        $same = [['value' => 'A'], ['value' => 'B']];
        $ok = $this->validator(['personalization_fields' => [
            ['label' => 'Um', 'type' => 'choice', 'options' => $same],
            ['label' => 'Dois', 'type' => 'choice', 'options' => $same],
        ]]);
        $this->assertFalse($ok->fails());

        $bad = $this->validator(['personalization_fields' => [
            ['label' => 'Um', 'type' => 'choice', 'options' => [['value' => 'A'], ['value' => 'A']]],
        ]]);
        $this->assertTrue($bad->fails());
        $this->assertTrue($bad->errors()->has('personalization_fields.0.options.1.value'));
    }

    public function test_rejects_more_than_five_fields(): void
    {
        $six = array_fill(0, 6, ['label' => 'Campo', 'type' => 'text']);

        $v = $this->validator(['personalization_fields' => $six]);

        $this->assertTrue($v->fails());
        $this->assertTrue($v->errors()->has('personalization_fields'));
    }

    public function test_rejects_an_unknown_type_and_an_oversized_max_length(): void
    {
        $v = $this->validator(['personalization_fields' => [
            ['label' => 'A', 'type' => 'data'],
            ['label' => 'B', 'type' => 'text', 'maxLength' => 201],
        ]]);

        $this->assertTrue($v->fails());
        $this->assertTrue($v->errors()->has('personalization_fields.0.type'));
        $this->assertTrue($v->errors()->has('personalization_fields.1.maxLength'));
    }

    public function test_charges_surcharge_ignores_notes_and_unknown_keys(): void
    {
        $product = Product::factory()->make(['personalization_fields' => [
            ['key' => 'nome', 'label' => 'Nome', 'type' => 'text'],
            ['key' => 'nota', 'label' => 'Nota', 'type' => 'note'],
        ]]);

        $this->assertFalse(PersonalizationSchema::chargesSurcharge($product, ['nota' => 'oferta']));
        $this->assertFalse(PersonalizationSchema::chargesSurcharge($product, ['apagado' => 'x']));
        $this->assertFalse(PersonalizationSchema::chargesSurcharge($product, ['nome' => '  ']));
        $this->assertTrue(PersonalizationSchema::chargesSurcharge($product, ['nome' => 'Ana']));
    }
}
