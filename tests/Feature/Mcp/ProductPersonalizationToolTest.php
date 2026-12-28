<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\ProductGetTool;
use App\Mcp\Tools\Write\ProductCreateTool;
use App\Mcp\Tools\Write\ProductUpdateTool;
use App\Models\McpActivity;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * A personalizacao dos produtos configurada pelo Claude, com as mesmas regras
 * do backoffice.
 */
class ProductPersonalizationToolTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function writer(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($this->admin);
    }

    /** @return array<int, array<string, mixed>> */
    private function fields(): array
    {
        return [
            ['label' => 'Nome', 'type' => 'text', 'required' => true, 'maxLength' => 12],
            ['label' => 'Letra', 'type' => 'choice', 'options' => [['value' => 'A'], ['value' => 'B']]],
        ];
    }

    public function test_it_creates_a_product_with_personalization(): void
    {
        $this->writer()->tool(ProductCreateTool::class, [
            'name' => 'Porta-chaves',
            'personalization_fields' => $this->fields(),
            'personalization_surcharge' => '3,50',
        ])->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('product.personalization_fields.0.key', 'nome')
                ->has('product.personalization_fields.1.options', 2)
                ->where('product.personalization_surcharge.cents', 350)
                ->etc());

        $this->assertSame(350, Product::query()->sole()->personalization_surcharge_cents);
    }

    public function test_update_replaces_the_list_and_keeps_translations(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [[
                'key' => 'nome', 'label' => 'Nome', 'label_i18n' => ['en' => 'Name'],
                'type' => 'text', 'required' => false, 'maxLength' => 40,
            ]],
        ]);

        $this->writer()->tool(ProductUpdateTool::class, [
            'id' => $product->id,
            'personalization_fields' => [['label' => 'Nome', 'type' => 'text', 'maxLength' => 20]],
        ])->assertOk();

        $saved = $product->refresh()->personalization_fields;
        $this->assertSame('nome', $saved[0]['key']);
        $this->assertSame(['en' => 'Name'], $saved[0]['label_i18n']);
        $this->assertSame(20, $saved[0]['maxLength']);
    }

    public function test_update_without_personalization_keeps_it(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => false, 'maxLength' => 40]],
            'personalization_surcharge_cents' => 300,
        ]);
        $before = $product->personalization_fields;

        $this->writer()->tool(ProductUpdateTool::class, ['id' => $product->id, 'name' => 'Outro nome'])->assertOk();

        $product->refresh();
        $this->assertSame($before, $product->personalization_fields);
        $this->assertSame(300, $product->personalization_surcharge_cents);
    }

    public function test_update_rejects_an_invalid_list(): void
    {
        $product = Product::factory()->create();

        $this->writer()->tool(ProductUpdateTool::class, [
            'id' => $product->id,
            'personalization_fields' => [['label' => 'Letra', 'type' => 'choice', 'options' => [['value' => 'A']]]],
        ])->assertHasErrors()->assertSee('opções');

        $this->assertEmpty($product->refresh()->personalization_fields);
    }

    public function test_it_logs_before_and_after_of_the_personalization(): void
    {
        $product = Product::factory()->create();

        $this->writer()->tool(ProductUpdateTool::class, [
            'id' => $product->id,
            'personalization_fields' => $this->fields(),
            'personalization_surcharge' => '2',
        ])->assertOk();

        $changes = McpActivity::query()->where('tool', 'product_update')->sole()->changes;

        $this->assertArrayHasKey('personalization_fields', $changes['before']);
        $this->assertSame('nome', $changes['after']['personalization_fields'][0]['key']);
        $this->assertNull($changes['before']['personalization_surcharge_cents']);
        $this->assertSame(200, $changes['after']['personalization_surcharge_cents']);
    }

    public function test_a_lone_surcharge_changes_the_cents_of_the_stored_fields(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => false, 'maxLength' => 40]],
            'personalization_surcharge_cents' => 300,
        ]);

        $this->writer()->tool(ProductUpdateTool::class, ['id' => $product->id, 'personalization_surcharge' => '4'])->assertOk();

        $product->refresh();
        $this->assertSame(400, $product->personalization_surcharge_cents);
        $this->assertSame('nome', $product->personalization_fields[0]['key']);
    }

    public function test_updating_only_the_fields_keeps_the_surcharge(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => false, 'maxLength' => 40]],
            'personalization_surcharge_cents' => 300,
        ]);

        $this->writer()->tool(ProductUpdateTool::class, [
            'id' => $product->id,
            'personalization_fields' => [['label' => 'Nome', 'type' => 'text', 'maxLength' => 40]],
        ])->assertOk();

        $this->assertSame(300, $product->refresh()->personalization_surcharge_cents);
    }

    public function test_updating_only_to_note_fields_clears_the_surcharge_and_logs_it(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'type' => 'text', 'required' => false, 'maxLength' => 40]],
            'personalization_surcharge_cents' => 300,
        ]);

        $this->writer()->tool(ProductUpdateTool::class, [
            'id' => $product->id,
            'personalization_fields' => [['label' => 'Nota', 'type' => 'note']],
        ])->assertOk();

        $this->assertNull($product->refresh()->personalization_surcharge_cents);

        $changes = McpActivity::query()->where('tool', 'product_update')->sole()->changes;
        $this->assertSame(300, $changes['before']['personalization_surcharge_cents']);
        $this->assertNull($changes['after']['personalization_surcharge_cents']);
    }

    public function test_a_field_can_belong_to_some_sizes_and_keeps_them(): void
    {
        $product = Product::factory()->create();
        Variant::factory()->for($product)->create(['size_label' => 'Conjunto de 3']);
        $update = fn (array $field) => $this->writer()->tool(ProductUpdateTool::class, [
            'id' => $product->id,
            'personalization_fields' => [['label' => 'Cor', 'type' => 'text', ...$field]],
        ]);

        $update(['sizes' => ['Conjunto de 3']])->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('product.personalization_fields.0.sizes', ['Conjunto de 3'])
                ->etc());

        // Sem `sizes`, o que esta gravado fica.
        $update(['maxLength' => 10])->assertOk();
        $this->assertSame(['Conjunto de 3'], $product->refresh()->personalization_fields[0]['sizes']);

        $update(['sizes' => ['Conjunto de 9']])->assertHasErrors()->assertSee('Conjunto de 9');
    }

    public function test_a_lone_surcharge_without_fields_is_an_error(): void
    {
        $product = Product::factory()->create();

        $this->writer()->tool(ProductUpdateTool::class, ['id' => $product->id, 'personalization_surcharge' => '4'])
            ->assertHasErrors()
            ->assertSee('campo');

        $this->assertNull($product->refresh()->personalization_surcharge_cents);
    }

    public function test_product_get_returns_the_complete_fields(): void
    {
        $product = Product::factory()->create([
            'personalization_fields' => [['key' => 'nome', 'label' => 'Nome', 'label_i18n' => ['en' => 'Name'], 'type' => 'text', 'required' => true, 'maxLength' => 12]],
        ]);

        $this->writer()->tool(ProductGetTool::class, ['id' => $product->id])
            ->assertOk()
            ->assertSee('"en":"Name"');
    }
}
