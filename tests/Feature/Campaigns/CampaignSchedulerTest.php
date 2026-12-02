<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignScheduler;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Models\Category;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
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
 * vez, quando chega a hora e nenhuma outra esta a sair. O servico de email
 * inapto deixa-a agendada e avisa, no maximo uma vez por hora; atrasada mais
 * de 2 horas, ou com um segmento que deixou de servir, volta a rascunho, avisa
 * e a seguinte arranca.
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
        // Alguem a quem enviar: sem ninguem, agendar recusa.
        NewsletterSubscription::factory()->create();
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

        // A que ja saiu nao se agenda.
        $sent = Newsletter::factory()->create(['status' => Newsletter::STATUS_SENT]);
        $this->assertRefused('newsletter', fn () => $this->sender()->schedule($sent, $lisbon('2027-06-02 10:00')));
    }

    public function test_schedule_checks_the_saved_segment_and_never_overwrites_it(): void
    {
        NewsletterSubscription::factory()->create();
        $lisbon = fn (string $moment): CarbonImmutable => CarbonImmutable::parse($moment, 'Europe/Lisbon');
        $plants = Category::factory()->create();
        $campaign = Newsletter::factory()->create(['type' => CampaignType::PROMO, 'segment' => null]);
        $stale = $campaign->fresh();

        // Outro pedido grava um segmento mais novo; este modelo ficou velho.
        $campaign->update(['segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => $plants->id]]);

        $this->sender()->schedule($stale, $lisbon('2026-12-03 10:00'));

        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);
        $this->assertSame(['key' => CampaignSegment::CATEGORY, 'category_id' => $plants->id], $campaign->fresh()->segment);

        // O que se valida e o gravado: a categoria apagada recusa, mesmo com
        // um modelo velho que ainda dizia "todos".
        $other = Newsletter::factory()->create(['type' => CampaignType::PROMO, 'segment' => ['key' => CampaignSegment::ALL]]);
        $old = $other->fresh();
        $other->update(['segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => $plants->id]]);
        $plants->delete();

        $this->assertRefused('segment.category_id', fn () => $this->sender()->schedule($old, $lisbon('2026-12-03 10:00')));
        $this->assertSame(Newsletter::STATUS_DRAFT, $other->fresh()->status);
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

    public function test_a_service_notice_starts_while_a_marketing_campaign_is_sending(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        Order::factory()->paid()->create(['email' => 'cliente@exemplo.pt', 'sales_channel' => 'website']);
        $promo = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $this->sender()->start($promo);
        $notice = Newsletter::factory()->create([
            'type' => CampaignType::SERVICE,
            'segment' => ['key' => CampaignSegment::OPEN_ORDERS],
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-02 09:59:00',
        ]);
        // Uma promocao que venceu continua a esperar pela outra.
        $waiting = $this->scheduled('2026-12-02 09:58:00');
        Exceptions::fake();

        // O aviso de servico arranca a hora, com a promocao a sair.
        $this->assertSame($notice->id, $this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_SENDING, $notice->fresh()->status);
        $this->assertSame(Newsletter::STATUS_SENDING, $promo->fresh()->status);
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $waiting->fresh()->status);

        // E o "Enviar agora" de outro aviso tambem.
        $now = Newsletter::factory()->create(['type' => CampaignType::SERVICE, 'segment' => ['key' => CampaignSegment::OPEN_ORDERS]]);
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.newsletter.send', $now))
            ->assertSessionHasNoErrors();
        $this->assertSame(Newsletter::STATUS_SENDING, $now->fresh()->status);

        // Tres a sair ao mesmo tempo: cada uma acaba com os seus numeros.
        $this->sender()->sendBatch();
        $this->sender()->sendBatch();
        $this->sender()->sendBatch();

        foreach ([$promo, $notice, $now] as $campaign) {
            $campaign->refresh();
            $this->assertSame(Newsletter::STATUS_SENT, $campaign->status);
            $this->assertSame(1, $campaign->recipients_count);
            $this->assertSame(1, $campaign->sent_count);
            $this->assertSame(0, $campaign->failed_count);
        }
        $this->assertEqualsCanonicalizing(['ana@exemplo.pt', 'cliente@exemplo.pt', 'cliente@exemplo.pt'], $this->transport->recipients());
        Exceptions::assertNothingReported();
    }

    public function test_a_service_notice_goes_out_before_the_campaign_that_was_already_sending(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        Order::factory()->paid()->create(['email' => 'cliente@exemplo.pt', 'sales_channel' => 'website']);
        $promo = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $this->sender()->start($promo);
        $notice = Newsletter::factory()->create(['type' => CampaignType::SERVICE, 'segment' => ['key' => CampaignSegment::OPEN_ORDERS]]);
        $this->sender()->start($notice);

        // Um email por minuto: o aviso nao espera que a promocao acabe.
        $this->sender()->sendBatch(1);
        $this->assertSame(['cliente@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(Newsletter::STATUS_SENT, $notice->fresh()->status);
        $this->assertSame(Newsletter::STATUS_SENDING, $promo->fresh()->status);
    }

    public function test_a_due_campaign_waiting_behind_a_sending_one_is_not_drafted_and_starts_after_it(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $sending = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $this->sender()->start($sending);
        $due = $this->scheduled('2026-12-02 10:00:00');
        Exceptions::fake();

        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));

        // Tres horas depois a outra ainda esta a sair: esta espera, sem voltar
        // a rascunho (nao esta atrasada por culpa propria).
        CarbonImmutable::setTestNow('2026-12-02 13:00:00');
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $due->refresh();
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $due->status);
        $this->assertSame('2026-12-02 10:00:00', $due->scheduled_at?->format('Y-m-d H:i:s'));

        // A outra acaba; no minuto seguinte, esta arranca.
        $this->sender()->sendBatch();
        $this->assertSame(Newsletter::STATUS_SENT, $sending->fresh()->status);
        CarbonImmutable::setTestNow('2026-12-02 13:01:00');
        $this->assertSame($due->id, $this->scheduler()->startDue(CarbonImmutable::now()));
        $this->assertSame(Newsletter::STATUS_SENDING, $due->fresh()->status);
        Exceptions::assertNothingReported();
    }

    public function test_editing_a_scheduled_campaign_returns_it_to_draft(): void
    {
        $campaign = $this->scheduled();

        $this->assertTrue($this->sender()->touchedWhileScheduled($campaign));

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
        $this->assertFalse($this->sender()->touchedWhileScheduled($sent));
        $this->assertFalse($this->sender()->touchedWhileScheduled($campaign));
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
        $campaign = $this->scheduled('2026-12-02 09:50:00');
        $next = $this->scheduled('2026-12-02 09:55:00');
        // O servico de email nao serve em producao: e de todas, nao desta.
        $this->app['env'] = 'production';
        config(['mail.default' => 'log']);
        Exceptions::fake();

        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        $this->travel(30)->minutes();
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));

        // Ficam as duas agendadas, e nao se tenta a seguinte.
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $campaign->fresh()->status);
        $this->assertSame(Newsletter::STATUS_SCHEDULED, $next->fresh()->status);
        $this->assertSame(0, OutboundEmail::query()->count());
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

    public function test_a_campaign_more_than_2_hours_late_goes_back_to_draft_and_the_next_one_starts(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        // As 10:00: uma devia ter saido as 07:59 (bloqueada, ou o servidor
        // desligado); a de exatamente 2 horas ainda sai.
        $late = $this->scheduled('2026-12-02 07:59:00');
        $onTime = $this->scheduled('2026-12-02 08:00:00');
        Exceptions::fake();

        $this->assertSame($onTime->id, $this->scheduler()->startDue(CarbonImmutable::now()));

        $late->refresh();
        $this->assertSame(Newsletter::STATUS_DRAFT, $late->status);
        $this->assertNull($late->scheduled_at);
        $this->assertNull($late->started_at);
        $this->assertSame(0, $late->deliveries()->count());
        $this->assertSame(Newsletter::STATUS_SENDING, $onTime->fresh()->status);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), "#{$late->id}")
            && ! str_contains($exception->getMessage(), '@'));

        // Nao volta a avisar: ja nao esta agendada.
        $this->sender()->sendBatch();
        $this->assertNull($this->scheduler()->startDue(CarbonImmutable::now()));
        Exceptions::assertReportedCount(1);
        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
    }

    public function test_a_campaign_whose_segment_no_longer_holds_goes_back_to_draft_and_the_next_one_starts(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $category = Category::factory()->create();
        $broken = Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'segment' => ['key' => CampaignSegment::CATEGORY, 'category_id' => $category->id],
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => '2026-12-02 09:00:00',
        ]);
        $next = $this->scheduled('2026-12-02 09:30:00');
        // A categoria e apagada depois de agendar.
        $category->delete();
        Exceptions::fake();

        $this->assertSame($next->id, $this->scheduler()->startDue(CarbonImmutable::now()));

        $broken->refresh();
        $this->assertSame(Newsletter::STATUS_DRAFT, $broken->status);
        $this->assertNull($broken->scheduled_at);
        $this->assertSame(0, $broken->deliveries()->count());
        $this->assertSame(Newsletter::STATUS_SENDING, $next->fresh()->status);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), "#{$broken->id}")
            && ! str_contains($exception->getMessage(), '@'));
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
