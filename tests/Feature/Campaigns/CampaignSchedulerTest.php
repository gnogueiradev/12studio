<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignScheduler;
use App\Campaigns\CampaignType;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Mockery;
use RuntimeException;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\TestCase;

/**
 * Agendar, cancelar e arrancar sozinha: uma campanha agendada arranca uma
 * vez, quando chega a hora e nenhuma outra esta a sair. Um erro ao arrancar
 * deixa-a agendada e avisa, no maximo uma vez por hora.
 */
class CampaignSchedulerTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private ScriptedTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro).
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $this->transport);
        config([
            'mail.mailers.scripted' => ['transport' => 'scripted'],
            'mail.default' => 'scripted',
        ]);

        $this->fakeDiscord();
    }

    private function sender(): NewsletterSender
    {
        return app(NewsletterSender::class);
    }

    private function scheduler(): CampaignScheduler
    {
        return app(CampaignScheduler::class);
    }

    private function scheduled(string $at = '2026-12-02 10:30:00'): Newsletter
    {
        return Newsletter::factory()->create([
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => $at,
        ]);
    }

    /**
     * @param  Closure(): mixed  $call
     */
    private function assertRefused(string $key, Closure $call): void
    {
        try {
            $call();
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey($key, $exception->errors());

            return;
        }

        $this->fail("Esperava um erro de validacao em {$key}.");
    }

    public function test_schedule_validates_the_hour_and_window(): void
    {
        $campaign = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $lisbon = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Europe/Lisbon');

        // Fora das 9h00-19h59 de Lisboa.
        $this->assertRefused('scheduled_at', fn () => $this->sender()->schedule($campaign, $lisbon('2026-12-03 08:59')));
        $this->assertRefused('scheduled_at', fn () => $this->sender()->schedule($campaign, $lisbon('2026-12-03 20:00')));
        // Menos de 10 minutos, ou mais de 90 dias.
        $this->assertRefused('scheduled_at', fn () => $this->sender()->schedule($campaign, $lisbon('2026-12-02 10:09')));
        $this->assertRefused('scheduled_at', fn () => $this->sender()->schedule($campaign, $lisbon('2027-03-02 10:01')));
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->fresh()->status);
        $this->assertNull($campaign->fresh()->scheduled_at);

        foreach (['2026-12-02 10:10', '2026-12-03 09:00', '2026-12-03 19:59', '2027-03-02 10:00'] as $moment) {
            $this->sender()->schedule($campaign, $lisbon($moment));

            $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);
        }

        // No verao Lisboa esta a UTC+1: a hora valida-se em Lisboa e
        // guarda-se em UTC.
        CarbonImmutable::setTestNow('2027-06-01 10:00:00');
        $this->assertRefused('scheduled_at', fn () => $this->sender()->schedule($campaign, CarbonImmutable::parse('2027-06-02 07:59:00', 'UTC')));
        $this->assertRefused('scheduled_at', fn () => $this->sender()->schedule($campaign, CarbonImmutable::parse('2027-06-02 19:00:00', 'UTC')));

        $this->sender()->schedule($campaign, $lisbon('2027-06-02 09:30'));

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->status);
        $this->assertSame('2027-06-02 08:30:00', DB::table('newsletters')->where('id', $campaign->id)->value('scheduled_at'));
        $this->assertSame(['key' => 'all'], $campaign->segment);

        // A que ja saiu nao se agenda.
        $sent = Newsletter::factory()->create(['status' => Newsletter::STATUS_SENT]);
        $this->assertRefused('newsletter', fn () => $this->sender()->schedule($sent, $lisbon('2027-06-02 10:00')));
    }

    public function test_due_campaign_starts_once_even_if_called_twice(): void
    {
        $ana = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $campaign = $this->scheduled('2026-12-02 10:30:00');
        Exceptions::fake();

        // Ainda nao chegou a hora.
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);

        CarbonImmutable::setTestNow('2026-12-02 10:30:00');

        // Duas corridas ao mesmo tempo: a segunda leu a campanha ainda
        // agendada, mas a primeira arranca-a entretanto.
        $raced = false;
        Newsletter::retrieved(function (Newsletter $retrieved) use (&$raced): void {
            if (! $raced && $retrieved->status === Newsletter::STATUS_SCHEDULED) {
                $raced = true;
                $this->assertSame($retrieved->id, $this->scheduler()->startDue(CarbonImmutable::now()));
            }
        });

        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertTrue($raced);

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->status);
        $this->assertSame(1, $campaign->recipients_count);
        $this->assertSame([$ana->id], $campaign->deliveries()->pluck('newsletter_subscription_id')->all());

        // Uma terceira, ja com ela a sair, nao faz nada.
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(1, OutboundEmail::query()->count());

        $this->sender()->sendBatch();
        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        // Perder a corrida nao e um erro.
        Exceptions::assertNothingReported();
    }

    public function test_due_campaign_waits_while_another_is_sending(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $sending = Newsletter::factory()->create();
        $this->sender()->start($sending);
        $due = $this->scheduled('2026-12-02 09:00:00');
        $later = $this->scheduled('2026-12-02 09:30:00');
        Exceptions::fake();

        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $due->fresh()->status);
        $this->assertSame(0, $due->deliveries()->count());

        // A outra acaba: arranca a mais antiga das que venceram, e so essa.
        $this->sender()->sendBatch();
        $this->assertSame(Newsletter::STATUS_SENT, $sending->fresh()->status);

        $this->assertSame($due->id, $this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_SENDING, $due->fresh()->status);
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $later->fresh()->status);
        Exceptions::assertNothingReported();
    }

    public function test_editing_a_scheduled_campaign_returns_it_to_draft(): void
    {
        $campaign = $this->scheduled();

        $this->sender()->touchedWhileScheduled($campaign);

        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->status);
        $this->assertNull($campaign->scheduled_at);
        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->status);
        $this->assertNull($campaign->scheduled_at);

        // Ja nao arranca sozinha.
        CarbonImmutable::setTestNow('2026-12-02 11:00:00');
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->fresh()->status);

        // Num rascunho ou numa que ja saiu, nada muda.
        $sent = Newsletter::factory()->create(['status' => Newsletter::STATUS_SENT, 'scheduled_at' => '2026-12-01 10:00:00']);
        $this->sender()->touchedWhileScheduled($sent);
        $this->assertSame(Newsletter::STATUS_SENT, $sent->fresh()->status);
        $this->assertNotNull($sent->fresh()->scheduled_at);
    }

    public function test_cancel_only_from_scheduled(): void
    {
        $campaign = $this->scheduled();

        $this->sender()->cancel($campaign);

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_CANCELLED, $campaign->status);
        $this->assertSame('2026-12-02 10:00:00', $campaign->cancelled_at?->utc()->format('Y-m-d H:i:s'));

        CarbonImmutable::setTestNow('2026-12-02 11:00:00');
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_CANCELLED, $campaign->fresh()->status);

        foreach ([Newsletter::STATUS_DRAFT, Newsletter::STATUS_SENDING, Newsletter::STATUS_SENT, Newsletter::STATUS_CANCELLED] as $status) {
            $other = Newsletter::factory()->create(['status' => $status]);

            $this->assertRefused('newsletter', fn () => $this->sender()->cancel($other));
            $this->assertSame($status, $other->fresh()->status);
        }
    }

    public function test_a_failing_start_is_reported_once_per_hour_and_stays_scheduled(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $campaign = $this->scheduled('2026-12-02 09:00:00');
        // O servico de email nao serve em producao.
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);
        Exceptions::fake();

        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->travel(30)->minutes();
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));

        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);
        $this->assertSame(0, $campaign->deliveries()->count());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), "#{$campaign->id}")
            && ! str_contains($exception->getMessage(), '@'));

        $this->travel(31)->minutes();
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        Exceptions::assertReportedCount(2);

        // Com o servico de email certo, arranca.
        config(['mail.default' => 'scripted']);
        $this->assertSame($campaign->id, $this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->fresh()->status);
    }

    public function test_emails_send_starts_due_campaigns_before_sending(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $campaign = $this->scheduled('2026-12-02 09:59:00');

        $this->artisan('emails:send')->assertSuccessful();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(Newsletter::STATUS_SENT, $campaign->fresh()->status);

        // Um erro a procurar as que venceram nao para o envio.
        $scheduler = Mockery::mock(CampaignScheduler::class);
        $scheduler->shouldReceive('startDue')->andThrow(new RuntimeException('database is locked'));
        $this->app->instance(CampaignScheduler::class, $scheduler);
        Exceptions::fake();

        $this->artisan('emails:send')->assertSuccessful();

        Exceptions::assertReported(RuntimeException::class);
    }
}
