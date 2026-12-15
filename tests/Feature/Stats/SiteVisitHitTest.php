<?php

namespace Tests\Feature\Stats;

use App\Models\SiteVisitHit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class SiteVisitHitTest extends TestCase
{
    use RefreshDatabase;

    private function hit(\DateTimeInterface $seenAt): SiteVisitHit
    {
        return SiteVisitHit::query()->create([
            'visit_id' => (string) Str::uuid(),
            'path' => '/produtos',
            'kind' => 'page',
            'seen_at' => $seenAt,
            'last_seen_at' => $seenAt,
        ]);
    }

    public function test_percurso_sai_aos_90_dias(): void
    {
        $this->travelTo('2026-12-15 12:00:00');

        $old = $this->hit(now()->subDays(91));
        $recent = $this->hit(now()->subDays(89));

        $this->artisan('model:prune', ['--model' => [SiteVisitHit::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));
        $this->assertStringContainsString('SiteVisitHit', (string) $event?->command);
    }
}
