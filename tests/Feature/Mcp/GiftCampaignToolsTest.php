<?php

namespace Tests\Feature\Mcp;

use App\Gifts\GiftCampaignService;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\GiftCampaignGetTool;
use App\Mcp\Tools\Read\GiftCampaignsListTool;
use App\Mcp\Tools\Write\GiftCampaignSaveTool;
use App\Mcp\Tools\Write\GiftCampaignSetActiveTool;
use App\Models\GiftCampaign;
use App\Models\McpActivity;
use App\Models\User;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * As campanhas de brinde pelo MCP: listar e ver, gravar (num passo enquanto
 * nao estao em vigor nem agendadas; em dois quando estao ligadas e ainda por
 * acabar) e ligar sempre em dois passos, com a confirmacao presa ao que se
 * mostrou.
 */
class GiftCampaignToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Variant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2027-01-05 10:00:00');

        $this->admin = User::factory()->admin()->create();
        $this->variant = Variant::factory()->create();
    }

    private function writer(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($this->admin);
    }

    private function reader(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        return StudioServer::actingAs($this->admin);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function args(array $overrides = []): array
    {
        return [
            'name' => 'Lançamento',
            'starts_at' => '2027-01-10 00:00',
            'ends_at' => '2027-01-31 23:59',
            'tiers' => [['min' => '40,00', 'variant_ids' => [$this->variant->id]]],
            ...$overrides,
        ];
    }

    /** Uma campanha desligada, de 10 a 31 de janeiro. */
    private function offCampaign(): GiftCampaign
    {
        return GiftCampaign::factory()->withTier(4000, $this->variant)->create([
            'name' => 'Lançamento',
            'starts_at' => '2027-01-10 00:00:00',
            'ends_at' => '2027-01-31 23:59:00',
            'is_active' => false,
        ]);
    }

    /**
     * O primeiro passo: devolve a confirmacao e nada muda.
     *
     * @param  class-string  $tool
     * @param  array<string, mixed>  $arguments
     */
    private function ask(string $tool, array $arguments): string
    {
        $token = null;

        $this->writer()->tool($tool, $arguments)
            ->assertOk()
            ->assertSee('Nada mudou')
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->whereType('confirmacao', 'string')->has('expira_em')->etc();
            });

        $this->assertIsString($token);

        return $token;
    }

    public function test_list_and_get(): void
    {
        $campaign = GiftCampaign::factory()->running()->withTier(4000, $this->variant)->create(['name' => 'Lançamento']);

        $this->reader()->tool(GiftCampaignsListTool::class)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('campaigns.0.id', $campaign->id)
                ->where('campaigns.0.name', 'Lançamento')
                ->where('campaigns.0.state', 'running')
                ->where('campaigns.0.tiers', 1)
                ->where('campaigns.0.delivered', 0)
                ->etc());

        $this->reader()->tool(GiftCampaignGetTool::class, ['id' => $campaign->id])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('id', $campaign->id)
                ->where('tiers.0.min.cents', 4000)
                ->where('tiers.0.variants.0.id', $this->variant->id)
                ->has('tiers.0.variants.0.available')
                ->etc());

        $this->reader()->tool(GiftCampaignGetTool::class, ['id' => 999])->assertHasErrors();
    }

    public function test_save_creates_draft_in_one_call(): void
    {
        $this->writer()->tool(GiftCampaignSaveTool::class, $this->args())
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->has('unavailable')->etc());

        $campaign = GiftCampaign::query()->sole();
        $this->assertFalse($campaign->is_active);
        $this->assertSame('Lançamento', $campaign->name);
        $this->assertSame([4000], $campaign->tiers()->pluck('min_cents')->all());
    }

    public function test_save_refuses_what_the_form_refuses(): void
    {
        $this->writer()->tool(GiftCampaignSaveTool::class, $this->args(['ends_at' => '2027-01-01 00:00']))
            ->assertHasErrors(['O fim tem de ser depois do início.']);

        $this->assertSame(0, GiftCampaign::query()->count());
    }

    public function test_activate_needs_two_steps(): void
    {
        $campaign = $this->offCampaign();

        $token = $this->ask(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => true]);
        $this->assertFalse($campaign->refresh()->is_active);

        $this->writer()->tool(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => true, 'confirmacao' => $token])
            ->assertOk();
        $this->assertTrue($campaign->refresh()->is_active);

        // A confirmacao vale uma vez.
        $campaign->update(['is_active' => false]);
        $this->writer()->tool(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => true, 'confirmacao' => $token])
            ->assertHasErrors([GiftCampaignSetActiveTool::EXPIRED_MESSAGE]);
        $this->assertFalse($campaign->refresh()->is_active);
    }

    public function test_confirmation_invalid_after_tiers_change(): void
    {
        $campaign = $this->offCampaign();
        $token = $this->ask(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => true]);

        // Entre os dois passos, o escalao passa de 40 € para 10 €.
        app(GiftCampaignService::class)->save([
            'name' => 'Lançamento',
            'starts_at' => '2027-01-10 00:00',
            'ends_at' => '2027-01-31 23:59',
            'tiers' => [['min' => '10', 'variant_ids' => [$this->variant->id]]],
        ], $campaign);

        $this->writer()->tool(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => true, 'confirmacao' => $token])
            ->assertHasErrors([GiftCampaignSetActiveTool::EXPIRED_MESSAGE]);
        $this->assertFalse($campaign->refresh()->is_active);
    }

    public function test_saving_running_campaign_needs_confirmation(): void
    {
        $campaign = GiftCampaign::factory()->running()->withTier(4000, $this->variant)->create(['name' => 'Lançamento']);
        $args = $this->args([
            'id' => $campaign->id,
            'name' => 'Lançamento de inverno',
            'starts_at' => '2027-01-01 00:00',
            'ends_at' => '2027-01-31 23:59',
        ]);

        $token = $this->ask(GiftCampaignSaveTool::class, $args);
        $this->assertSame('Lançamento', $campaign->refresh()->name);

        // Outros dados com a mesma confirmacao: recusa.
        $this->writer()->tool(GiftCampaignSaveTool::class, [...$args, 'name' => 'Outro', 'confirmacao' => $token])
            ->assertHasErrors([GiftCampaignSaveTool::EXPIRED_MESSAGE]);

        $token = $this->ask(GiftCampaignSaveTool::class, $args);
        $this->writer()->tool(GiftCampaignSaveTool::class, [...$args, 'confirmacao' => $token])->assertOk();

        $this->assertSame('Lançamento de inverno', $campaign->refresh()->name);
        $this->assertTrue($campaign->is_active);
    }

    public function test_reviving_an_ended_active_campaign_needs_confirmation(): void
    {
        // Ligada e ja terminada: mudar o fim para o futuro torna-a a pôr em vigor.
        $campaign = GiftCampaign::factory()->ended()->withTier(4000, $this->variant)->create(['name' => 'Lançamento']);
        $args = $this->args(['id' => $campaign->id, 'starts_at' => '2027-01-01 00:00', 'ends_at' => '2027-01-31 23:59']);

        $token = $this->ask(GiftCampaignSaveTool::class, $args);
        $this->assertSame('ended', $campaign->refresh()->state());

        $this->writer()->tool(GiftCampaignSaveTool::class, [...$args, 'confirmacao' => $token])->assertOk();
        $this->assertSame('running', $campaign->refresh()->state());
    }

    public function test_ended_campaign_kept_in_the_past_saves_in_one_call(): void
    {
        $campaign = GiftCampaign::factory()->ended()->withTier(4000, $this->variant)->create();

        $this->writer()->tool(GiftCampaignSaveTool::class, $this->args([
            'id' => $campaign->id,
            'name' => 'Arquivo',
            'starts_at' => '2026-12-01 00:00',
            'ends_at' => '2026-12-31 23:59',
        ]))->assertOk();

        $this->assertSame('Arquivo', $campaign->refresh()->name);
    }

    public function test_deactivate_is_one_call(): void
    {
        $campaign = GiftCampaign::factory()->running()->withTier(4000, $this->variant)->create();

        $this->writer()->tool(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => false])->assertOk();

        $this->assertFalse($campaign->refresh()->is_active);
    }

    public function test_overlap_returns_error(): void
    {
        GiftCampaign::factory()->create(['name' => 'Natal', 'starts_at' => '2027-01-20 00:00:00', 'ends_at' => '2027-02-20 00:00:00', 'is_active' => true]);
        $campaign = $this->offCampaign();

        $this->writer()->tool(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => true])
            ->assertHasErrors(['As datas sobrepõem-se à campanha «Natal», que está ligada. Desliga-a ou muda as datas.']);

        $this->assertFalse($campaign->refresh()->is_active);
    }

    public function test_read_only_token_cannot_write(): void
    {
        $campaign = $this->offCampaign();

        $this->reader()->tool(GiftCampaignSaveTool::class, $this->args())->assertNotRegistered();
        $this->reader()->tool(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => true])->assertNotRegistered();
        $this->reader()->tool(GiftCampaignsListTool::class)->assertOk();

        $this->assertSame(1, GiftCampaign::query()->count());
        $this->assertFalse($campaign->refresh()->is_active);
    }

    public function test_audited(): void
    {
        $this->writer()->tool(GiftCampaignSaveTool::class, $this->args())->assertOk();

        $activity = McpActivity::query()->where('tool', 'gift_campaign_save')->sole();
        $this->assertSame('Lançamento', $activity->changes['after']['name']);
        $this->assertSame([['min_cents' => 4000, 'variant_ids' => [$this->variant->id]]], $activity->changes['after']['tiers']);

        // Nasce desligada: liga-se a mao para o desligar contar como mudanca.
        $campaign = GiftCampaign::query()->sole();
        $campaign->update(['is_active' => true]);
        $this->writer()->tool(GiftCampaignSetActiveTool::class, ['id' => $campaign->id, 'active' => false])->assertOk();
        $this->assertSame(['is_active' => false], McpActivity::query()->where('tool', 'gift_campaign_set_active')->sole()->changes['after']);
    }
}
