<?php

namespace Tests\Feature\Email;

use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxGate;
use App\Email\SendingRules;
use App\Email\Suppressions;
use App\Marketing\CartReminderSwitch;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\EmailSuppression;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\ReminderOptOut;
use App\Models\User;
use App\Newsletter\NewsletterTopics;
use App\Services\SettingService;
use App\Shop\CartEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * As regras de cada email, na hora de sair: supressao e base legal saltam de
 * vez; horas de silencio e limite diario fazem esperar, nunca saltar.
 */
class OutboxGateTest extends TestCase
{
    use RefreshDatabase;

    private function gate(): OutboxGate
    {
        return app(OutboxGate::class);
    }

    private function at(string $utc): CarbonImmutable
    {
        $now = CarbonImmutable::parse($utc, 'UTC');
        CarbonImmutable::setTestNow($now);

        return $now;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function marketing(string $email = 'ana@exemplo.pt', array $attributes = []): OutboundEmail
    {
        $subscription = NewsletterSubscription::query()->where('email', $email)->first()
            ?? NewsletterSubscription::factory()->create(['email' => $email]);

        return OutboundEmail::factory()->create([
            'email' => $email,
            'family' => EmailFamily::MARKETING,
            'kind' => OutboundEmail::KIND_NEWSLETTER,
            'newsletter_subscription_id' => $subscription->id,
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function row(string $family, string $email = 'ana@exemplo.pt', array $attributes = []): OutboundEmail
    {
        return OutboundEmail::factory()->create([
            'email' => $email,
            'family' => $family,
            'kind' => 'teste',
            ...$attributes,
        ]);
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

    private function assertDeferred(GateDecision $decision, string $untilUtc, string $reason): void
    {
        $this->assertSame(GateDecision::DEFER, $decision->action);
        $this->assertSame($reason, $decision->reason);
        $this->assertNotNull($decision->until);
        $this->assertSame($untilUtc, $decision->until->utc()->format('Y-m-d H:i:s'));
    }

    public function test_the_rules_are_configurable(): void
    {
        $this->assertSame('Europe/Lisbon', config('email.timezone'));
        $this->assertSame([9, 20], config('email.quiet_hours'));
        $this->assertSame(1, config('email.daily_cap'));
    }

    public function test_a_suppressed_address_is_skipped(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        $suppressions = app(Suppressions::class);
        $suppressions->suppress('ana@exemplo.pt', EmailSuppression::REASON_COMPLAINT);

        $decision = $this->gate()->check($this->marketing('ana@exemplo.pt'), $now);

        $this->assertSame(GateDecision::SKIP, $decision->action);
        $this->assertSame(GateDecision::REASON_SUPPRESSED, $decision->reason);
        $this->assertNull($decision->until);

        // Nos transacionais so o hard_bounce bloqueia (a regra das supressoes).
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->row(EmailFamily::TRANSACTIONAL), $now)->action);
        $suppressions->suppress('ana@exemplo.pt', EmailSuppression::REASON_HARD_BOUNCE);
        $this->assertSame(GateDecision::REASON_SUPPRESSED, $this->gate()->check($this->row(EmailFamily::TRANSACTIONAL), $now)->reason);
        $this->assertSame(GateDecision::REASON_SUPPRESSED, $this->gate()->check($this->row(EmailFamily::REQUEST), $now)->reason);
    }

    public function test_marketing_needs_a_confirmed_subscription_now(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        $row = $this->marketing('ana@exemplo.pt');

        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);

        NewsletterSubscription::query()->whereKey($row->newsletter_subscription_id)
            ->update(['status' => NewsletterSubscription::STATUS_UNSUBSCRIBED]);

        $decision = $this->gate()->check($row, $now);
        $this->assertSame(GateDecision::SKIP, $decision->action);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $decision->reason);

        // Sem inscricao na linha, procura-se pelo email (normalizado).
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($this->row(EmailFamily::MARKETING, 'rui@exemplo.pt'), $now)->reason);
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->row(EmailFamily::MARKETING, ' Rui@Exemplo.pt'), $now)->action);
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@exemplo.pt']);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($this->row(EmailFamily::MARKETING, 'pendente@exemplo.pt'), $now)->reason);
    }

    public function test_marketing_row_skips_with_no_topic_when_the_subscription_does_not_accept_it(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt', 'consent_version' => 1, 'topics' => null]);

        $decision = $this->gate()->check($this->marketing('ana@exemplo.pt', ['topic' => NewsletterTopics::PROMOS]), $now);

        $this->assertSame(GateDecision::SKIP, $decision->action);
        $this->assertSame(GateDecision::REASON_NO_TOPIC, $decision->reason);

        // Pelo email, sem inscricao na linha, tambem.
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt', 'topics' => [NewsletterTopics::NEWS]]);
        $this->assertSame(GateDecision::REASON_NO_TOPIC, $this->gate()->check($this->row(EmailFamily::MARKETING, ' Rui@Exemplo.pt', ['topic' => NewsletterTopics::PROMOS]), $now)->reason);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->row(EmailFamily::MARKETING, 'rui@exemplo.pt', ['topic' => NewsletterTopics::NEWS]), $now)->action);

        // O consentimento vem antes do tema.
        NewsletterSubscription::query()->where('email', 'ana@exemplo.pt')->update(['status' => NewsletterSubscription::STATUS_UNSUBSCRIBED]);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($this->marketing('ana@exemplo.pt', ['topic' => NewsletterTopics::PROMOS]), $now)->reason);
    }

    public function test_marketing_row_without_topic_counts_as_monthly(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        NewsletterSubscription::factory()->create(['email' => 'novidades@exemplo.pt', 'topics' => [NewsletterTopics::NEWS]]);
        NewsletterSubscription::factory()->create(['email' => 'antiga@exemplo.pt', 'consent_version' => 1, 'topics' => null]);

        $decision = $this->gate()->check($this->marketing('novidades@exemplo.pt'), $now);
        $this->assertSame(GateDecision::SKIP, $decision->action);
        $this->assertSame(GateDecision::REASON_NO_TOPIC, $decision->reason);

        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->marketing('antiga@exemplo.pt'), $now)->action);
    }

    public function test_customer_family_needs_the_customer_base(): void
    {
        $now = $this->at('2026-12-02 10:00:00');

        $decision = $this->gate()->check($this->row(EmailFamily::CUSTOMER, 'curioso@exemplo.pt'), $now);
        $this->assertSame(GateDecision::SKIP, $decision->action);
        $this->assertSame(GateDecision::REASON_NO_CUSTOMER_BASE, $decision->reason);

        $this->customer('cliente@exemplo.pt');
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->row(EmailFamily::CUSTOMER, 'cliente@exemplo.pt'), $now)->action);

        // A newsletter nao chega para ser cliente, nem o cliente precisa dela.
        NewsletterSubscription::factory()->create(['email' => 'leitor@exemplo.pt']);
        $this->assertSame(GateDecision::REASON_NO_CUSTOMER_BASE, $this->gate()->check($this->row(EmailFamily::CUSTOMER, 'leitor@exemplo.pt'), $now)->reason);
    }

    public function test_marketing_at_21h30_in_december_waits_for_9h_lisbon(): void
    {
        // Em dezembro, Lisboa = UTC.
        $now = $this->at('2026-12-05 21:30:00');

        $this->assertDeferred($this->gate()->check($this->marketing(), $now), '2026-12-06 09:00:00', GateDecision::REASON_QUIET_HOURS);
    }

    public function test_marketing_at_8h30_in_july_waits_for_9h_lisbon(): void
    {
        // Em julho, Lisboa = UTC+1: 07:30 UTC sao 08:30 em Lisboa.
        $now = $this->at('2027-07-01 07:30:00');

        $this->assertDeferred($this->gate()->check($this->marketing(), $now), '2027-07-01 08:00:00', GateDecision::REASON_QUIET_HOURS);
    }

    public function test_the_quiet_hours_end_at_20h_and_start_at_9h(): void
    {
        $this->at('2026-12-05 09:00:00');
        $row = $this->marketing();

        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, CarbonImmutable::parse('2026-12-05 09:00:00', 'UTC'))->action);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, CarbonImmutable::parse('2026-12-05 19:59:59', 'UTC'))->action);
        $this->assertDeferred($this->gate()->check($row, CarbonImmutable::parse('2026-12-05 20:00:00', 'UTC')), '2026-12-06 09:00:00', GateDecision::REASON_QUIET_HOURS);
        // Em julho, 19:30 UTC ja sao 20:30 em Lisboa.
        $this->assertDeferred($this->gate()->check($row, CarbonImmutable::parse('2027-07-01 19:30:00', 'UTC')), '2027-07-02 08:00:00', GateDecision::REASON_QUIET_HOURS);
        // E a customer tambem espera.
        $this->customer('cliente@exemplo.pt');
        $this->assertDeferred(
            $this->gate()->check($this->row(EmailFamily::CUSTOMER, 'cliente@exemplo.pt'), CarbonImmutable::parse('2026-12-05 06:00:00', 'UTC')),
            '2026-12-05 09:00:00',
            GateDecision::REASON_QUIET_HOURS,
        );
    }

    public function test_a_second_marketing_or_customer_email_the_same_lisbon_day_waits(): void
    {
        $now = $this->at('2026-12-02 15:00:00');
        $this->customer('ana@exemplo.pt');
        // Ja saiu um as 10:00 de hoje (de outra fonte, familia customer).
        $this->row(EmailFamily::CUSTOMER, 'ana@exemplo.pt', [
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-02 10:00:00',
            'reserved_at' => '2026-12-02 10:00:00',
        ]);

        $this->assertDeferred($this->gate()->check($this->marketing('ana@exemplo.pt'), $now), '2026-12-03 09:00:00', GateDecision::REASON_DAILY_CAP);
        $this->assertDeferred($this->gate()->check($this->row(EmailFamily::CUSTOMER, 'ana@exemplo.pt'), $now), '2026-12-03 09:00:00', GateDecision::REASON_DAILY_CAP);

        // Outra pessoa nao conta.
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->marketing('rui@exemplo.pt'), $now)->action);
    }

    public function test_the_hours_and_the_cap_follow_the_sending_rules(): void
    {
        // A hora de inicio, o fim e o limite diário vêm das SendingRules.
        app(SendingRules::class)->update(10, 18, 2);

        // Em dezembro, Lisboa = UTC.
        $this->at('2026-12-05 09:30:00');
        $this->assertDeferred(
            $this->gate()->check($this->marketing('ana@exemplo.pt'), CarbonImmutable::parse('2026-12-05 09:30:00', 'UTC')),
            '2026-12-05 10:00:00',
            GateDecision::REASON_QUIET_HOURS,
        );
        $this->at('2026-12-05 10:00:00');
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->marketing('ana@exemplo.pt'), CarbonImmutable::parse('2026-12-05 10:00:00', 'UTC'))->action);
        $this->at('2026-12-05 18:00:00');
        $this->assertDeferred(
            $this->gate()->check($this->marketing('ana@exemplo.pt'), CarbonImmutable::parse('2026-12-05 18:00:00', 'UTC')),
            '2026-12-06 10:00:00',
            GateDecision::REASON_QUIET_HOURS,
        );

        // O limite diário conta `marketing` e `customer` juntos, por endereco.
        $now = $this->at('2026-12-02 15:00:00');
        $this->customer('ana@exemplo.pt');
        $this->row(EmailFamily::CUSTOMER, 'ana@exemplo.pt', [
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-02 10:00:00',
            'reserved_at' => '2026-12-02 10:00:00',
        ]);
        // Com um ja saiu hoje, sobra mais um (cap 2): sai.
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->marketing('ana@exemplo.pt'), $now)->action);
        // Com dois ja saiu hoje, nao entra mais nada ate amanha (pela hora de inicio).
        $this->row(EmailFamily::CUSTOMER, 'ana@exemplo.pt', [
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-02 11:00:00',
            'reserved_at' => '2026-12-02 11:00:00',
        ]);
        $this->assertDeferred(
            $this->gate()->check($this->marketing('ana@exemplo.pt'), $now),
            '2026-12-03 10:00:00',
            GateDecision::REASON_DAILY_CAP,
        );
    }

    public function test_a_row_still_sending_counts_for_the_cap_but_the_row_itself_does_not(): void
    {
        $now = $this->at('2026-12-02 15:00:00');
        // A propria linha, reservada agora: nao conta contra si mesma.
        $self = $this->marketing('ana@exemplo.pt', [
            'status' => OutboundEmail::STATUS_SENDING,
            'reserved_at' => '2026-12-02 15:00:00',
        ]);
        // Ontem, um transacional e um falhado: nada disto conta.
        $this->row(EmailFamily::MARKETING, 'ana@exemplo.pt', ['status' => OutboundEmail::STATUS_SENT, 'sent_at' => '2026-12-01 18:00:00', 'kind' => 'ontem']);
        $this->row(EmailFamily::TRANSACTIONAL, 'ana@exemplo.pt', ['status' => OutboundEmail::STATUS_SENT, 'sent_at' => '2026-12-02 11:00:00']);
        $this->row(EmailFamily::MARKETING, 'ana@exemplo.pt', ['status' => OutboundEmail::STATUS_FAILED, 'reserved_at' => '2026-12-02 11:00:00', 'kind' => 'falhado']);

        $this->assertSame(GateDecision::SEND, $this->gate()->check($self, $now)->action);

        // Uma outra ainda a sair (sem sent_at) ja conta, pela reserva.
        $this->row(EmailFamily::MARKETING, 'ana@exemplo.pt', ['status' => OutboundEmail::STATUS_SENDING, 'reserved_at' => '2026-12-02 14:59:00', 'kind' => 'a sair']);

        $this->assertDeferred($this->gate()->check($self, $now), '2026-12-03 09:00:00', GateDecision::REASON_DAILY_CAP);
    }

    public function test_an_unknown_row_the_same_lisbon_day_counts_for_the_cap(): void
    {
        $now = $this->at('2026-12-02 15:00:00');
        // Ficou a meio de uma falha as 10:00: pode ter sido entregue.
        $this->row(EmailFamily::MARKETING, 'ana@exemplo.pt', [
            'status' => OutboundEmail::STATUS_UNKNOWN,
            'reserved_at' => '2026-12-02 10:00:00',
            'kind' => 'incerto',
        ]);

        $this->assertDeferred($this->gate()->check($this->marketing('ana@exemplo.pt'), $now), '2026-12-03 09:00:00', GateDecision::REASON_DAILY_CAP);
    }

    public function test_the_morning_of_the_summer_time_change_waits_for_9h_lisbon(): void
    {
        // 28 de marco de 2027: Lisboa passa a UTC+1 a 01:00 UTC. As 07:30 UTC
        // sao 08:30 em Lisboa.
        $now = $this->at('2027-03-28 07:30:00');

        $this->assertDeferred($this->gate()->check($this->marketing(), $now), '2027-03-28 08:00:00', GateDecision::REASON_QUIET_HOURS);
    }

    public function test_the_day_of_the_cap_is_counted_in_lisbon(): void
    {
        // 23:30 UTC de 30 de junho ja e 1 de julho em Lisboa.
        $this->at('2027-07-01 10:00:00');
        $this->row(EmailFamily::MARKETING, 'ana@exemplo.pt', ['status' => OutboundEmail::STATUS_SENT, 'sent_at' => '2027-06-30 23:30:00', 'kind' => 'meia-noite']);
        $row = $this->marketing('ana@exemplo.pt');

        $this->assertDeferred($this->gate()->check($row, CarbonImmutable::parse('2027-07-01 10:00:00', 'UTC')), '2027-07-02 08:00:00', GateDecision::REASON_DAILY_CAP);

        // No dia seguinte de Lisboa (que comeca as 23:00 UTC) ja pode.
        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, CarbonImmutable::parse('2027-07-02 08:00:00', 'UTC'))->action);
    }

    public function test_request_and_transactional_ignore_quiet_hours_and_the_cap(): void
    {
        $now = $this->at('2026-12-05 23:00:00');
        $this->row(EmailFamily::MARKETING, 'ana@exemplo.pt', ['status' => OutboundEmail::STATUS_SENT, 'sent_at' => '2026-12-05 10:00:00', 'kind' => 'newsletter']);

        foreach ([EmailFamily::REQUEST, EmailFamily::TRANSACTIONAL] as $family) {
            // Nem precisam de base: ninguem aqui e cliente nem inscrito.
            $decision = $this->gate()->check($this->row($family, 'ana@exemplo.pt', ['kind' => $family]), $now);

            $this->assertSame(GateDecision::SEND, $decision->action, $family);
            $this->assertNull($decision->reason);
            $this->assertNull($decision->until);
        }

        // E nao contam para o limite de quem vem a seguir.
        $this->at('2026-12-06 10:00:00');
        $this->row(EmailFamily::TRANSACTIONAL, 'rui@exemplo.pt', ['status' => OutboundEmail::STATUS_SENT, 'sent_at' => '2026-12-06 09:30:00']);
        $this->row(EmailFamily::REQUEST, 'rui@exemplo.pt', ['status' => OutboundEmail::STATUS_SENT, 'sent_at' => '2026-12-06 09:40:00', 'kind' => 'pedido']);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->marketing('rui@exemplo.pt'), CarbonImmutable::parse('2026-12-06 10:00:00', 'UTC'))->action);
    }

    /**
     * Uma linha de automacao, a espera.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function automationRow(string $family, string $email, array $attributes = []): OutboundEmail
    {
        static $run = 0;
        $run++;

        return $this->row($family, $email, [
            'kind' => 'automacao',
            'source_type' => OutboundEmail::SOURCE_AUTOMATION,
            'source_id' => $run,
            'automation_run_id' => $run,
            ...$attributes,
        ]);
    }

    public function test_a_newsletter_row_yields_to_an_automation_due_today(): void
    {
        $now = $this->at('2026-12-02 15:00:00');
        $this->customer('ana@exemplo.pt');
        $newsletter = $this->marketing('ana@exemplo.pt', ['source_type' => OutboundEmail::SOURCE_NEWSLETTER, 'source_id' => 1]);

        // A automacao sai hoje (ainda antes do fim do dia de Lisboa): a newsletter espera por amanha.
        $automation = $this->automationRow(EmailFamily::CUSTOMER, 'ana@exemplo.pt', ['next_attempt_at' => '2026-12-02 23:30:00']);
        $this->assertDeferred($this->gate()->check($newsletter, $now), '2026-12-03 09:00:00', GateDecision::REASON_AUTOMATION_FIRST);

        // Sem hora marcada tambem e hoje.
        $automation->forceFill(['next_attempt_at' => null])->save();
        $this->assertDeferred($this->gate()->check($newsletter, $now), '2026-12-03 09:00:00', GateDecision::REASON_AUTOMATION_FIRST);

        // Amanha, ja saiu, saltou, e transacional ou e de outra pessoa: nao espera.
        foreach ([
            ['next_attempt_at' => '2026-12-03 00:00:00'],
            ['status' => OutboundEmail::STATUS_SKIPPED],
            ['family' => EmailFamily::TRANSACTIONAL],
            ['email' => 'rui@exemplo.pt'],
        ] as $change) {
            $automation->refresh()->forceFill(['next_attempt_at' => null, 'status' => OutboundEmail::STATUS_QUEUED, 'family' => EmailFamily::CUSTOMER, 'email' => 'ana@exemplo.pt', ...$change])->save();

            $this->assertSame(GateDecision::SEND, $this->gate()->check($newsletter, $now)->action, (string) json_encode($change));
        }

        // Um email que nao e da newsletter nao cede o lugar.
        $automation->refresh()->forceFill(['next_attempt_at' => null, 'status' => OutboundEmail::STATUS_QUEUED, 'email' => 'ana@exemplo.pt', 'family' => EmailFamily::MARKETING])->save();
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->marketing('ana@exemplo.pt', ['kind' => 'campanha']), $now)->action);
        $this->assertDeferred($this->gate()->check($newsletter, $now), '2026-12-03 09:00:00', GateDecision::REASON_AUTOMATION_FIRST);
    }

    public function test_an_automation_row_does_not_yield_to_the_newsletter(): void
    {
        $now = $this->at('2026-12-02 15:00:00');
        $this->customer('ana@exemplo.pt');
        $this->marketing('ana@exemplo.pt', ['source_type' => OutboundEmail::SOURCE_NEWSLETTER, 'source_id' => 1]);
        $other = $this->automationRow(EmailFamily::CUSTOMER, 'ana@exemplo.pt');

        $automation = $this->automationRow(EmailFamily::CUSTOMER, 'ana@exemplo.pt');

        $this->assertSame(GateDecision::SEND, $this->gate()->check($automation, $now)->action);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($other, $now)->action);
    }

    /**
     * Um carrinho com email, e a linha `reminder` da corrida sobre ele (o
     * sujeito da corrida e o carrinho).
     *
     * @return array{0: Cart, 1: OutboundEmail}
     */
    private function reminderFor(string $email, bool $wantsReminder, bool $verified = false, ?string $mode = null): array
    {
        $cart = Cart::factory()->create();
        // O modo que a pagina mostrou (R15): a caixa marcada so concede em
        // `opt_in`; sem a marcar, por omissao, a caixa de recusa (rota b).
        app(CartEmail::class)->remember($cart, $email, $wantsReminder, 'pt', $verified, $mode ?? ($wantsReminder ? 'opt_in' : 'opt_out'));

        return [$cart, $this->reminderRow($cart, $email)];
    }

    private function reminderRow(Cart $cart, string $email): OutboundEmail
    {
        $run = AutomationRun::factory()->create([
            'automation' => 'abandoned_cart',
            'subject_type' => 'cart',
            'subject_id' => $cart->id,
            'email' => $email,
            'family' => EmailFamily::REMINDER,
        ]);

        return $this->row(EmailFamily::REMINDER, $email, [
            'source_type' => OutboundEmail::SOURCE_AUTOMATION,
            'source_id' => $run->id,
            'automation_run_id' => $run->id,
        ]);
    }

    public function test_reminder_sem_aval_salta_sem_consentimento(): void
    {
        $now = $this->at('2026-12-02 10:00:00');

        // Sem corrida, e uma corrida sem carrinho: nunca sai.
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($this->row(EmailFamily::REMINDER), $now)->reason);
        $orphan = AutomationRun::factory()->create(['subject_type' => 'order', 'family' => EmailFamily::REMINDER, 'email' => 'ana@exemplo.pt']);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($this->row(EmailFamily::REMINDER, 'ana@exemplo.pt', ['automation_run_id' => $orphan->id]), $now)->reason);

        // Email dado sem marcar a caixa: sem consentimento.
        [, $row] = $this->reminderFor('ana@exemplo.pt', false);
        $decision = $this->gate()->check($row, $now);

        $this->assertSame(GateDecision::SKIP, $decision->action);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $decision->reason);
        $this->assertNull($decision->until);
    }

    public function test_reminder_com_consentimento_do_carrinho_sai(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        [, $row] = $this->reminderFor('ana@exemplo.pt', true);

        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);

        // O consentimento e deste email: outro endereco na mesma corrida nao sai.
        $row->forceFill(['email' => 'rui@exemplo.pt'])->save();
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);
    }

    public function test_reminder_com_o_checkout_como_sujeito_usa_o_carrinho_dele(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt');
        $checkout = Checkout::factory()->create(['cart_id' => $cart->id]);
        $run = AutomationRun::factory()->create([
            'subject_type' => 'checkout',
            'subject_id' => $checkout->id,
            'family' => EmailFamily::REMINDER,
            'email' => 'ana@exemplo.pt',
        ]);

        $row = $this->row(EmailFamily::REMINDER, 'ana@exemplo.pt', ['automation_run_id' => $run->id]);

        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);
    }

    public function test_reminder_respeita_as_horas_de_silencio_e_o_limite(): void
    {
        $now = $this->at('2026-12-02 21:30:00');
        [, $row] = $this->reminderFor('ana@exemplo.pt', true);

        $this->assertDeferred($this->gate()->check($row, $now), '2026-12-03 09:00:00', GateDecision::REASON_QUIET_HOURS);

        // O limite diario e partilhado com o `customer`.
        $now = $this->at('2026-12-02 15:00:00');
        $this->row(EmailFamily::CUSTOMER, 'ana@exemplo.pt', ['status' => OutboundEmail::STATUS_SENT, 'sent_at' => $now->subHour()]);

        $this->assertDeferred($this->gate()->check($row, $now), '2026-12-03 09:00:00', GateDecision::REASON_DAILY_CAP);
    }

    public function test_reminder_bloqueado_por_nao_quero_mais_lembretes(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        [, $row] = $this->reminderFor('ana@exemplo.pt', true);
        ReminderOptOut::add('Ana@Exemplo.pt');

        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);

        // Tambem com o interruptor ligado.
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);

        // So os lembretes: um `customer` ao mesmo endereco passa.
        $this->customer('ana@exemplo.pt');
        $this->assertSame(GateDecision::SEND, $this->gate()->check($this->row(EmailFamily::CUSTOMER), $now)->action);
    }

    public function test_reminder_com_interruptor_e_sem_recusa_sai(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        [, $row] = $this->reminderFor('ana@exemplo.pt', false);

        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);

        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);
    }

    public function test_reminder_com_interruptor_ignora_o_carrinho_dado_em_opt_in(): void
    {
        // R15: quem deu o email com a caixa de pedido por marcar nunca viu a
        // de recusa; ligar o interruptor depois nao o mete na rota (b).
        $now = $this->at('2026-12-02 10:00:00');
        [, $row] = $this->reminderFor('ana@exemplo.pt', false, mode: 'opt_in');

        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);

        // Nem um carrinho sem modo (a caixa nao estava a mostra).
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'rui@exemplo.pt', false, 'pt');
        $this->assertNull($cart->fresh()->reminder_mode);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($this->reminderRow($cart, 'rui@exemplo.pt'), $now)->reason);
    }

    public function test_reminder_com_interruptor_aplica_se_ao_carrinho_dado_em_opt_out(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        [$cart, $row] = $this->reminderFor('ana@exemplo.pt', false, mode: 'opt_out');

        $this->assertSame('opt_out', $cart->fresh()->reminder_mode);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);
    }

    public function test_reminder_com_interruptor_e_recusa_salta(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        [$cart, $row] = $this->reminderFor('ana@exemplo.pt', false);
        $cartEmail = app(CartEmail::class);

        $cartEmail->refuse($cart, 'ana@exemplo.pt', 'pt');
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);

        // Desfazer a recusa (`unrefused`) nao e um consentimento, mas a recusa
        // deixa de existir: a rota (b) volta a deixar sair.
        $cartEmail->unrefuse($cart, 'ana@exemplo.pt', 'pt');
        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);

        // Com o interruptor desligado, um `unrefused` nunca e consentimento.
        app(SettingService::class)->set(CartReminderSwitch::KEY, false);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);
    }

    public function test_reminder_apagado_volta_so_com_consentimento_provado_posterior(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        [, $before] = $this->reminderFor('ana@exemplo.pt', true, true);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($before, $now)->action);

        // A pessoa e apagada (RGPD): o consentimento de antes nao conta, e
        // a rota (b) nunca se aplica, nem com o interruptor ligado.
        $this->travel(1)->hours();
        app(Suppressions::class)->suppress('ana@exemplo.pt', EmailSuppression::REASON_ERASURE);
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $now = $now->addHour();

        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($before, $now)->reason);
        [, $noCheckbox] = $this->reminderFor('ana@exemplo.pt', false);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($noCheckbox, $now)->reason);

        // Um consentimento posterior mas sem prova (qualquer pessoa escreve
        // o email de outra) continua a saltar.
        $this->travel(1)->hours();
        $now = $now->addHour();
        [, $unverified] = $this->reminderFor('ana@exemplo.pt', true, false);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($unverified, $now)->reason);

        // Provado (a conta com sessao) e posterior: sai.
        [, $verified] = $this->reminderFor('ana@exemplo.pt', true, true);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($verified, $now)->action);
    }

    public function test_reminder_bloqueado_por_hard_bounce_queixa_ou_manual_mas_nao_por_erasure_no_blocking(): void
    {
        $now = $this->at('2026-12-02 10:00:00');

        foreach ([EmailSuppression::REASON_HARD_BOUNCE, EmailSuppression::REASON_COMPLAINT, EmailSuppression::REASON_MANUAL] as $reason) {
            $email = "{$reason}@exemplo.pt";
            [, $row] = $this->reminderFor($email, true);
            $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action, $reason);

            app(Suppressions::class)->suppress($email, $reason);
            $this->assertSame(GateDecision::REASON_SUPPRESSED, $this->gate()->check($row, $now)->reason, $reason);
        }
    }

    public function test_reminder_com_interruptor_so_sai_para_o_email_atual_do_carrinho(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);

        // O email atual do carrinho, sem recusa: sai.
        [$cart, $row] = $this->reminderFor('ana@exemplo.pt', false);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);

        // A pessoa corrigiu o email depois da corrida: o antigo pode ser de um estranho.
        $cart->forceFill(['email' => 'rui@exemplo.pt'])->save();
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);

        // O email do carrinho expirou (CartEmail::expire).
        $cart->forceFill(['email' => null, 'email_at' => null])->save();
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);
    }

    public function test_reminder_apagado_de_novo_exige_consentimento_posterior_ao_ultimo_apagamento(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        $suppressions = app(Suppressions::class);

        $this->travel(1)->hours();
        $suppressions->suppress('ana@exemplo.pt', EmailSuppression::REASON_ERASURE);

        $this->travel(1)->hours();
        [, $row] = $this->reminderFor('ana@exemplo.pt', true, true);
        $this->assertSame(GateDecision::SEND, $this->gate()->check($row, $now)->action);

        // Um segundo apagamento: o consentimento de antes ja nao conta.
        $this->travel(1)->hours();
        $suppressions->suppress('ana@exemplo.pt', EmailSuppression::REASON_ERASURE);

        $this->assertSame(1, EmailSuppression::query()->where('reason', EmailSuppression::REASON_ERASURE)->count());
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);
        $this->assertTrue($suppressions->erasedAt('ana@exemplo.pt')?->equalTo(CarbonImmutable::now()));
    }

    public function test_reminder_com_erasure_sem_updated_at_continua_apagado(): void
    {
        $now = $this->at('2026-12-02 10:00:00');
        $suppressions = app(Suppressions::class);
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $suppressions->suppress('ana@exemplo.pt', EmailSuppression::REASON_ERASURE);
        EmailSuppression::query()->where('reason', EmailSuppression::REASON_ERASURE)->toBase()->update(['updated_at' => null]);

        $this->assertNotNull($suppressions->erasedAt('ana@exemplo.pt'));

        // A rota (b) nunca se aplica a um endereco apagado.
        [, $row] = $this->reminderFor('ana@exemplo.pt', false);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->gate()->check($row, $now)->reason);
    }
}
