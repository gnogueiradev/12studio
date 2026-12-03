<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignType;
use App\Models\Category;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O segmento "a medida" no backoffice: grava-se com o rascunho, a contagem do
 * painel de envio usa a mesma regra (e a mesma frase) e o editor sabe em que
 * tipos o pode escolher.
 */
class CustomSegmentAdminTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return ['subject' => 'Luz nova', 'preheader' => '', 'sections' => [['type' => 'heading', 'text' => 'Olá']], ...$overrides];
    }

    /** Uma categoria com dois compradores inscritos e um que nunca comprou. */
    private function shop(): Category
    {
        $category = Category::factory()->create(['name' => 'Candeeiros']);
        $variant = Variant::factory()->create(['product_id' => Product::factory()->create(['category_id' => $category->id])->id]);

        foreach (['ana@exemplo.pt', 'rui@exemplo.pt', 'nunca@exemplo.pt'] as $email) {
            NewsletterSubscription::factory()->create(['email' => $email]);
        }

        foreach (['ana@exemplo.pt', 'rui@exemplo.pt'] as $email) {
            $order = Order::factory()->paid()->create(['email' => $email, 'status' => 'shipped', 'sales_channel' => 'website']);
            OrderItem::factory()->create(['order_id' => $order->id, 'variant_id' => $variant->id]);
        }

        return $category;
    }

    public function test_the_editor_saves_a_custom_segment_and_refuses_a_bad_one(): void
    {
        $category = $this->shop();
        $this->actingAs(User::factory()->admin()->create());

        $this->post(route('admin.newsletter.store'), $this->form([
            'type' => CampaignType::PROMO,
            // Como chega de um formulario: tudo texto.
            'segment' => ['key' => 'custom', 'match' => 'any', 'rules' => [
                ['field' => 'bought_category', 'value' => (string) $category->id],
                ['field' => 'has_account', 'value' => 'false'],
            ]],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $campaign = Newsletter::query()->sole();
        $this->assertSame([
            'key' => 'custom',
            'match' => 'any',
            'rules' => [
                ['field' => 'bought_category', 'value' => $category->id],
                ['field' => 'has_account', 'value' => false],
            ],
        ], $campaign->segment);

        $this->put(route('admin.newsletter.update', $campaign), $this->form([
            'type' => CampaignType::PROMO,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => []],
        ]))->assertSessionHasErrors('segment.rules');

        $this->put(route('admin.newsletter.update', $campaign), $this->form([
            'type' => CampaignType::CUSTOMERS,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => [['field' => 'topic', 'value' => 'promos']]],
        ]))->assertSessionHasErrors('segment.rules.0.field');

        $this->put(route('admin.newsletter.update', $campaign), $this->form([
            'type' => CampaignType::SERVICE,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => [['field' => 'has_account', 'value' => true]]],
        ]))->assertSessionHasErrors('segment.key');

        // O que estava gravado ficou.
        $this->assertSame('custom', $campaign->fresh()->segment['key']);
        $this->assertSame(CampaignType::PROMO, $campaign->fresh()->type);
    }

    public function test_the_audience_endpoint_counts_the_custom_segment_with_the_same_rule(): void
    {
        $category = $this->shop();
        $campaign = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $this->actingAs(User::factory()->admin()->create());

        $this->getJson(route('admin.newsletter.audience', [$campaign,
            'type' => CampaignType::PROMO,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => [['field' => 'bought_category', 'value' => (string) $category->id]]],
        ]))
            ->assertOk()
            ->assertJsonPath('recipients', 2)
            ->assertJsonPath('sentence', 'Vai para 2 pessoas agora. À medida: compraram Candeeiros.');

        $this->getJson(route('admin.newsletter.audience', [$campaign,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => [['field' => 'not_bought_category', 'value' => (string) $category->id]]],
        ]))
            ->assertOk()
            ->assertJsonPath('recipients', 1);

        $this->getJson(route('admin.newsletter.audience', [$campaign,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => [['field' => 'bought_category', 'value' => '9999']]],
        ]))->assertJsonValidationErrors('segment.rules.0.value');

        // Nada foi gravado.
        $this->assertNull($campaign->fresh()->segment);
    }

    public function test_the_editor_offers_the_custom_segment_where_it_serves(): void
    {
        $campaign = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.newsletter.edit', $campaign))->assertInertia(function (Assert $page): void {
            $types = collect($page->toArray()['props']['types'])->keyBy('value');

            $this->assertSame(
                [CampaignType::NEWSLETTER, CampaignType::LAUNCH, CampaignType::PROMO],
                $page->toArray()['props']['marketingTypes'],
            );

            foreach ([CampaignType::NEWSLETTER, CampaignType::LAUNCH, CampaignType::PROMO, CampaignType::CUSTOMERS] as $type) {
                $this->assertContains('custom', $types[$type]['segments']);
                // O primeiro continua a ser o de omissao.
                $this->assertSame('all', $types[$type]['segments'][0]);
            }

            $this->assertNotContains('custom', $types[CampaignType::SERVICE]['segments']);
        });
    }

    public function test_the_edit_page_knows_the_products_a_custom_segment_picked(): void
    {
        $product = Product::factory()->create(['name' => 'Candeeiro Lua']);
        $campaign = Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => [['field' => 'not_bought_product', 'value' => $product->id]]],
        ]);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.newsletter.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->where("knownProducts.{$product->id}.name", 'Candeeiro Lua'));
    }

    public function test_the_edit_page_shows_the_sentence_of_a_saved_custom_segment(): void
    {
        $category = $this->shop();
        $campaign = Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'segment' => ['key' => 'custom', 'match' => 'all', 'rules' => [['field' => 'bought_category', 'value' => $category->id]]],
        ]);
        $this->actingAs(User::factory()->admin()->create());

        $this->get(route('admin.newsletter.edit', $campaign))->assertInertia(fn (Assert $page) => $page
            ->where('campaign.segment.key', 'custom')
            ->where('audience.recipients', 2)
            ->where('audience.sentence', 'Vai para 2 pessoas agora. À medida: compraram Candeeiros.'));
    }
}
