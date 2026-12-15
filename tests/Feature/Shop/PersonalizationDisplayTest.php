<?php

namespace Tests\Feature\Shop;

use App\Mail\OrderConfirmationMail;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Variant;
use App\Shop\Personalization\PersonalizationDisplay;
use App\Support\OrderPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A apresentacao unica da personalizacao (carrinho, encomenda, email, alerta).
 */
class PersonalizationDisplayTest extends TestCase
{
    use RefreshDatabase;

    private function product(): Product
    {
        return Product::factory()->create(['personalization_fields' => [
            ['key' => 'letra', 'label' => 'Letra', 'label_i18n' => ['en' => 'Font'], 'type' => 'choice', 'required' => false,
                'options' => [['value' => 'Redonda', 'label_i18n' => ['en' => 'Rounded']], ['value' => 'Reta']]],
            ['key' => 'nome', 'label' => 'Nome a gravar', 'label_i18n' => ['en' => 'Name to engrave', 'fr' => 'Nom à graver'], 'type' => 'text', 'required' => false],
        ]]);
    }

    public function test_it_translates_label_and_choice_option(): void
    {
        $pairs = PersonalizationDisplay::pairs($this->product(), ['letra' => 'Redonda'], 'en');

        $this->assertSame([['label' => 'Font', 'value' => 'Rounded']], $pairs);
    }

    public function test_unknown_key_falls_back_to_formatted_key(): void
    {
        $pairs = PersonalizationDisplay::pairs(null, ['gift_message' => 'Olá'], 'pt');

        $this->assertSame('Gift message', $pairs[0]['label']);
        $this->assertSame('Olá', $pairs[0]['value']);
    }

    public function test_a_removed_option_shows_the_stored_value(): void
    {
        $pairs = PersonalizationDisplay::pairs($this->product(), ['letra' => 'Manuscrita'], 'en');

        $this->assertSame([['label' => 'Font', 'value' => 'Manuscrita']], $pairs);
    }

    public function test_it_falls_back_to_the_portuguese_label_and_json_for_non_scalars(): void
    {
        $pairs = PersonalizationDisplay::pairs($this->product(), ['nome' => 'Ana', 'extra' => ['a' => 'ç']], 'es');

        $this->assertSame([
            ['label' => 'Nome a gravar', 'value' => 'Ana'],
            ['label' => 'Extra', 'value' => '{"a":"ç"}'],
        ], $pairs);
    }

    public function test_a_trashed_product_still_labels(): void
    {
        $product = $this->product();
        $variant = Variant::factory()->for($product)->create();
        $item = OrderItem::factory()->for(Order::factory()->create())->create([
            'variant_id' => $variant->id,
            'personalization' => ['nome' => 'Mariana', 'etsy_note' => 'x'],
        ]);
        $product->delete();

        $pairs = OrderPresenter::personalization($item->refresh());

        $this->assertSame([
            ['label' => 'Nome a gravar', 'value' => 'Mariana'],
            ['label' => 'Etsy note', 'value' => 'x'],
        ], $pairs);
    }

    public function test_the_confirmation_email_lists_personalization_in_the_item_cell_in_the_mail_language(): void
    {
        $product = $this->product();
        $variant = Variant::factory()->for($product)->create();
        $order = Order::factory()->create();
        OrderItem::factory()->for($order)->create([
            'variant_id' => $variant->id,
            'personalization' => ['nome' => 'Mariana <b>|</b>', 'letra' => 'Redonda'],
        ]);

        $html = (new OrderConfirmationMail($order->refresh()))->render();

        $this->assertStringContainsString('Nome a gravar: Mariana', $html);
        $this->assertStringContainsString('&lt;b&gt;', $html);
        $this->assertStringNotContainsString('<b>|</b>', $html);
        $this->assertStringContainsString('Letra: Redonda', $html);
        $this->assertMatchesRegularExpression('/<td[^>]*>[^<]*<br\s*\/?>\s*↳ Nome a gravar/u', $html);
    }
}
