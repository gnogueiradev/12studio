<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\OptOutLink;
use App\Customers\RepeatOffers;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Suppressions;
use App\Marketing\ContactPrivacy;
use App\Models\Automation as AutomationState;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\EmailSuppression;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Newsletter\Subscriptions;
use App\Shop\ShopGate;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * O motor das automacoes: tudo nasce desligado, cada (automacao, sujeito,
 * passo) da uma so corrida, e agendar e uma transacao (a corrida e a linha
 * da caixa de saida, ou nada).
 */
class AutomationsTest extends TestCase
{
    use RefreshDatabase;

    private TestAutomation $automation;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->automation = new TestAutomation;
        $this->automations()->register($this->automation);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function candidate(int $subjectId, ?string $family = EmailFamily::CUSTOMER, string $email = 'ana@exemplo.pt', int $step = 1, ?CarbonImmutable $runAt = null): AutomationCandidate
    {
        return new AutomationCandidate('order', $subjectId, $step, $email, $family, $runAt ?? CarbonImmutable::now());
    }

    public function test_everything_starts_disabled_and_scan_schedules_nothing(): void
    {
        $this->automation->candidates = [$this->candidate(1)];

        foreach (array_keys($this->automations()->all()) as $key) {
            $this->assertFalse($this->automations()->enabled($key), $key);
        }

        $this->assertSame([], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertNull($this->automations()->schedule($this->automation, $this->candidate(1)));

        $this->assertDatabaseCount('automation_runs', 0);
        $this->assertDatabaseCount('outbound_emails', 0);
        $this->assertSame([], $this->automation->scheduledRuns);
    }

    public function test_an_unknown_key_is_refused(): void
    {
        $this->assertSame($this->automation, $this->automations()->get(TestAutomation::KEY));

        $this->expectException(InvalidArgumentException::class);
        $this->automations()->get('nao_existe');
    }

    public function test_a_candidate_is_scheduled_once_even_if_scanned_twice(): void
    {
        $owner = User::factory()->owner()->create();
        $this->automations()->enable(TestAutomation::KEY, $owner);
        $runAt = CarbonImmutable::parse('2026-12-02 11:30:00');
        $this->automation->candidates = [$this->candidate(7, email: ' Ana@Exemplo.PT ', runAt: $runAt)];

        $this->assertSame([TestAutomation::KEY => 1], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame([TestAutomation::KEY => 0], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertNull($this->automations()->schedule($this->automation, $this->candidate(7)));

        $run = AutomationRun::query()->sole();
        $this->assertSame(TestAutomation::KEY, $run->automation);
        $this->assertSame('order', $run->subject_type);
        $this->assertSame(7, $run->subject_id);
        $this->assertSame(1, $run->step);
        $this->assertSame('ana@exemplo.pt', $run->email);
        $this->assertSame(EmailFamily::CUSTOMER, $run->family);
        $this->assertNull($run->skip_reason);
        $this->assertSame([$run->id], $this->automation->scheduledRuns);

        $row = OutboundEmail::query()->sole();
        $this->assertSame('ana@exemplo.pt', $row->email);
        $this->assertSame(EmailFamily::CUSTOMER, $row->family);
        $this->assertSame('outbox_test', $row->kind);
        $this->assertSame(OutboundEmail::SOURCE_AUTOMATION, $row->source_type);
        $this->assertSame($run->id, $row->source_id);
        $this->assertSame($run->id, $row->automation_run_id);
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame('2026-12-02 11:30:00', $row->next_attempt_at?->format('Y-m-d H:i:s'));

        // Outro passo do mesmo sujeito e outra corrida.
        $this->assertNotNull($this->automations()->schedule($this->automation, $this->candidate(7, step: 2)));
        $this->assertDatabaseCount('automation_runs', 2);
    }

    public function test_a_candidate_without_family_leaves_a_skipped_run_and_no_email(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);
        $this->automation->candidates = [$this->candidate(3, family: null)];

        $this->assertSame([TestAutomation::KEY => 0], $this->automations()->scan(CarbonImmutable::now()));

        $run = AutomationRun::query()->sole();
        $this->assertNull($run->family);
        $this->assertSame(GateDecision::REASON_NO_BASE, $run->skip_reason);
        $this->assertDatabaseCount('outbound_emails', 0);
        $this->assertSame([], $this->automation->scheduledRuns);

        // E nao volta a tentar: a corrida ja existe.
        $this->automations()->scan(CarbonImmutable::now());
        $this->assertDatabaseCount('automation_runs', 1);
    }

    public function test_due_count_matches_what_scan_schedules(): void
    {
        $this->automation->candidates = [
            $this->candidate(1),
            $this->candidate(2, email: 'rui@exemplo.pt'),
            $this->candidate(3, family: null, email: 'bia@exemplo.pt'),
        ];

        // Desligada ja conta: e o "se ligares agora, saem N".
        $this->assertSame(2, $this->automations()->dueCount(TestAutomation::KEY, CarbonImmutable::now()));
        $this->assertDatabaseCount('automation_runs', 0);

        $this->automations()->enable(TestAutomation::KEY, null);
        // Um ja tinha corrida (de outra varredura): nao conta.
        $this->automations()->schedule($this->automation, $this->candidate(2, email: 'rui@exemplo.pt'));

        $this->assertSame(1, $this->automations()->dueCount(TestAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame([TestAutomation::KEY => 1], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->dueCount(TestAutomation::KEY, CarbonImmutable::now()));
    }

    public function test_an_erased_address_is_never_scheduled_again(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);
        $this->automation->candidates = [
            $this->candidate(1),
            $this->candidate(2, family: EmailFamily::TRANSACTIONAL),
            $this->candidate(3, family: null),
            $this->candidate(4, email: 'rui@exemplo.pt'),
            $this->candidate(5, family: EmailFamily::TRANSACTIONAL, email: 'bia@exemplo.pt'),
        ];

        $this->assertSame([TestAutomation::KEY => 4], $this->automations()->scan(CarbonImmutable::now()));

        // Um hard_bounce e mais forte do que a erasure: nao a pode esconder.
        app(Suppressions::class)->suppress('bia@exemplo.pt', EmailSuppression::REASON_HARD_BOUNCE);
        app(ContactPrivacy::class)->erase(' Ana@Exemplo.pt ');
        app(ContactPrivacy::class)->erase('bia@exemplo.pt');
        $this->assertSame(0, AutomationRun::query()->whereIn('email', ['ana@exemplo.pt', 'bia@exemplo.pt'])->count());

        // Os sujeitos continuam na janela do due(): o varrimento seguinte
        // nao pode voltar a escrever o endereco apagado.
        $this->assertSame([TestAutomation::KEY => 0], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertNull($this->automations()->schedule($this->automation, $this->candidate(1)));
        $this->assertNull($this->automations()->schedule($this->automation, $this->candidate(2, family: EmailFamily::TRANSACTIONAL)));

        $this->assertSame(0, AutomationRun::query()->whereIn('email', ['ana@exemplo.pt', 'bia@exemplo.pt'])->count());
        $this->assertSame(0, OutboundEmail::query()->whereIn('email', ['ana@exemplo.pt', 'bia@exemplo.pt'])->count());

        // Quem nao foi apagado fica como estava.
        $this->assertSame(1, AutomationRun::query()->where('email', 'rui@exemplo.pt')->count());
        $this->assertSame(1, OutboundEmail::query()->where('email', 'rui@exemplo.pt')->count());
    }

    public function test_due_count_ignores_erased_addresses(): void
    {
        $this->automation->candidates = [
            $this->candidate(1),
            $this->candidate(2, family: EmailFamily::TRANSACTIONAL),
            $this->candidate(3, email: 'rui@exemplo.pt'),
        ];

        $this->assertSame(3, $this->automations()->dueCount(TestAutomation::KEY, CarbonImmutable::now()));

        app(ContactPrivacy::class)->erase('ana@exemplo.pt');

        $this->assertSame(1, $this->automations()->dueCount(TestAutomation::KEY, CarbonImmutable::now()));

        $this->automations()->enable(TestAutomation::KEY, null);
        $this->assertSame([TestAutomation::KEY => 1], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->dueCount(TestAutomation::KEY, CarbonImmutable::now()));
    }

    public function test_a_failing_outbound_insert_rolls_back_the_run(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);
        OutboundEmail::creating(function (): void {
            throw new RuntimeException('A caixa de saida recusou a linha.');
        });

        try {
            $this->automations()->schedule($this->automation, $this->candidate(1));
            $this->fail('A linha da caixa de saida devia ter falhado.');
        } catch (RuntimeException) {
            // Esperado.
        }

        $this->assertDatabaseCount('automation_runs', 0);
        $this->assertDatabaseCount('outbound_emails', 0);
    }

    public function test_scheduled_runs_inside_the_transaction(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);
        $this->automation->onScheduled = function (): void {
            throw new RuntimeException('O codigo da oferta nao se criou.');
        };

        try {
            $this->automations()->schedule($this->automation, $this->candidate(1));
            $this->fail('O scheduled() devia ter lancado.');
        } catch (RuntimeException) {
            // Esperado.
        }

        $this->assertDatabaseCount('automation_runs', 0);
        $this->assertDatabaseCount('outbound_emails', 0);

        // No varrimento, o erro vai ao relatorio sem o email, e os outros seguem.
        Exceptions::fake();
        $this->automation->candidates = [$this->candidate(1), $this->candidate(2, family: null)];

        $this->assertSame([TestAutomation::KEY => 0], $this->automations()->scan(CarbonImmutable::now()));

        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), TestAutomation::KEY)
            && ! str_contains($exception->getMessage(), 'ana@'));
        $this->assertDatabaseCount('automation_runs', 1);
        $this->assertDatabaseCount('outbound_emails', 0);
    }

    public function test_a_failing_due_does_not_stop_the_scan(): void
    {
        Exceptions::fake();

        // A que rebenta vem antes na lista: as seguintes agendam na mesma.
        $this->automation->dueFails = new RuntimeException('Falhou para ana@exemplo.pt');
        $after = new class extends TestAutomation
        {
            public function key(): string
            {
                return 'teste_depois';
            }
        };
        $after->candidates = [$this->candidate(1)];
        $this->automations()->register($after);

        $this->automations()->enable(TestAutomation::KEY, null);
        $this->automations()->enable('teste_depois', null);

        $this->assertSame([TestAutomation::KEY => 0, 'teste_depois' => 1], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertDatabaseCount('automation_runs', 1);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), TestAutomation::KEY)
            && str_contains($exception->getMessage(), 'RuntimeException')
            && ! str_contains($exception->getMessage(), '@'));
        Exceptions::assertNotReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), '@'));
    }

    public function test_external_toggle_is_used_when_the_automation_has_one(): void
    {
        $this->automation->external = false;
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        // A tabela nao manda numa automacao com interruptor proprio.
        AutomationState::query()->create(['key' => TestAutomation::KEY, 'enabled_at' => now()]);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        $this->automations()->enable(TestAutomation::KEY, null);
        $this->assertTrue($this->automation->external);
        $this->assertTrue($this->automations()->enabled(TestAutomation::KEY));

        $this->automations()->disable(TestAutomation::KEY, null);
        $this->assertFalse($this->automation->external);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
    }

    public function test_the_table_toggle_records_who_and_keeps_the_first_date(): void
    {
        $owner = User::factory()->owner()->create();

        $this->automations()->enable(TestAutomation::KEY, $owner);
        $state = AutomationState::query()->where('key', TestAutomation::KEY)->sole();
        $this->assertSame($owner->id, $state->enabled_by);
        $this->assertSame('2026-12-02 10:00:00', $state->enabled_at?->format('Y-m-d H:i:s'));

        $this->travel(1)->hours();
        $this->automations()->enable(TestAutomation::KEY, $owner);
        $this->assertSame('2026-12-02 10:00:00', $state->refresh()->enabled_at?->format('Y-m-d H:i:s'));

        $this->automations()->disable(TestAutomation::KEY, null);
        $this->assertNull($state->refresh()->enabled_at);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        // Sem interruptor proprio, o setExternalEnabled nao existe.
        $this->expectException(LogicException::class);
        (new TestAutomation)->setExternalEnabled(true);
    }

    public function test_toggling_to_the_same_state_changes_nothing(): void
    {
        $owner = User::factory()->owner()->create();
        $other = User::factory()->admin()->create();

        $this->assertTrue($this->automations()->enable(TestAutomation::KEY, $owner));
        $state = AutomationState::query()->where('key', TestAutomation::KEY)->sole();
        $updatedAt = $state->updated_at?->format('Y-m-d H:i:s');

        // Ligar o que ja esta ligado: nem quem nem quando mudam.
        $this->travel(1)->hours();
        $this->assertFalse($this->automations()->enable(TestAutomation::KEY, $other));
        $state->refresh();
        $this->assertSame($owner->id, $state->enabled_by);
        $this->assertSame('2026-12-02 10:00:00', $state->enabled_at?->format('Y-m-d H:i:s'));
        $this->assertSame($updatedAt, $state->updated_at?->format('Y-m-d H:i:s'));

        $this->assertTrue($this->automations()->disable(TestAutomation::KEY, $owner));
        $this->assertFalse($this->automations()->disable(TestAutomation::KEY, $other));
        $this->assertSame($owner->id, $state->refresh()->enabled_by);

        // Uma desligada que nunca foi ligada: desligar nao cria a linha.
        AutomationState::query()->delete();
        $this->assertFalse($this->automations()->disable(TestAutomation::KEY, $other));
        $this->assertDatabaseCount('automations', 0);

        // O interruptor proprio: ja ligado, nao se volta a gravar.
        $offers = new class extends TestAutomation
        {
            public int $writes = 0;

            public function setExternalEnabled(bool $on): void
            {
                $this->writes++;
                parent::setExternalEnabled($on);
            }
        };
        $offers->external = true;
        $this->automations()->register($offers);
        $this->assertFalse($this->automations()->enable(TestAutomation::KEY, $other));
        $this->assertSame(0, $offers->writes);
        $this->assertTrue($this->automations()->disable(TestAutomation::KEY, $other));
        $this->assertSame(1, $offers->writes);
    }

    public function test_settings_are_kept_apart_from_the_toggle(): void
    {
        $this->assertSame([], $this->automations()->settings(TestAutomation::KEY));

        $this->automations()->saveSettings(TestAutomation::KEY, ['url' => 'https://exemplo.pt/opiniao']);

        $this->assertSame(['url' => 'https://exemplo.pt/opiniao'], $this->automations()->settings(TestAutomation::KEY));
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        $this->automations()->enable(TestAutomation::KEY, null);
        $this->assertSame(['url' => 'https://exemplo.pt/opiniao'], $this->automations()->settings(TestAutomation::KEY));
    }

    public function test_stats_count_scheduled_sent_waiting_and_skipped(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);

        foreach ([1, 2, 3, 4] as $id) {
            $this->automations()->schedule($this->automation, $this->candidate($id, email: "c{$id}@exemplo.pt"));
        }
        $this->automations()->schedule($this->automation, $this->candidate(5, family: null, email: 'c5@exemplo.pt'));

        $rows = OutboundEmail::query()->orderBy('id')->get();
        $rows[0]->forceFill(['status' => OutboundEmail::STATUS_SENT, 'sent_at' => now()])->save();
        $rows[1]->forceFill(['status' => OutboundEmail::STATUS_SKIPPED, 'skip_reason' => GateDecision::REASON_AUTOMATION_OFF])->save();

        // De outra automacao e de antes da janela: nao contam.
        AutomationRun::factory()->create(['automation' => 'outra']);
        AutomationRun::factory()->create(['automation' => TestAutomation::KEY, 'subject_id' => 99, 'created_at' => now()->subDays(40)]);

        $this->assertSame([
            'scheduled' => 4,
            'sent' => 1,
            'waiting' => 2,
            'skipped' => [GateDecision::REASON_AUTOMATION_OFF => 1, GateDecision::REASON_NO_BASE => 1],
        ], $this->automations()->stats(TestAutomation::KEY, CarbonImmutable::now()->subDays(30)));
    }

    public function test_scan_does_nothing_when_the_shop_is_closed(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);
        $this->automation->candidates = [$this->candidate(1)];

        $this->mock(ShopGate::class)->shouldReceive('allows')->with(null)->andReturn(false);

        $this->artisan('automations:scan')->assertSuccessful();
        $this->assertDatabaseCount('automation_runs', 0);

        $this->mock(ShopGate::class)->shouldReceive('allows')->with(null)->andReturn(true);

        // So contagens no output, que vai para o Discord se a tarefa falhar.
        $this->artisan('automations:scan')
            ->expectsOutputToContain(TestAutomation::KEY.': 1')
            ->doesntExpectOutputToContain('ana@')
            ->assertSuccessful();
        $this->assertDatabaseCount('automation_runs', 1);
    }

    public function test_the_commands_are_scheduled_and_runs_are_pruned(): void
    {
        $events = collect(app(Schedule::class)->events());
        $find = fn (string $needle) => $events->first(fn ($event): bool => str_contains((string) $event->command, $needle));

        $scan = $find('automations:scan');
        $this->assertNotNull($scan);
        $this->assertSame('*/10 * * * *', $scan->expression);
        $this->assertTrue($scan->withoutOverlapping);

        $send = $find('emails:send');
        $this->assertNotNull($send);
        $this->assertSame('* * * * *', $send->expression);
        $this->assertTrue($send->withoutOverlapping);
        $this->assertTrue($send->runInBackground);

        // O emails:send manda a newsletter: o newsletter:send sai do agendador.
        $this->assertNull($find('newsletter:send'));

        $this->assertStringContainsString('AutomationRun', (string) $find('model:prune')?->command);
    }

    public function test_runs_older_than_24_months_are_pruned_and_their_rows_let_go(): void
    {
        $this->automations()->enable(TestAutomation::KEY, null);
        $old = $this->automations()->schedule($this->automation, $this->candidate(1));
        $recent = $this->automations()->schedule($this->automation, $this->candidate(2));
        $this->assertNotNull($old);
        $this->assertNotNull($recent);
        AutomationRun::query()->whereKey($old->id)->update(['created_at' => now()->subMonths(25)]);

        $this->artisan('model:prune', ['--model' => [AutomationRun::class]])->assertExitCode(0);

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
        $this->assertNull(OutboundEmail::query()->where('source_id', $old->id)->sole()->automation_run_id);
        $this->assertSame($recent->id, OutboundEmail::query()->where('source_id', $recent->id)->sole()->automation_run_id);
    }

    public function test_the_opt_out_link_follows_the_family(): void
    {
        $user = User::factory()->create(['email' => 'Cliente@Exemplo.pt']);
        $order = Order::factory()->paid()->channel('website')->create(['user_id' => $user->id, 'email' => 'cliente@exemplo.pt', 'status' => 'shipped']);
        Checkout::factory()->create(['user_id' => $user->id, 'order_id' => $order->id, 'status' => 'completed', 'marketing_opt_out' => false]);
        $subscription = NewsletterSubscription::factory()->create(['email' => 'leitor@exemplo.pt']);
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@exemplo.pt']);

        $customer = OptOutLink::for(EmailFamily::CUSTOMER, ' cliente@exemplo.pt');
        $this->assertSame(app(RepeatOffers::class)->unsubscribeUrl($user), $customer);
        $this->assertStringNotContainsString('cliente', (string) $customer);

        $marketing = OptOutLink::for(EmailFamily::MARKETING, 'Leitor@Exemplo.pt');
        $this->assertSame(app(Subscriptions::class)->unsubscribeUrl($subscription), $marketing);

        $this->assertNull(OptOutLink::for(EmailFamily::CUSTOMER, 'ninguem@exemplo.pt'));
        $this->assertNull(OptOutLink::for(EmailFamily::MARKETING, 'pendente@exemplo.pt'));
        $this->assertNull(OptOutLink::for(EmailFamily::TRANSACTIONAL, 'cliente@exemplo.pt'));
        $this->assertNull(OptOutLink::for(EmailFamily::REQUEST, 'leitor@exemplo.pt'));

        $this->assertSame([], OptOutLink::headers(null));
        $this->assertSame([
            'List-Unsubscribe' => '<'.$marketing.'>',
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
        ], OptOutLink::headers($marketing));
    }
}
