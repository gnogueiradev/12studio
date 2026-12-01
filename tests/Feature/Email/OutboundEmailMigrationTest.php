<?php

namespace Tests\Feature\Email;

use App\Email\EmailFamily;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A caixa de saida herda as entregas da newsletter, e o que tem mais de 24
 * meses sai.
 */
class OutboundEmailMigrationTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): object
    {
        return require database_path('migrations/2026_12_01_000020_create_outbound_emails_table.php');
    }

    public function test_the_migration_copies_existing_deliveries(): void
    {
        $newsletter = Newsletter::factory()->create(['status' => Newsletter::STATUS_SENDING]);
        $ana = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $rui = NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $carla = NewsletterSubscription::factory()->create(['email' => 'carla@exemplo.pt']);

        DB::table('newsletter_deliveries')->insert([
            [
                'newsletter_id' => $newsletter->id,
                'newsletter_subscription_id' => $ana->id,
                'status' => 'sent',
                'attempts' => 1,
                'reserved_at' => '2026-11-20 10:00:00',
                'sent_at' => '2026-11-20 10:00:02',
                'created_at' => '2026-11-20 09:59:00',
                'updated_at' => '2026-11-20 10:00:02',
            ],
            [
                'newsletter_id' => $newsletter->id,
                'newsletter_subscription_id' => $rui->id,
                'status' => 'unknown',
                'attempts' => 2,
                'reserved_at' => '2026-11-20 10:01:00',
                'sent_at' => null,
                'created_at' => '2026-11-20 09:59:00',
                'updated_at' => '2026-11-20 10:20:00',
            ],
            [
                // Reservada por uma corrida que nunca acabou.
                'newsletter_id' => $newsletter->id,
                'newsletter_subscription_id' => $carla->id,
                'status' => 'sending',
                'attempts' => 1,
                'reserved_at' => '2026-11-20 10:02:00',
                'sent_at' => null,
                'created_at' => '2026-11-20 09:59:00',
                'updated_at' => '2026-11-20 10:02:00',
            ],
        ]);

        $this->migration()->copyDeliveries();
        $this->migration()->copyDeliveries();

        $this->assertSame(3, OutboundEmail::query()->count());

        $sent = OutboundEmail::query()->where('email', 'ana@exemplo.pt')->sole();
        $this->assertSame(EmailFamily::MARKETING, $sent->family);
        $this->assertSame('newsletter', $sent->kind);
        $this->assertSame(OutboundEmail::SOURCE_NEWSLETTER, $sent->source_type);
        $this->assertSame($newsletter->id, $sent->source_id);
        $this->assertSame($ana->id, $sent->newsletter_subscription_id);
        $this->assertSame(OutboundEmail::STATUS_SENT, $sent->status);
        $this->assertSame(1, $sent->attempts);
        $this->assertSame('2026-11-20 10:00:00', $sent->reserved_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-20 10:00:02', $sent->sent_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-11-20 09:59:00', $sent->created_at?->format('Y-m-d H:i:s'));

        $unknown = OutboundEmail::query()->where('email', 'rui@exemplo.pt')->sole();
        $this->assertSame(EmailFamily::MARKETING, $unknown->family);
        $this->assertSame('newsletter', $unknown->kind);
        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $unknown->status);
        $this->assertSame(2, $unknown->attempts);
        $this->assertSame('2026-11-20 10:01:00', $unknown->reserved_at?->format('Y-m-d H:i:s'));
        $this->assertNull($unknown->sent_at);

        // Nunca fica presa em `sending`: pode ter saido, e nunca se reenvia.
        $stuck = OutboundEmail::query()->where('email', 'carla@exemplo.pt')->sole();
        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $stuck->status);
        $this->assertSame(1, $stuck->attempts);

        $this->assertSame(3, $newsletter->deliveries()->count());
    }

    public function test_emails_older_than_24_months_are_pruned(): void
    {
        $old = OutboundEmail::factory()->create([
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => now()->subMonths(24)->subDay(),
            'created_at' => now()->subMonths(24)->subDays(2),
        ]);
        $recentlySent = OutboundEmail::factory()->create([
            // Criada ha muito, mas saiu ha pouco: conta o envio.
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => now()->subMonths(23),
            'created_at' => now()->subMonths(25),
        ]);
        $neverSent = OutboundEmail::factory()->create([
            'status' => OutboundEmail::STATUS_FAILED,
            'sent_at' => null,
            'created_at' => now()->subMonths(24)->subDay(),
        ]);
        $recent = OutboundEmail::factory()->create([
            'status' => OutboundEmail::STATUS_SKIPPED,
            'sent_at' => null,
            'created_at' => now()->subMonths(23),
        ]);

        $this->artisan('model:prune', ['--model' => [OutboundEmail::class]])->assertExitCode(0);

        $this->assertModelMissing($old);
        $this->assertModelMissing($neverSent);
        $this->assertModelExists($recentlySent);
        $this->assertModelExists($recent);
    }

    public function test_the_daily_prune_includes_outbound_emails(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('OutboundEmail', (string) $event->command);
    }
}
