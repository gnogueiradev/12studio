<?php

namespace Tests\Feature\Mcp;

use App\Campaigns\AbTest;
use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\Tracking\ClickTracking;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\CampaignGetTool;
use App\Mcp\Tools\Write\CampaignCancelTool;
use App\Mcp\Tools\Write\CampaignSaveDraftTool;
use App\Mcp\Tools\Write\CampaignScheduleTool;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * O teste A/B do assunto pelo MCP: gravar o segundo assunto com as regras do
 * backoffice, a confirmacao do `campaign_schedule` presa ao teste e os
 * resultados no `campaign_get`.
 */
class CampaignAbTestToolsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro).
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->admin = User::factory()->admin()->create();
        app(ClickTracking::class)->enable();
    }

    private function writer(): PendingTestResponse
    {
        Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($this->admin);
    }

    private function subscribers(int $count): void
    {
        $now = now();
        $rows = [];

        foreach (range(1, $count) as $number) {
            $rows[] = [
                ...NewsletterSubscription::factory()->make(['email' => "pessoa{$number}@exemplo.pt"])->getAttributes(),
                'topics' => json_encode(['monthly', 'promos', 'launches', 'news']),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            NewsletterSubscription::query()->insert($chunk);
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function abCampaign(array $attributes = []): Newsletter
    {
        return Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'subject' => 'Assunto A',
            'subject_b' => 'Assunto B',
            'ab_share' => 20,
            'ab_wait_hours' => 4,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function saveArguments(array $arguments = []): array
    {
        return [
            'subject' => 'Assunto A',
            'sections' => [['type' => 'heading', 'text' => 'Olá']],
            ...$arguments,
        ];
    }

    private function ask(Newsletter $campaign): string
    {
        $token = null;

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->etc();
            });

        $this->assertIsString($token);

        return $token;
    }

    public function test_save_draft_saves_the_second_subject_the_share_and_the_wait(): void
    {
        $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments([
            'type' => CampaignType::PROMO,
            'subject_b' => '  Assunto B  ',
            'ab_share' => 30,
            'ab_wait_hours' => 6,
        ]))
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('subject_b', 'Assunto B')
                ->where('ab_share', 30)
                ->where('ab_wait_hours', 6)
                ->etc());

        $campaign = Newsletter::query()->sole();
        $this->assertSame(['Assunto B', 30, 6], [$campaign->subject_b, $campaign->ab_share, $campaign->ab_wait_hours]);

        // So o segundo assunto: os valores por omissao.
        $other = $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments(['subject_b' => 'Outro B']));
        $other->assertOk();
        $second = Newsletter::query()->latest('id')->first();
        $this->assertSame(['Outro B', 20, 4], [$second->subject_b, $second->ab_share, $second->ab_wait_hours]);

        // Mudar so a percentagem, num rascunho que ja tem teste: o B fica.
        $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments(['id' => $campaign->id, 'ab_share' => 50]))->assertOk();
        $campaign->refresh();
        $this->assertSame(['Assunto B', 50, 6], [$campaign->subject_b, $campaign->ab_share, $campaign->ab_wait_hours]);

        // Vazio desfaz o teste.
        $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments(['id' => $campaign->id, 'subject_b' => '']))->assertOk();
        $campaign->refresh();
        $this->assertSame([null, null, null], [$campaign->subject_b, $campaign->ab_share, $campaign->ab_wait_hours]);
    }

    public function test_save_draft_has_the_same_rules_as_the_backoffice(): void
    {
        $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments(['subject_b' => 'B', 'ab_share' => 25]))
            ->assertHasErrors(['Escolhe 10, 20, 30, 40 ou 50 por cento.']);
        $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments(['subject_b' => 'B', 'ab_wait_hours' => 25]))
            ->assertHasErrors(['Escolhe entre 1 e 24 horas.']);

        app(ClickTracking::class)->disable();
        $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments(['subject_b' => 'B']))
            ->assertHasErrors(['Liga a medição de cliques para testar dois assuntos.']);

        $this->assertSame(0, Newsletter::query()->count());
    }

    public function test_schedule_refuses_a_test_with_fewer_than_100_people(): void
    {
        $this->subscribers(99);
        $campaign = $this->abCampaign(['ab_share' => 30, 'ab_wait_hours' => 6]);

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertHasErrors([AbTest::TOO_FEW]);

        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->refresh()->status);
    }

    public function test_schedule_first_step_mentions_the_test_with_the_share_and_the_hours(): void
    {
        $this->subscribers(120);
        $campaign = $this->abCampaign(['ab_share' => 30, 'ab_wait_hours' => 6]);

        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $campaign->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertSee('teste A/B')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('subject', 'Assunto A')
                ->where('ab_test', ['subject_b' => 'Assunto B', 'share' => 30, 'wait_hours' => 6])
                ->where('recipients', 120)
                ->whereType('confirmacao', 'string')
                ->etc());

        // Nada mudou.
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->refresh()->status);

        // Sem segundo assunto, o primeiro passo e o de sempre: sem "ab_test".
        $plain = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $this->writer()->tool(CampaignScheduleTool::class, ['id' => $plain->id, 'scheduled_at' => '2026-12-12T10:00'])
            ->assertOk()
            ->assertDontSee('teste A/B')
            ->assertStructuredContent(fn (AssertableJson $json) => $json->missing('ab_test')->etc());
    }

    public function test_the_confirmation_breaks_if_the_second_subject_the_share_or_the_wait_change(): void
    {
        $this->subscribers(120);

        foreach ([
            ['subject_b' => 'Outro assunto B'],
            ['ab_share' => 50],
            ['ab_wait_hours' => 12],
            // Desfazer o teste tambem muda o que se confirmou.
            ['subject_b' => ''],
        ] as $change) {
            $campaign = $this->abCampaign();
            $token = $this->ask($campaign);

            $this->writer()->tool(CampaignSaveDraftTool::class, $this->saveArguments(['id' => $campaign->id, ...$change]))->assertOk();

            $this->writer()->tool(CampaignScheduleTool::class, [
                'id' => $campaign->id,
                'scheduled_at' => '2026-12-12T10:00',
                'confirmacao' => $token,
            ])->assertHasErrors([CampaignScheduleTool::EXPIRED_MESSAGE]);

            $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->refresh()->status);
        }
    }

    public function test_the_confirmation_of_an_unchanged_test_schedules(): void
    {
        $this->subscribers(120);
        $campaign = $this->abCampaign();
        $token = $this->ask($campaign);

        $this->writer()->tool(CampaignScheduleTool::class, [
            'id' => $campaign->id,
            'scheduled_at' => '2026-12-12T10:00',
            'confirmacao' => $token,
        ])->assertOk();

        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->refresh()->status);
    }

    public function test_cancel_stops_a_test_that_is_sending_but_not_a_plain_campaign(): void
    {
        $campaign = $this->abCampaign(['status' => Newsletter::STATUS_SENDING, 'started_at' => now()]);
        foreach ([OutboundEmail::STATUS_SENT, OutboundEmail::STATUS_QUEUED, OutboundEmail::STATUS_QUEUED] as $n => $status) {
            OutboundEmail::factory()->create([
                'email' => "x{$n}@exemplo.pt",
                'family' => EmailFamily::MARKETING,
                'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
                'source_id' => $campaign->id,
                'status' => $status,
                'variant' => $n === 0 ? 'A' : null,
            ]);
        }

        $this->writer()->tool(CampaignCancelTool::class, ['id' => $campaign->id])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json->where('status', Newsletter::STATUS_CANCELLED)->etc());

        $this->assertSame(1, $campaign->deliveries()->where('status', OutboundEmail::STATUS_SENT)->count());
        $this->assertSame(2, $campaign->deliveries()->where('status', OutboundEmail::STATUS_SKIPPED)->count());
        $this->assertSame(0, $campaign->deliveries()->where('status', OutboundEmail::STATUS_QUEUED)->count());

        // Parada, continua a mostrar os resultados do que saiu.
        $this->writer()->tool(CampaignGetTool::class, ['id' => $campaign->id])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('status', Newsletter::STATUS_CANCELLED)
                ->where('ab_test.a.sent', 1)
                ->where('counts.sent', 1)
                ->has('stats.clickers')
                ->etc());

        $plain = Newsletter::factory()->create(['status' => Newsletter::STATUS_SENDING]);
        $this->writer()->tool(CampaignCancelTool::class, ['id' => $plain->id])->assertHasErrors();
        $this->assertSame(Newsletter::STATUS_SENDING, $plain->refresh()->status);
    }

    public function test_campaign_get_shows_the_test_and_its_results(): void
    {
        $campaign = $this->abCampaign(['status' => Newsletter::STATUS_SENDING, 'started_at' => now()->subHours(5)]);

        foreach (['A' => [10, 2], 'B' => [20, 6]] as $variant => [$sent, $clickers]) {
            foreach (range(1, $sent) as $n) {
                $row = OutboundEmail::factory()->create([
                    'email' => strtolower($variant)."{$n}@exemplo.pt",
                    'family' => EmailFamily::MARKETING,
                    'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
                    'source_id' => $campaign->id,
                    'status' => OutboundEmail::STATUS_SENT,
                    'variant' => $variant,
                ]);

                if ($n <= $clickers) {
                    EmailLink::factory()->create(['outbound_email_id' => $row->id, 'clicks' => 3]);
                }
            }
        }

        $read = fn () => $this->writer()->tool(CampaignGetTool::class, ['id' => $campaign->id]);

        $read()->assertOk()
            ->assertDontSee('@')
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('subject_b', 'Assunto B')
                ->where('ab_share', 20)
                ->where('ab_wait_hours', 4)
                ->where('ab_test.winner', null)
                ->where('ab_test.decided_at', null)
                ->where('ab_test.a', ['sent' => 10, 'clickers' => 2, 'rate' => 0.2])
                ->where('ab_test.b', ['sent' => 20, 'clickers' => 6, 'rate' => 0.3])
                ->etc());

        app(AbTest::class)->decide($campaign, now());

        $read()->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('ab_test.winner', 'B')
                ->where('ab_test.decided_at', '2026-12-02 10:00')
                ->etc());

        // Sem teste: nada de A/B.
        $plain = Newsletter::factory()->create();
        $this->writer()->tool(CampaignGetTool::class, ['id' => $plain->id])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('subject_b', null)
                ->where('ab_test', null)
                ->etc());
    }
}
