<?php

namespace Tests\Feature\Mcp;

use App\Campaigns\CampaignType;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\CampaignGetTool;
use App\Mcp\Tools\Write\CampaignSaveDraftTool;
use App\Mcp\Tools\Write\CampaignScheduleTool;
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
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * O segmento "a medida" pelo MCP: grava com as regras do backoffice, o
 * `campaign_get` mostra-o com a frase e a confirmacao do `campaign_schedule`
 * fica presa a ele.
 */
class CampaignCustomSegmentToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->admin = User::factory()->admin()->create();
    }

    private function writer(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($this->admin);
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, mixed>
     */
    private function custom(array $rules, string $match = 'all'): array
    {
        return ['key' => 'custom', 'match' => $match, 'rules' => $rules];
    }

    /** Uma categoria com dois compradores inscritos e um inscrito que nunca comprou. */
    private function shop(): Category
    {
        $category = Category::factory()->create(['name' => 'Candeeiros']);
        $product = Product::factory()->create(['category_id' => $category->id]);
        $variant = Variant::factory()->create(['product_id' => $product->id]);

        foreach (['ana@exemplo.pt', 'rui@exemplo.pt', 'nunca@exemplo.pt'] as $email) {
            NewsletterSubscription::factory()->create(['email' => $email]);
        }

        foreach (['ana@exemplo.pt', 'rui@exemplo.pt'] as $email) {
            $order = Order::factory()->paid()->create(['email' => $email, 'status' => 'shipped', 'sales_channel' => 'website']);
            OrderItem::factory()->create(['order_id' => $order->id, 'variant_id' => $variant->id]);
        }

        return $category;
    }

    public function test_save_draft_stores_a_custom_segment_cleaned(): void
    {
        $category = $this->shop();

        $this->writer()->tool(CampaignSaveDraftTool::class, [
            'type' => CampaignType::PROMO,
            'subject' => 'Para quem gosta de luz',
            'sections' => [],
            'segment' => $this->custom([
                ['field' => 'bought_category', 'value' => $category->id, 'extra' => 'x'],
                ['field' => 'total_spent', 'op' => 'gte', 'value' => 5000],
            ], 'any'),
        ])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('segment', [
                    'key' => 'custom',
                    'match' => 'any',
                    'rules' => [
                        ['field' => 'bought_category', 'value' => $category->id],
                        ['field' => 'total_spent', 'op' => 'gte', 'value' => 5000],
                    ],
                ])
                ->etc());

        $this->assertSame('custom', Newsletter::query()->sole()->segment['key']);
    }

    public function test_save_draft_refuses_what_the_backoffice_refuses(): void
    {
        $this->shop();

        $bad = [
            // Zero e onze condicoes.
            [CampaignType::PROMO, $this->custom([])],
            [CampaignType::PROMO, $this->custom(array_fill(0, 11, ['field' => 'has_account', 'value' => true]))],
            // Uma categoria que nao existe.
            [CampaignType::PROMO, $this->custom([['field' => 'bought_category', 'value' => 9999]])],
            // Um campo que so serve no marketing, num tipo de clientes.
            [CampaignType::CUSTOMERS, $this->custom([['field' => 'topic', 'value' => 'promos']])],
            // O aviso de servico nao tem segmento livre.
            [CampaignType::SERVICE, $this->custom([['field' => 'has_account', 'value' => true]])],
        ];

        foreach ($bad as [$type, $segment]) {
            $this->writer()->tool(CampaignSaveDraftTool::class, [
                'type' => $type,
                'subject' => 'Nao grava',
                'sections' => [],
                'segment' => $segment,
            ])->assertHasErrors();
        }

        $this->assertSame(0, Newsletter::query()->count());
    }

    public function test_campaign_get_shows_the_segment_and_its_sentence(): void
    {
        $category = $this->shop();
        $campaign = Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'segment' => $this->custom([['field' => 'bought_category', 'value' => $category->id]]),
        ]);

        $this->writer()->tool(CampaignGetTool::class, ['id' => $campaign->id])
            ->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('segment.key', 'custom')
                ->where('segment.rules.0.value', $category->id)
                ->where('segment_sentence', 'À medida: compraram Candeeiros')
                ->where('estimate.recipients', 2)
                ->where('estimate.sentence', 'Vai para 2 pessoas agora. À medida: compraram Candeeiros.')
                ->where('custom_segment_allowed', true)
                ->etc());

        // Um segmento pronto nao tem frase propria.
        $plain = Newsletter::factory()->create(['type' => CampaignType::SERVICE, 'segment' => ['key' => 'open_orders']]);

        $this->writer()->tool(CampaignGetTool::class, ['id' => $plain->id])
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('segment_sentence', null)
                ->where('custom_segment_allowed', false)
                ->etc());
    }

    public function test_the_schedule_confirmation_is_tied_to_the_custom_segment(): void
    {
        $category = $this->shop();
        $campaign = Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'segment' => $this->custom([['field' => 'bought_category', 'value' => $category->id]]),
        ]);
        $token = null;

        $ask = function () use ($campaign, &$token): void {
            $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
                ->assertOk()
                ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                    $token = $json->toArray()['confirmacao'] ?? null;
                    // A frase que o dono ve leva o que o segmento pede.
                    $this->assertStringContainsString('. À medida: ', $json->toArray()['sentence']);
                    $json->etc();
                });
        };

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('sentence', 'Vai para 2 pessoas, sábado, 12 de dezembro, às 10h00. À medida: compraram Candeeiros.')
                ->where('recipients', 2)
                ->etc());

        // Mexer so numa condicao (a mesma gente continua a receber): a confirmacao cai.
        $ask();
        $campaign->forceFill(['segment' => $this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 1]])])->save();
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00', 'confirmacao' => $token])
            ->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->fresh()->status);

        // Passar de "todas" para "qualquer uma" tambem.
        $segment = $this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 1]]);
        $campaign->forceFill(['segment' => $segment])->save();
        $ask();
        $campaign->forceFill(['segment' => [...$segment, 'match' => 'any']])->save();
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00', 'confirmacao' => $token])
            ->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);

        // E sem mudar nada, agenda.
        $ask();
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00', 'confirmacao' => $token])
            ->assertOk();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);
    }
}
