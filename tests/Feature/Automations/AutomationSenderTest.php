<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\Feature\Email\OutboxTestMail;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\TestCase;

/**
 * O envio das linhas das automacoes: so as que ja chegaram a hora, pelo
 * `OutboxDelivery`, e cada uma volta a perguntar se a automacao esta ligada
 * e se ainda faz sentido.
 */
class AutomationSenderTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private ScriptedTransport $transport;

    private TestAutomation $automation;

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

        $this->automation = new TestAutomation;
        $this->automations()->register($this->automation);
        $this->automations()->enable(TestAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function sender(): AutomationSender
    {
        return app(AutomationSender::class);
    }

    private function schedule(int $subjectId, string $email, string $family = EmailFamily::TRANSACTIONAL, ?CarbonImmutable $runAt = null): OutboundEmail
    {
        $run = $this->automations()->schedule(
            $this->automation,
            new AutomationCandidate('order', $subjectId, 1, $email, $family, $runAt ?? CarbonImmutable::now()),
        );
        $this->assertNotNull($run);

        return OutboundEmail::query()->where('automation_run_id', $run->id)->sole();
    }

    /** Um cliente da base (`CustomerBase`): comprou na loja sem marcar a caixa. */
    private function customer(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $email,
            'status' => 'shipped',
        ]);
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'status' => 'completed',
            'marketing_opt_out' => false,
        ]);

        return $user;
    }

    public function test_a_due_row_is_sent_and_a_future_one_waits(): void
    {
        $now = $this->schedule(1, 'ana@exemplo.pt');
        $later = $this->schedule(2, 'rui@exemplo.pt', runAt: CarbonImmutable::parse('2026-12-02 11:00:00'));
        // Uma linha que nao e de automacao nunca sai por aqui.
        OutboundEmail::factory()->create(['email' => 'outro@exemplo.pt']);

        $this->assertSame(1, $this->sender()->sendBatch(10));

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $now->refresh()->status);
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $later->refresh()->status);

        CarbonImmutable::setTestNow('2026-12-02 11:00:00');

        $this->assertSame(1, $this->sender()->sendBatch(10));
        $this->assertSame(['ana@exemplo.pt', 'rui@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $later->refresh()->status);
    }

    public function test_the_batch_respects_the_limit_and_the_order(): void
    {
        $first = $this->schedule(1, 'a@exemplo.pt', runAt: CarbonImmutable::parse('2026-12-02 09:00:00'));
        $second = $this->schedule(2, 'b@exemplo.pt', runAt: CarbonImmutable::parse('2026-12-02 09:30:00'));
        $older = $this->schedule(3, 'c@exemplo.pt', runAt: CarbonImmutable::parse('2026-12-02 08:00:00'));

        $this->assertSame(0, $this->sender()->sendBatch(0));
        $this->assertSame(2, $this->sender()->sendBatch(2));

        $this->assertSame(['c@exemplo.pt', 'a@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $second->refresh()->status);
        $this->assertSame(OutboundEmail::STATUS_SENT, $first->refresh()->status);
        $this->assertSame(OutboundEmail::STATUS_SENT, $older->refresh()->status);
    }

    public function test_disabled_automation_skips_with_automation_off(): void
    {
        $row = $this->schedule(1, 'ana@exemplo.pt');

        $this->automations()->disable(TestAutomation::KEY, null);
        $this->sender()->sendBatch(10);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_AUTOMATION_OFF, $row->skip_reason);
        $this->assertSame([], $this->transport->handedOver);
    }

    public function test_subject_gone_or_not_applying_skips_with_no_longer_applies(): void
    {
        $order = Order::factory()->paid()->create();
        $refunded = $this->schedule($order->id, 'ana@exemplo.pt');
        $gone = $this->schedule(999, 'rui@exemplo.pt');
        $runGone = $this->schedule(3, 'bia@exemplo.pt');

        // O sujeito le-se como cada automacao o le: aqui, a encomenda, que
        // entretanto foi reembolsada; outra desapareceu; e uma corrida saiu.
        $this->automation->applies = fn (AutomationRun $run): bool => Order::query()->findOrFail($run->subject_id)->status !== 'refunded';
        $order->forceFill(['status' => 'refunded'])->save();
        AutomationRun::query()->whereKey($runGone->automation_run_id)->delete();

        $this->sender()->sendBatch(10);

        foreach ([$refunded, $gone, $runGone] as $row) {
            $row->refresh();
            $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status, $row->email);
            $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason, $row->email);
        }
        $this->assertSame([], $this->transport->handedOver);
    }

    public function test_customer_row_waits_for_quiet_hours_and_daily_cap(): void
    {
        $this->customer('ana@exemplo.pt');
        CarbonImmutable::setTestNow('2026-12-02 21:30:00');
        $row = $this->schedule(1, 'ana@exemplo.pt', EmailFamily::CUSTOMER);

        $this->sender()->sendBatch(10);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertSame('2026-12-03 09:00:00', $row->next_attempt_at?->format('Y-m-d H:i:s'));

        // As 09:00 ja saiu outro (de outra fonte) a mesma pessoa: espera pelo dia seguinte.
        CarbonImmutable::setTestNow('2026-12-03 09:00:00');
        OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::CUSTOMER,
            'kind' => 'repeat_offer',
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-03 09:00:00',
        ]);

        $this->sender()->sendBatch(10);

        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame('2026-12-04 09:00:00', $row->next_attempt_at?->format('Y-m-d H:i:s'));
        $this->assertSame([], $this->transport->handedOver);

        CarbonImmutable::setTestNow('2026-12-04 09:00:00');
        $this->sender()->sendBatch(10);
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
    }

    public function test_emails_send_shares_the_budget_with_the_newsletter(): void
    {
        config(['newsletter.per_minute' => 3]);

        foreach (['n1@exemplo.pt', 'n2@exemplo.pt', 'n3@exemplo.pt'] as $email) {
            NewsletterSubscription::factory()->create(['email' => $email]);
        }
        app(NewsletterSender::class)->start(Newsletter::factory()->create());
        $this->schedule(1, 'a1@exemplo.pt');
        $this->schedule(2, 'a2@exemplo.pt');

        $this->artisan('emails:send')
            ->expectsOutputToContain('Automações: 2')
            ->doesntExpectOutputToContain('@exemplo.pt')
            ->assertSuccessful();

        // Primeiro as automacoes, depois a newsletter com o que sobrou.
        $this->assertSame(['a1@exemplo.pt', 'a2@exemplo.pt', 'n1@exemplo.pt'], $this->transport->recipients());

        $this->artisan('emails:send')->assertSuccessful();
        $this->assertCount(5, $this->transport->recipients());
    }

    public function test_production_with_a_mailer_that_does_not_send_once_sends_nothing(): void
    {
        $row = $this->schedule(1, 'ana@exemplo.pt');
        $this->app->detectEnvironment(fn (): string => 'production');

        foreach (['log', 'array', 'failover', 'roundrobin'] as $mailer) {
            config(['mail.default' => $mailer]);

            $this->assertSame(0, $this->sender()->sendBatch(10), $mailer);
        }

        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->refresh()->status);
        $this->assertSame(0, $row->attempts);

        config(['mail.default' => 'scripted']);
        $this->assertSame(1, $this->sender()->sendBatch(10));
    }

    public function test_a_row_whose_check_always_throws_never_blocks_the_others(): void
    {
        $broken = $this->schedule(1, 'ana@exemplo.pt', runAt: CarbonImmutable::parse('2026-12-02 09:00:00'));
        $fine = $this->schedule(2, 'rui@exemplo.pt');
        $this->automation->applies = fn (AutomationRun $run): bool => $run->subject_id === 1
            ? throw new RuntimeException('Rebentou')
            : true;

        // A primeira rebenta e para a corrida; volta daqui a 5 minutos.
        $this->sender()->sendBatch(10);
        $this->assertSame([], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $broken->refresh()->status);

        // No minuto seguinte ja nao e a primeira: a outra sai.
        CarbonImmutable::setTestNow('2026-12-02 10:01:00');
        $this->sender()->sendBatch(10);
        $this->assertSame(['rui@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $fine->refresh()->status);

        // E, a repetir-se, acaba em `failed`.
        for ($attempt = 2; $attempt <= 5; $attempt++) {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
            $this->sender()->sendBatch(10);
        }

        $this->assertSame(OutboundEmail::STATUS_FAILED, $broken->refresh()->status);
        $this->assertSame(5, $broken->attempts);
    }

    public function test_a_mail_that_cannot_be_built_does_not_stop_the_batch(): void
    {
        $broken = $this->schedule(1, 'ana@exemplo.pt', runAt: CarbonImmutable::parse('2026-12-02 09:00:00'));
        $fine = $this->schedule(2, 'rui@exemplo.pt');
        $this->automation->makeMail = fn (AutomationRun $run): Mailable => $run->subject_id === 1
            ? throw new RuntimeException('Rebentou')
            : new OutboxTestMail;

        $this->assertSame(2, $this->sender()->sendBatch(10));

        $this->assertSame(['rui@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $fine->refresh()->status);
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $broken->refresh()->status);
        $this->assertSame('2026-12-02 10:05:00', $broken->next_attempt_at?->format('Y-m-d H:i:s'));
    }

    public function test_an_error_logs_the_run_id_and_never_the_address(): void
    {
        $row = $this->schedule(1, 'ana@exemplo.pt');
        $this->transport->script = [new UnexpectedResponseException('550 5.1.1 <ana@exemplo.pt>: Recipient address rejected', 550)];
        Log::spy();

        $this->sender()->sendBatch(10);

        $this->assertSame(OutboundEmail::STATUS_FAILED, $row->refresh()->status);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context['automation_run_id'] === $row->automation_run_id
            && ! array_key_exists('automation_id', $context)
            && ! str_contains($message.json_encode($context), 'ana@'))->once();
    }
}
