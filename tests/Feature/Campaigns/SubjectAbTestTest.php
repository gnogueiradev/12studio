<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\AbTest;
use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Tracking\ClickTracking;
use App\Mail\NewsletterMail;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mime\Email;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\TestCase;

/**
 * O teste A/B do assunto: ligar (so com a medicao de cliques), o minimo de
 * pessoas, a divisao no arranque, a decisao do vencedor e o que sai
 * depois dela.
 */
class SubjectAbTestTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private ScriptedTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro): dentro das horas.
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $this->transport);
        config([
            'mail.mailers.scripted' => ['transport' => 'scripted'],
            'mail.default' => 'scripted',
        ]);

        $this->fakeDiscord();
        app(ClickTracking::class)->enable();
    }

    private function sender(): NewsletterSender
    {
        return app(NewsletterSender::class);
    }

    private function abTest(): AbTest
    {
        return app(AbTest::class);
    }

    /** Inscricoes confirmadas (todos os temas), numa so insercao. */
    private function subscribers(int $count, int $from = 1): void
    {
        $now = now();
        $rows = [];

        foreach (range($from, $from + $count - 1) as $number) {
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

    /** Uma campanha a sair, com linhas de teste (enviadas) escritas a mao. */
    private function sendingWithRows(int $sentA, int $sentB, int $clickersA, int $clickersB, int $restQueued = 0): Newsletter
    {
        $campaign = $this->abCampaign([
            'status' => Newsletter::STATUS_SENDING,
            'started_at' => now()->subHours(5),
            'html' => '<p>Olá</p>',
            'text' => 'Olá',
        ]);

        foreach (['A' => [$sentA, $clickersA], 'B' => [$sentB, $clickersB]] as $variant => [$sent, $clickers]) {
            foreach (range(1, $sent) as $n) {
                $row = OutboundEmail::factory()->create([
                    'email' => strtolower($variant)."{$n}@exemplo.pt",
                    'family' => EmailFamily::MARKETING,
                    'kind' => 'campaign',
                    'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
                    'source_id' => $campaign->id,
                    'status' => OutboundEmail::STATUS_SENT,
                    'sent_at' => now()->subHours(5),
                    'variant' => $variant,
                ]);

                if ($n <= $clickers) {
                    EmailLink::factory()->create(['outbound_email_id' => $row->id, 'clicks' => 1]);
                }
            }
        }

        foreach (range(1, $restQueued) as $n) {
            OutboundEmail::factory()->create([
                'email' => "resto{$n}@exemplo.pt",
                'family' => EmailFamily::MARKETING,
                'kind' => 'campaign',
                'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
                'source_id' => $campaign->id,
                'status' => OutboundEmail::STATUS_QUEUED,
                'next_attempt_at' => now()->subHour(),
                'variant' => null,
            ]);
        }

        return $campaign;
    }

    /** @return list<string> os assuntos dos emails que o servidor aceitou */
    private function subjectsSent(): array
    {
        return array_map(fn (Email $sent): string => (string) $sent->getSubject(), $this->transport->sent);
    }

    // --- Ligar o teste ---------------------------------------------------

    public function test_saving_a_second_subject_with_click_tracking_off_is_refused(): void
    {
        app(ClickTracking::class)->disable();
        $admin = User::factory()->admin()->create();
        $form = [
            'subject' => 'Assunto A',
            'subject_b' => 'Assunto B',
            'sections' => [['type' => 'heading', 'text' => 'Olá']],
        ];

        $this->actingAs($admin)->post(route('admin.newsletter.store'), $form)
            ->assertSessionHasErrors(['subject_b' => 'Liga a medição de cliques para testar dois assuntos.']);
        $this->assertSame(0, Newsletter::query()->count());

        $draft = Newsletter::factory()->create();
        $this->actingAs($admin)->put(route('admin.newsletter.update', $draft), $form)
            ->assertSessionHasErrors(['subject_b' => 'Liga a medição de cliques para testar dois assuntos.']);
        $this->assertNull($draft->refresh()->subject_b);
    }

    public function test_saving_a_second_subject_uses_the_defaults_and_an_empty_one_clears_the_test(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = Newsletter::factory()->create();
        $form = [
            'subject' => 'Assunto A',
            'subject_b' => '  Assunto B  ',
            'sections' => [['type' => 'heading', 'text' => 'Olá']],
        ];

        $this->actingAs($admin)->put(route('admin.newsletter.update', $draft), $form)->assertSessionHasNoErrors();

        $draft->refresh();
        $this->assertSame('Assunto B', $draft->subject_b);
        $this->assertSame(20, $draft->ab_share);
        $this->assertSame(4, $draft->ab_wait_hours);
        $this->assertTrue($draft->hasAbTest());

        $this->actingAs($admin)->put(route('admin.newsletter.update', $draft), [...$form, 'ab_share' => 30, 'ab_wait_hours' => 12])->assertSessionHasNoErrors();
        $this->assertSame([30, 12], [$draft->refresh()->ab_share, $draft->ab_wait_hours]);

        // Sem os campos no pedido (como os clientes de antes), nada muda.
        $this->actingAs($admin)->put(route('admin.newsletter.update', $draft), ['subject' => 'Outro A', 'sections' => []])->assertSessionHasNoErrors();
        $this->assertSame('Assunto B', $draft->refresh()->subject_b);

        // Vazio apaga o teste, com a percentagem e as horas.
        $this->actingAs($admin)->put(route('admin.newsletter.update', $draft), [...$form, 'subject_b' => '  '])->assertSessionHasNoErrors();
        $draft->refresh();
        $this->assertNull($draft->subject_b);
        $this->assertNull($draft->ab_share);
        $this->assertNull($draft->ab_wait_hours);
        $this->assertFalse($draft->hasAbTest());
    }

    public function test_the_share_and_the_wait_follow_the_allowed_values(): void
    {
        $admin = User::factory()->admin()->create();
        $draft = Newsletter::factory()->create();
        $form = ['subject' => 'A', 'subject_b' => 'B', 'sections' => []];

        foreach ([5, 15, 60] as $share) {
            $this->actingAs($admin)->put(route('admin.newsletter.update', $draft), [...$form, 'ab_share' => $share])
                ->assertSessionHasErrors(['ab_share' => 'Escolhe 10, 20, 30, 40 ou 50 por cento.']);
        }

        foreach ([0, 25] as $hours) {
            $this->actingAs($admin)->put(route('admin.newsletter.update', $draft), [...$form, 'ab_wait_hours' => $hours])
                ->assertSessionHasErrors(['ab_wait_hours' => 'Escolhe entre 1 e 24 horas.']);
        }

        $this->assertNull($draft->refresh()->subject_b);
    }

    public function test_a_test_with_fewer_than_100_people_is_refused_when_scheduling_and_sending(): void
    {
        $this->subscribers(99);
        $campaign = $this->abCampaign();
        $message = 'Um teste A/B precisa de pelo menos 100 pessoas.';

        try {
            $this->sender()->ensureCanSchedule($campaign, CarbonImmutable::parse('2026-12-12 10:00'));
            $this->fail('Devia recusar.');
        } catch (ValidationException $exception) {
            $this->assertSame($message, $exception->errors()['newsletter'][0]);
        }

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->post(route('admin.newsletter.schedule', $campaign), ['scheduled_at' => '2026-12-12T10:00'])
            ->assertSessionHasErrors(['newsletter' => $message]);
        $this->actingAs($admin)->post(route('admin.newsletter.send', $campaign))
            ->assertSessionHasErrors(['newsletter' => $message]);

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->status);
        $this->assertSame(0, OutboundEmail::query()->count());

        // Com 100 passa.
        $this->subscribers(1, 100);
        $this->sender()->ensureCanSchedule($campaign, CarbonImmutable::parse('2026-12-12 10:00'));
    }

    public function test_a_test_is_refused_at_the_start_if_click_tracking_was_turned_off_meanwhile(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign();
        app(ClickTracking::class)->disable();

        try {
            $this->sender()->start($campaign);
            $this->fail('Devia recusar.');
        } catch (ValidationException $exception) {
            $this->assertSame('Liga a medição de cliques para testar dois assuntos.', $exception->errors()['subject_b'][0]);
        }

        $this->assertSame(Newsletter::STATUS_DRAFT, $campaign->refresh()->status);
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    // --- O arranque ------------------------------------------------------

    public function test_the_start_splits_20_percent_of_1000_in_100_a_100_b_and_800_waiting(): void
    {
        $this->subscribers(1000);
        $campaign = $this->abCampaign();

        $this->sender()->start($campaign);

        $rows = $campaign->deliveries()->get();
        $this->assertSame(1000, $rows->count());
        $this->assertSame(1000, $campaign->refresh()->recipients_count);
        $this->assertSame(100, $rows->where('variant', 'A')->count());
        $this->assertSame(100, $rows->where('variant', 'B')->count());

        $rest = $rows->whereNull('variant');
        $this->assertSame(800, $rest->count());
        $this->assertSame(['2026-12-02 14:00:00'], $rest->map(fn (OutboundEmail $row): string => $row->next_attempt_at->format('Y-m-d H:i:s'))->unique()->values()->all());
        $this->assertSame([null], $rows->whereNotNull('variant')->map(fn (OutboundEmail $row) => $row->next_attempt_at)->unique()->values()->all());

        // O mesmo HTML para todos, e a campanha ainda sem vencedor.
        $this->assertNull($campaign->ab_winner);
        $this->assertNull($campaign->ab_decided_at);
        $this->assertSame(1000, $rows->pluck('email')->unique()->count());
    }

    public function test_the_split_is_even_rounded_up_and_the_same_for_the_same_campaign(): void
    {
        $people = array_map(fn (int $n): array => ['email' => "p{$n}@exemplo.pt", 'subscription_id' => $n], range(1, 101));
        $campaign = $this->abCampaign(['ab_share' => 10]);

        // 10 % de 101 = 10,1 -> 11 -> par: 12 (6 e 6).
        $split = $this->abTest()->assign($campaign, $people);
        $this->assertCount(101, $split);
        $variants = array_column($split, 'variant');
        $this->assertSame(6, count(array_keys($variants, 'A', true)));
        $this->assertSame(6, count(array_keys($variants, 'B', true)));
        $this->assertSame(89, count(array_keys($variants, null, true)));

        // Determinista: a mesma campanha da sempre o mesmo grupo, seja qual for a ordem.
        $again = $this->abTest()->assign($campaign, array_reverse($people));
        $this->assertEquals(
            collect($split)->pluck('variant', 'recipient.email')->all(),
            collect($again)->pluck('variant', 'recipient.email')->all(),
        );

        // Outra campanha baralha de outra maneira.
        $other = $this->abCampaign(['ab_share' => 10]);
        $this->assertNotEquals(
            collect($split)->pluck('variant', 'recipient.email')->all(),
            collect($this->abTest()->assign($other, $people))->pluck('variant', 'recipient.email')->all(),
        );

        // 50 % de 100 e 50 (25 e 25); nunca mais gente do que a que ha.
        $hundred = array_slice($people, 0, 100);
        $half = array_column($this->abTest()->assign($this->abCampaign(['ab_share' => 50]), $hundred), 'variant');
        $this->assertSame(25, count(array_keys($half, 'A', true)));
        $this->assertSame(25, count(array_keys($half, 'B', true)));
    }

    public function test_the_start_does_not_query_once_per_recipient(): void
    {
        $this->subscribers(300);
        $campaign = $this->abCampaign(['ab_share' => 50]);

        DB::enableQueryLog();
        $this->sender()->start($campaign);
        $inserts = collect(DB::getQueryLog())->filter(fn (array $query): bool => str_starts_with($query['query'], 'insert into "outbound_emails"'))->count();
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(2, $inserts);
        $this->assertSame(300, $campaign->deliveries()->count());
    }

    public function test_a_campaign_without_a_second_subject_starts_exactly_as_before(): void
    {
        $this->subscribers(120);
        $campaign = Newsletter::factory()->create(['type' => CampaignType::PROMO, 'subject' => 'Assunto A']);

        $this->sender()->start($campaign);

        $rows = $campaign->deliveries()->get();
        $this->assertSame(120, $rows->count());
        $this->assertSame([null], $rows->pluck('variant')->unique()->values()->all());
        $this->assertSame([null], $rows->map(fn (OutboundEmail $row) => $row->next_attempt_at)->unique()->values()->all());

        $this->sender()->sendBatch(500);
        $this->assertSame(['Assunto A'], array_values(array_unique($this->subjectsSent())));
        $this->assertCount(120, $this->transport->sent);
        $this->assertNull($campaign->refresh()->ab_decided_at);
    }

    // --- A decisao -------------------------------------------------------

    public function test_the_test_group_leaves_with_its_subject(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);

        $this->sender()->sendBatch(500);

        $subjects = array_count_values($this->subjectsSent());
        $this->assertSame(['Assunto A' => 25, 'Assunto B' => 25], $subjects);
        $this->assertSame(50, $campaign->deliveries()->where('status', OutboundEmail::STATUS_QUEUED)->whereNull('variant')->count());
        $this->assertNull($campaign->refresh()->ab_decided_at);
    }

    public function test_b_wins_with_a_strictly_higher_rate_of_people_who_clicked(): void
    {
        // A: 2 em 10 (20 %). B: 3 em 10 (30 %).
        $campaign = $this->sendingWithRows(10, 10, 2, 3);

        $this->assertTrue($this->abTest()->decide($campaign, now()));

        $campaign->refresh();
        $this->assertSame('B', $campaign->ab_winner);
        $this->assertNotNull($campaign->ab_decided_at);
    }

    public function test_the_rate_is_over_what_was_sent_not_over_the_clicks(): void
    {
        // A: 5 em 10 (50 %). B: 6 em 20 (30 %): B tem mais gente, mas menos taxa.
        $campaign = $this->sendingWithRows(10, 20, 5, 6);

        $this->abTest()->decide($campaign, now());

        $this->assertSame('A', $campaign->refresh()->ab_winner);
    }

    public function test_a_tie_gives_a_and_so_does_zero_clicks(): void
    {
        $tie = $this->sendingWithRows(10, 20, 1, 2);
        $this->abTest()->decide($tie, now());
        $this->assertSame('A', $tie->refresh()->ab_winner);

        $none = $this->sendingWithRows(10, 10, 0, 0);
        $this->abTest()->decide($none, now());
        $this->assertSame('A', $none->refresh()->ab_winner);
    }

    public function test_it_counts_people_not_clicks_nor_links(): void
    {
        $campaign = $this->sendingWithRows(10, 10, 1, 0);
        // B: uma pessoa com tres links e muitos cliques; A: uma pessoa com um clique.
        $person = $campaign->deliveries()->where('variant', 'B')->orderBy('id')->first();
        foreach (range(1, 3) as $n) {
            EmailLink::factory()->create(['outbound_email_id' => $person->id, 'clicks' => 20]);
        }
        // Um link sem cliques nao conta.
        EmailLink::factory()->create(['outbound_email_id' => $campaign->deliveries()->where('variant', 'B')->orderByDesc('id')->first()->id, 'clicks' => 0]);

        $results = $this->abTest()->results($campaign);

        $this->assertSame(['sent' => 10, 'clickers' => 1, 'rate' => 0.1], $results['A']);
        $this->assertSame(['sent' => 10, 'clickers' => 1, 'rate' => 0.1], $results['B']);
    }

    public function test_the_decision_is_idempotent_and_never_flips(): void
    {
        $campaign = $this->sendingWithRows(10, 10, 1, 5);
        $stale = Newsletter::query()->findOrFail($campaign->id);

        $this->assertTrue($this->abTest()->decide($campaign, now()));
        $this->assertSame('B', $campaign->refresh()->ab_winner);
        $decidedAt = $campaign->ab_decided_at;

        // Chegam mais cliques ao A, e uma segunda corrida (com um modelo velho)
        // volta a tentar: nao decide outra vez nem vira o vencedor.
        foreach ($campaign->deliveries()->where('variant', 'A')->get() as $row) {
            EmailLink::factory()->create(['outbound_email_id' => $row->id, 'clicks' => 9]);
        }

        $this->assertFalse($this->abTest()->decide($stale, now()->addMinute()));
        $campaign->refresh();
        $this->assertSame('B', $campaign->ab_winner);
        $this->assertEquals($decidedAt, $campaign->ab_decided_at);
    }

    public function test_it_does_not_decide_before_the_wait_is_over_but_decides_with_test_emails_still_pending(): void
    {
        $campaign = $this->sendingWithRows(10, 10, 1, 5);

        // Ainda dentro das 4 horas.
        $campaign->forceFill(['started_at' => now()->subHours(3)])->save();
        $this->assertSame(0, $this->abTest()->decideDue(now()));
        $this->assertNull($campaign->refresh()->ab_winner);

        // Passadas, com um email do teste ainda por sair (a noite, o limite
        // diario): decide na mesma, com o que ja foi enviado.
        $campaign->forceFill(['started_at' => now()->subHours(5)])->save();
        $pending = $campaign->deliveries()->where('variant', 'A')->first();
        $pending->forceFill(['status' => OutboundEmail::STATUS_QUEUED, 'sent_at' => null])->save();
        $this->assertSame(1, $this->abTest()->decideDue(now()));
        $campaign->refresh();
        $this->assertSame('B', $campaign->ab_winner);

        // A taxa e a do momento da decisao: 1 em 9 enviados (A) contra 5 em 10 (B).
        $this->assertSame(9, $this->abTest()->results($campaign)['A']['sent']);
    }

    public function test_a_test_email_deferred_by_the_gate_does_not_delay_the_decision_and_leaves_with_its_own_variant(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);

        // Um email do teste (B) adiado pelo gate para amanha.
        $late = $campaign->deliveries()->where('variant', 'B')->orderBy('id')->first();
        $late->forceFill(['next_attempt_at' => CarbonImmutable::parse('2026-12-03 09:00:00')])->save();
        $this->sender()->sendBatch(500);
        $this->transport->sent = [];

        // Os cliques do teste: so o A.
        foreach ($campaign->deliveries()->where('variant', 'A')->limit(3)->get() as $row) {
            EmailLink::factory()->create(['outbound_email_id' => $row->id, 'clicks' => 1]);
        }

        // As 14:00 decide, sem esperar por ele, e o resto sai com o vencedor.
        CarbonImmutable::setTestNow('2026-12-02 14:00:00');
        $this->sender()->sendBatch(500);

        $campaign->refresh();
        $this->assertSame('A', $campaign->ab_winner);
        $this->assertSame(['Assunto A' => 50], array_count_values($this->subjectsSent()));
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $late->refresh()->status);
        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->status);

        // Amanha sai, com o assunto da sua variante (B), nao o do vencedor.
        $this->transport->sent = [];
        CarbonImmutable::setTestNow('2026-12-03 09:00:00');
        $this->sender()->sendBatch(500);

        $this->assertSame(['Assunto B' => 1], array_count_values($this->subjectsSent()));
        $this->assertSame('B', $late->refresh()->variant);
        $this->assertSame(OutboundEmail::STATUS_SENT, $late->status);
        $this->assertSame(Newsletter::STATUS_SENT, $campaign->refresh()->status);
    }

    public function test_the_campaign_page_shows_the_test_with_each_subject_and_the_winner(): void
    {
        $campaign = $this->sendingWithRows(10, 20, 2, 6);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.newsletter.edit', $campaign))
            ->assertInertia(fn (Assert $page) => $page
                ->where('campaign.subjectB', 'Assunto B')
                ->where('campaign.abShare', 20)
                ->where('campaign.abWaitHours', 4)
                ->where('abTest.subjectA', 'Assunto A')
                ->where('abTest.subjectB', 'Assunto B')
                ->where('abTest.a', ['sent' => 10, 'clickers' => 2, 'rate' => 0.2])
                ->where('abTest.b', ['sent' => 20, 'clickers' => 6, 'rate' => 0.3])
                ->where('abTest.winner', null)
                ->where('abTest.decidedAt', null)
                ->etc());

        $this->abTest()->decide($campaign, now());

        $this->actingAs($admin)->get(route('admin.newsletter.edit', $campaign))
            ->assertInertia(fn (Assert $page) => $page
                ->where('abTest.winner', 'B')
                ->where('abTest.decidedAt', '2026-12-02 10:00')
                ->etc());

        // Sem segundo assunto, nada disto.
        $plain = Newsletter::factory()->create();
        $this->actingAs($admin)->get(route('admin.newsletter.edit', $plain))
            ->assertInertia(fn (Assert $page) => $page
                ->where('campaign.subjectB', null)
                ->where('campaign.abShare', null)
                ->where('abTest', null)
                ->etc());
    }

    // --- O resto ---------------------------------------------------------

    public function test_the_rest_does_not_leave_before_the_decision_even_when_it_is_due(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);
        $this->sender()->sendBatch(500);
        $this->assertCount(50, $this->transport->sent);

        // A vez do resto chega antes da decisao (11:00, a decisao e as 14:00):
        // adia-se (nem salta, nem sai com o assunto A).
        $campaign->deliveries()->whereNull('variant')->update(['next_attempt_at' => '2026-12-02 11:00:00']);
        $this->transport->sent = [];
        CarbonImmutable::setTestNow('2026-12-02 12:00:00');

        $this->sender()->sendBatch(500);

        $this->assertSame([], $this->transport->sent);
        $this->assertNull($campaign->refresh()->ab_winner);
        $rest = $campaign->deliveries()->whereNull('variant')->get();
        $this->assertSame([OutboundEmail::STATUS_QUEUED], $rest->pluck('status')->unique()->values()->all());
        $this->assertSame([0], $rest->pluck('attempts')->unique()->values()->all());
        $this->assertSame([null], $rest->pluck('skip_reason')->unique()->values()->all());
        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->status);
    }

    public function test_the_rest_leaves_with_the_winning_subject_through_the_gate(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);
        $this->sender()->sendBatch(500);
        $this->transport->sent = [];

        // Os cliques do teste: so o B.
        foreach ($campaign->deliveries()->where('variant', 'B')->limit(3)->get() as $row) {
            EmailLink::factory()->create(['outbound_email_id' => $row->id, 'clicks' => 2]);
        }

        // As 13:59 ainda nao: o resto espera pelas 14:00.
        CarbonImmutable::setTestNow('2026-12-02 13:59:00');
        $this->sender()->sendBatch(500);
        $this->assertSame([], $this->transport->sent);
        $this->assertNull($campaign->refresh()->ab_winner);

        // As 14:00 decide e o resto sai com o assunto do vencedor.
        CarbonImmutable::setTestNow('2026-12-02 14:00:00');
        $this->sender()->sendBatch(500);

        $campaign->refresh();
        $this->assertSame('B', $campaign->ab_winner);
        $this->assertSame(['Assunto B' => 50], array_count_values($this->subjectsSent()));
        $this->assertSame(Newsletter::STATUS_SENT, $campaign->status);
        $this->assertSame(100, $campaign->sent_count);
    }

    public function test_the_rest_goes_through_the_quiet_hours_gate_after_the_decision(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50, 'ab_wait_hours' => 12]);
        $this->sender()->start($campaign);
        $this->sender()->sendBatch(500);
        $this->transport->sent = [];

        // 22:00 de Lisboa: ha decisao, mas fora de horas o gate adia o resto.
        CarbonImmutable::setTestNow('2026-12-02 22:00:00');
        $this->sender()->sendBatch(500);

        $campaign->refresh();
        $this->assertSame('A', $campaign->ab_winner);
        $this->assertSame([], $this->transport->sent);
        $rest = $campaign->deliveries()->whereNull('variant')->get();
        $this->assertSame([OutboundEmail::STATUS_QUEUED], $rest->pluck('status')->unique()->values()->all());
        $this->assertSame(['2026-12-03 09:00:00'], $rest->map(fn (OutboundEmail $row): string => $row->next_attempt_at->format('Y-m-d H:i:s'))->unique()->values()->all());

        CarbonImmutable::setTestNow('2026-12-03 09:00:00');
        $this->sender()->sendBatch(500);
        $this->assertSame(['Assunto A' => 50], array_count_values($this->subjectsSent()));
    }

    // --- Cancelar --------------------------------------------------------

    public function test_cancelling_a_scheduled_test_leaves_nothing_behind(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->schedule($campaign, CarbonImmutable::parse('2026-12-12 10:00'));

        $this->sender()->cancel($campaign);

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_CANCELLED, $campaign->status);
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_stopping_a_test_midway_skips_everything_queued_and_keeps_what_was_sent(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);
        $this->sender()->sendBatch(500);
        $this->assertCount(50, $this->transport->sent);
        $this->transport->sent = [];

        $this->sender()->cancel($campaign);

        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_CANCELLED, $campaign->status);
        $this->assertNotNull($campaign->cancelled_at);
        $this->assertSame(0, $campaign->deliveries()->where('status', OutboundEmail::STATUS_QUEUED)->count());
        $this->assertSame(50, $campaign->deliveries()->where('status', OutboundEmail::STATUS_SENT)->count());
        $skipped = $campaign->deliveries()->where('status', OutboundEmail::STATUS_SKIPPED)->get();
        $this->assertCount(50, $skipped);
        $this->assertSame([GateDecision::REASON_CAMPAIGN_STOPPED], $skipped->pluck('skip_reason')->unique()->values()->all());
        $this->assertSame(50, $campaign->sent_count);

        // Nem passada a espera nem com o resto a vez: nao decide e nao sai nada.
        CarbonImmutable::setTestNow('2026-12-02 15:00:00');
        $this->sender()->sendBatch(500);
        $this->assertSame([], $this->transport->sent);
        $this->assertNull($campaign->refresh()->ab_winner);
        $this->assertSame(50, $campaign->deliveries()->where('status', OutboundEmail::STATUS_SENT)->count());
    }

    public function test_stopping_a_test_while_the_rest_is_going_out_lets_nothing_else_leave(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);
        $this->sender()->sendBatch(500);
        $this->transport->sent = [];

        // Decidida, com o resto por sair.
        CarbonImmutable::setTestNow('2026-12-02 14:00:00');
        $this->assertSame(1, $this->abTest()->decideDue(now()));

        // Para-se de dentro do primeiro envio: o resto do lote ja escolhido
        // encontra as linhas saltadas e nao sai.
        $this->transport->beforeSend = fn () => $this->sender()->cancel($campaign);
        $this->sender()->sendBatch(500);

        $this->assertCount(1, $this->transport->sent);
        $campaign->refresh();
        $this->assertSame(Newsletter::STATUS_CANCELLED, $campaign->status);
        $this->assertSame(0, $campaign->deliveries()->where('status', OutboundEmail::STATUS_QUEUED)->count());
        $this->assertSame(49, $campaign->deliveries()->where('skip_reason', GateDecision::REASON_CAMPAIGN_STOPPED)->count());

        $this->transport->sent = [];
        $this->sender()->sendBatch(500);
        $this->assertSame([], $this->transport->sent);
    }

    public function test_a_stopped_campaign_cannot_be_deleted_but_a_cancelled_one_that_never_started_can(): void
    {
        $this->subscribers(100);
        $admin = User::factory()->admin()->create();
        $stopped = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($stopped);
        $this->sender()->sendBatch(500);
        $this->sender()->cancel($stopped);

        $this->actingAs($admin)->delete(route('admin.newsletter.destroy', $stopped))->assertForbidden();
        $this->assertSame(1, Newsletter::query()->whereKey($stopped->id)->count());
        $this->assertSame(100, $stopped->deliveries()->count());

        $never = Newsletter::factory()->create(['status' => Newsletter::STATUS_CANCELLED, 'cancelled_at' => now()]);
        $this->actingAs($admin)->delete(route('admin.newsletter.destroy', $never))->assertRedirect(route('admin.newsletter.index'));
        $this->assertSame(0, Newsletter::query()->whereKey($never->id)->count());
    }

    public function test_a_stopped_campaign_keeps_its_results_in_the_page_and_the_list(): void
    {
        $this->subscribers(100);
        $admin = User::factory()->admin()->create();
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);
        $this->sender()->sendBatch(500);
        $row = $campaign->deliveries()->where('variant', 'B')->first();
        EmailLink::factory()->create(['outbound_email_id' => $row->id, 'clicks' => 2]);
        $this->sender()->cancel($campaign);

        $this->actingAs($admin)->get(route('admin.newsletter.edit', $campaign))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.clickers', 1)
                ->where('abTest.a.sent', 25)
                ->where('abTest.b.clickers', 1)
                ->where('abTest.winner', null)
                ->where('delivery.sent', 50)
                ->etc());

        $this->actingAs($admin)->get(route('admin.newsletter.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('newsletters.0.stats.clickers', 1)
                ->whereNot('newsletters.0.startedAt', null)
                ->etc());
    }

    public function test_retrying_failed_emails_does_nothing_on_a_stopped_campaign(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);
        $campaign->deliveries()->whereNotNull('variant')->limit(2)->update(['status' => OutboundEmail::STATUS_FAILED]);
        $this->sender()->cancel($campaign);

        try {
            $this->sender()->retryFailed($campaign);
            $this->fail('Devia recusar.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('parada', $exception->errors()['newsletter'][0]);
        }

        $this->assertSame(2, $campaign->deliveries()->where('status', OutboundEmail::STATUS_FAILED)->count());
        $this->assertSame(Newsletter::STATUS_CANCELLED, $campaign->refresh()->status);
    }

    public function test_a_campaign_without_a_test_that_is_sending_is_still_not_stopped(): void
    {
        $this->subscribers(100);
        $campaign = Newsletter::factory()->create(['type' => CampaignType::PROMO]);
        $this->sender()->start($campaign);

        try {
            $this->sender()->cancel($campaign);
            $this->fail('Devia recusar.');
        } catch (ValidationException) {
            // esperado
        }

        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->refresh()->status);
        $this->assertSame(100, $campaign->deliveries()->where('status', OutboundEmail::STATUS_QUEUED)->count());
    }

    public function test_the_admin_stops_a_test_that_is_sending_through_the_same_route(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->start($campaign);
        $admin = User::factory()->admin()->create();

        $this->actingAs(User::factory()->create())->post(route('admin.newsletter.cancel', $campaign))->assertRedirect();
        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->refresh()->status);

        $this->actingAs($admin)->post(route('admin.newsletter.cancel', $campaign))->assertSessionHasNoErrors();
        $this->assertSame(Newsletter::STATUS_CANCELLED, $campaign->refresh()->status);
    }

    public function test_the_test_send_of_a_test_campaign_sends_one_email_per_subject(): void
    {
        Mail::fake();
        $campaign = $this->abCampaign();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post(route('admin.newsletter.test', $campaign))->assertSessionHasNoErrors();

        Mail::assertSent(NewsletterMail::class, 2);
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->subject === '[Teste] [A] Assunto A');
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->subject === '[Teste] [B] Assunto B');
    }

    public function test_a_scheduled_test_starts_through_the_scheduler_with_the_split(): void
    {
        $this->subscribers(100);
        $campaign = $this->abCampaign(['ab_share' => 50]);
        $this->sender()->schedule($campaign, CarbonImmutable::parse('2026-12-02 10:30'));
        CarbonImmutable::setTestNow('2026-12-02 10:30:00');

        $this->artisan('emails:send')->assertSuccessful();

        $campaign->refresh();
        $this->assertSame(25, $campaign->deliveries()->where('variant', 'A')->count());
        $this->assertSame(25, $campaign->deliveries()->where('variant', 'B')->count());
        $this->assertSame(50, $campaign->deliveries()->whereNull('variant')->count());
        // Decidiu na mesma corrida? Ainda nao: faltam as 4 horas.
        $this->assertNull($campaign->ab_winner);
    }
}
