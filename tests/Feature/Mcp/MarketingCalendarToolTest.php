<?php

namespace Tests\Feature\Mcp;

use App\Marketing\SeasonalCalendar;
use App\Mcp\McpFormat;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\MarketingCalendarTool;
use App\Models\MarketingDate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Tests\TestCase;

/** `marketing_calendar`: as proximas datas sazonais, as mesmas do cartao do painel. */
class MarketingCalendarToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-15 12:00:00');
    }

    private function server(): PendingTestResponse
    {
        return StudioServer::actingAs(User::factory()->admin()->create());
    }

    public function test_it_lists_the_next_90_days_by_default(): void
    {
        $this->server()->tool(MarketingCalendarTool::class)
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('from', '2026-12-15')
                ->where('days', 90)
                ->has('dates', 3)
                ->where('dates.0.key', 'christmas')
                ->where('dates.0.date', '2026-12-25')
                ->where('dates.0.prepare_by', '2026-11-25')
                ->where('dates.0.prepare_expired', true)
                ->where('dates.0.source', 'catalogue')
                ->where('dates.1.key', 'new_year')
                ->where('dates.2.key', 'valentines')
                ->etc());
    }

    public function test_from_and_days_are_optional_and_capped_at_365(): void
    {
        $this->server()->tool(MarketingCalendarTool::class, ['from' => '2027-05-01', 'days' => 40])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('from', '2027-05-01')
                ->where('days', 40)
                ->has('dates', 2)
                ->where('dates.0.key', 'mothers_day')
                ->where('dates.0.date', '2027-05-02')
                ->where('dates.1.key', 'childrens_day')
                ->etc());

        $this->server()->tool(MarketingCalendarTool::class, ['days' => 366])->assertHasErrors();
        $this->server()->tool(MarketingCalendarTool::class, ['from' => '31-12-2026'])->assertHasErrors();
    }

    public function test_a_future_from_still_counts_the_deadline_from_today(): void
    {
        $this->travelTo('2026-12-02 12:00:00');

        $this->server()->tool(MarketingCalendarTool::class, ['from' => '2027-05-01', 'days' => 10])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->where('dates.0.key', 'mothers_day')
                ->where('dates.0.prepare_by', '2027-04-18')
                ->where('dates.0.prepare_expired', false)
                ->where('dates.0.days_until', 151)
                ->etc());
    }

    public function test_it_follows_hidden_and_own_dates(): void
    {
        app(SeasonalCalendar::class)->hide('christmas');
        MarketingDate::query()->create(['name' => 'Feira', 'month' => 12, 'day' => 20, 'lead_days' => 5, 'subject' => null]);

        $this->server()->tool(MarketingCalendarTool::class, ['days' => 30])
            ->assertOk()
            ->assertStructuredContent(fn ($json) => $json
                ->has('dates', 2)
                ->where('dates.0.name', McpFormat::untrusted('Feira'))
                ->where('dates.0.source', 'own')
                ->where('dates.1.key', 'new_year')
                ->etc());
    }
}
