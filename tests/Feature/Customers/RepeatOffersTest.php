<?php

namespace Tests\Feature\Customers;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\RepeatOfferAutomation;
use App\Customers\RepeatOffers;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Mail\RepeatOfferMail;
use App\Mail\RepeatOfferReminderMail;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\RepeatOffer;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * As ofertas para voltar a comprar: um codigo pessoal de 10 % uns dias depois
 * do envio, e um lembrete antes de expirar. So para compras feitas no checkout
 * com a caixa de recusar por marcar (a Lei 41/2004), nunca a quem recusou, a
 * equipa ou a uma encomenda que ja teve a sua.
 *
 * Saem pelo motor das automacoes (`repeat_offer`): o varrimento cria o codigo
 * e a linha da caixa de saida, e o `AutomationSender` manda-a, pelo gate.
 */
class RepeatOffersTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Lisboa = UTC em novembro: as 10:00 ja se pode mandar.
        $this->travelTo(now()->setDate(2026, 11, 19)->setTime(10, 0));
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => true]);
    }

    /**
     * Uma encomenda paga e enviada de um cliente com conta, nascida de um
     * checkout com a caixa por marcar: tudo o que da direito a oferta.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function shippedOrder(
        array $attributes = [],
        int $daysAgo = 21,
        ?bool $optOut = false,
        bool $withCheckout = true,
        ?User $user = null,
    ): Order {
        $user ??= User::factory()->create();

        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $user->email,
            'status' => 'shipped',
            'shipped_at' => now()->subDays($daysAgo),
            'created_at' => now()->subDays($daysAgo + 3),
            ...$attributes,
        ]);

        if ($withCheckout) {
            Checkout::factory()->create([
                'user_id' => $user->id,
                'order_id' => $order->id,
                'status' => 'completed',
                'marketing_opt_out' => $optOut,
            ]);
        }

        return $order;
    }

    /** O que o agendador faz: o varrimento das ofertas e, depois, o envio. */
    private function sendOffers(): void
    {
        $this->artisan('offers:send')->assertSuccessful();
        $this->deliver();
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    private function automation(): RepeatOfferAutomation
    {
        $automation = app(Automations::class)->get(RepeatOfferAutomation::KEY);
        $this->assertInstanceOf(RepeatOfferAutomation::class, $automation);

        return $automation;
    }

    private function assertNothingScheduled(): void
    {
        $this->assertSame(0, RepeatOffer::query()->count());
        $this->assertSame(0, AutomationRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        Mail::assertNothingOutgoing();
    }

    public function test_nothing_is_sent_while_disabled_or_the_shop_is_not_on(): void
    {
        $this->shippedOrder();

        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => false]);
        $this->sendOffers();
        $this->artisan('automations:scan')->assertSuccessful();

        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => true]);
        foreach (['off', 'staff'] as $mode) {
            app(SettingService::class)->set(StoreSettings::KEY_SHOP, $mode);
            $this->sendOffers();
            $this->artisan('automations:scan')->assertSuccessful();
        }

        $this->assertNothingScheduled();
        $this->assertSame(0, PromoCode::query()->where('channel', PromoCode::CHANNEL_REPEAT)->count());

        // A mesma encomenda, com tudo ligado, ja recebe.
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        $this->sendOffers();

        $this->assertSame(1, RepeatOffer::query()->count());
        Mail::assertSent(RepeatOfferMail::class, 1);
    }

    public function test_an_order_shipped_21_days_ago_gets_a_personal_ten_percent_code(): void
    {
        $order = $this->shippedOrder(['email' => 'Ana@Exemplo.pt '], user: User::factory()->create(['email' => 'ana@exemplo.pt']));
        $tooSoon = $this->shippedOrder(daysAgo: 20);

        $this->assertSame(1, app(Automations::class)->dueCount(RepeatOfferAutomation::KEY, CarbonImmutable::now()));

        $this->artisan('offers:send')->assertSuccessful();

        $promoCode = PromoCode::query()->where('channel', PromoCode::CHANNEL_REPEAT)->sole();
        $this->assertSame('repeat', $promoCode->channel);
        $this->assertSame('percent', $promoCode->type);
        $this->assertSame(10, $promoCode->value);
        $this->assertSame('ana@exemplo.pt', $promoCode->email);
        $this->assertSame(0, $promoCode->min_subtotal_cents);
        $this->assertSame(1, $promoCode->max_uses);
        $this->assertTrue($promoCode->single_use_per_email);
        $this->assertTrue($promoCode->is_active);
        $this->assertMatchesRegularExpression('/^VOLTA-[A-Z0-9]{8}$/', $promoCode->code);
        $this->assertSame(now()->addDays(45)->toDateTimeString(), $promoCode->expires_at?->toDateTimeString());

        $offer = RepeatOffer::query()->sole();
        $this->assertSame($order->id, $offer->order_id);
        $this->assertSame($promoCode->id, $offer->promo_code_id);
        $this->assertSame('ana@exemplo.pt', $offer->email);
        $this->assertSame(now()->toDateTimeString(), $offer->sent_at->toDateTimeString());
        $this->assertNull($offer->reminded_at);
        $this->assertFalse(RepeatOffer::query()->where('order_id', $tooSoon->id)->exists());

        // Na caixa de saida, a espera do envio: nada saiu ainda.
        $run = AutomationRun::query()->sole();
        $this->assertSame(RepeatOfferAutomation::KEY, $run->automation);
        $this->assertSame('order', $run->subject_type);
        $this->assertSame($order->id, $run->subject_id);
        $this->assertSame(1, $run->step);
        $row = OutboundEmail::query()->sole();
        $this->assertSame($run->id, $row->automation_run_id);
        $this->assertSame(OutboundEmail::SOURCE_AUTOMATION, $row->source_type);
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(EmailFamily::CUSTOMER, $row->family);
        $this->assertSame('repeat_offer', $row->kind);
        $this->assertSame('ana@exemplo.pt', $row->email);
        Mail::assertNothingOutgoing();

        $this->deliver();

        Mail::assertSent(RepeatOfferMail::class, fn (RepeatOfferMail $mail): bool => $mail->hasTo('ana@exemplo.pt')
            && $mail->promoCode->is($promoCode)
            && $mail->orderNumber === $order->order_number);
        Mail::assertSentCount(1);
        Mail::assertNothingQueued();
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
    }

    public function test_the_offer_email_carries_the_one_click_unsubscribe(): void
    {
        $order = $this->shippedOrder();

        $this->sendOffers();

        $mail = Mail::sent(RepeatOfferMail::class)->sole();
        $unsubscribe = (string) $mail->headers()->text['List-Unsubscribe'];
        $this->assertSame('List-Unsubscribe=One-Click', $mail->headers()->text['List-Unsubscribe-Post']);
        $this->assertMatchesRegularExpression('#^<https?://[^>]+/ofertas/sair/'.$order->user_id.'\?signature=[a-f0-9]+>$#', $unsubscribe);

        $html = $mail->render();
        $this->assertStringContainsString($order->order_number, $html);
        $this->assertStringContainsString('/ofertas/sair/'.$order->user_id.'?signature=', $html);
        // Da encomenda, so o numero: nem morada, nem nome.
        $this->assertStringNotContainsString($order->customer_name, $html);
    }

    public function test_each_order_gets_one_offer_even_if_the_command_runs_twice(): void
    {
        $this->shippedOrder();

        $this->sendOffers();
        $this->sendOffers();
        $this->artisan('automations:scan')->assertSuccessful();
        $this->deliver();

        $this->assertSame(1, RepeatOffer::query()->count());
        $this->assertSame(1, PromoCode::query()->where('channel', PromoCode::CHANNEL_REPEAT)->count());
        $this->assertSame(1, AutomationRun::query()->count());
        $this->assertSame(1, OutboundEmail::query()->count());
        Mail::assertSentCount(1);
    }

    public function test_an_order_with_an_old_repeat_offer_row_gets_nothing(): void
    {
        // Uma oferta mandada antes do motor: sem corrida, mas a linha de
        // `repeat_offers` chega para nao haver segunda.
        $order = $this->shippedOrder();
        $promoCode = PromoCode::factory()->percent(10)->create([
            'channel' => PromoCode::CHANNEL_REPEAT,
            'email' => $order->email,
            'expires_at' => now()->subDay(),
        ]);
        RepeatOffer::query()->create([
            'order_id' => $order->id,
            'promo_code_id' => $promoCode->id,
            'email' => $order->email,
            'sent_at' => now()->subDays(46),
        ]);

        $this->assertSame(0, app(Automations::class)->dueCount(RepeatOfferAutomation::KEY, CarbonImmutable::now()));

        $this->sendOffers();

        $this->assertSame(1, RepeatOffer::query()->count());
        $this->assertSame(1, PromoCode::query()->count());
        $this->assertSame(0, AutomationRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        Mail::assertNothingOutgoing();
    }

    /**
     * @return array<string, array{0: Closure(self): void}>
     */
    public static function reasonsForNoOffer(): array
    {
        return [
            'a checkout with the opt-out box ticked' => [fn (self $test) => $test->shippedOrder(optOut: true)],
            'a checkout from before the box existed' => [fn (self $test) => $test->shippedOrder(optOut: null)],
            'a backoffice order without checkout' => [fn (self $test) => $test->shippedOrder(['sales_channel' => 'manual'], withCheckout: false)],
            'a customer who refused offers' => [function (self $test): void {
                $user = User::factory()->create();
                $user->forceFill(['marketing_opt_out_at' => now()])->save();
                $test->shippedOrder(user: $user);
            }],
            'a staff account' => [fn (self $test) => $test->shippedOrder(user: User::factory()->production()->create())],
            'a newer paid order from the same email' => [function (self $test): void {
                $order = $test->shippedOrder();
                Order::factory()->paid()->create([
                    'email' => strtoupper((string) $order->email),
                    'created_at' => now()->subDay(),
                ]);
            }],
            'an active unused repeat code for the email' => [function (self $test): void {
                $order = $test->shippedOrder();
                PromoCode::factory()->percent(10)->create([
                    'channel' => PromoCode::CHANNEL_REPEAT,
                    'email' => $order->email,
                    'expires_at' => now()->addDays(10),
                ]);
            }],
            'a cancelled order' => [fn (self $test) => $test->shippedOrder(['status' => 'cancelled'])],
            'a refunded order' => [fn (self $test) => $test->shippedOrder(['status' => 'refunded'])],
            'shipped 60 days ago, outside the window' => [fn (self $test) => $test->shippedOrder(daysAgo: 60)],
            // A base do cliente e a conta: o gate recusava o email, e o codigo ficava por usar.
            'an order email that is not the account email' => [fn (self $test) => $test->shippedOrder(['email' => 'outro@exemplo.pt'])],
        ];
    }

    /**
     * @param  Closure(self): void  $setUp
     */
    #[DataProvider('reasonsForNoOffer')]
    public function test_no_offer_for(Closure $setUp): void
    {
        $setUp($this);

        $this->assertSame(0, app(Automations::class)->dueCount(RepeatOfferAutomation::KEY, CarbonImmutable::now()));

        $this->sendOffers();

        $this->assertNothingScheduled();
    }

    public function test_an_offer_waits_for_quiet_hours_and_the_daily_cap(): void
    {
        $order = $this->shippedOrder();

        // As 21:30 o varrimento agenda, mas o gate guarda-a para as 09:00.
        $this->travelTo(now()->setTime(21, 30));
        $this->sendOffers();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame('2026-11-20 09:00:00', $row->next_attempt_at?->format('Y-m-d H:i:s'));
        Mail::assertNothingOutgoing();

        // As 09:00 ja saiu outro email de cliente a mesma pessoa: espera pelo
        // dia seguinte (um por dia).
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00:00'));
        OutboundEmail::factory()->create([
            'email' => $order->email,
            'family' => EmailFamily::CUSTOMER,
            'kind' => 'repeat_offer',
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => now(),
        ]);
        $this->deliver();

        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->refresh()->status);
        $this->assertSame('2026-11-21 09:00:00', $row->next_attempt_at?->format('Y-m-d H:i:s'));
        Mail::assertNothingOutgoing();

        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:00:00'));
        $this->deliver();

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
        Mail::assertSent(RepeatOfferMail::class, 1);
    }

    public function test_the_settings_toggle_is_the_automation_toggle(): void
    {
        $automations = app(Automations::class);
        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => false, 'percent' => 15, 'valid_days' => 30]);

        $this->assertFalse($automations->enabled(RepeatOfferAutomation::KEY));

        // Ligar a automacao liga as ofertas, e as outras definicoes ficam.
        $automations->enable(RepeatOfferAutomation::KEY, null);

        $offers = app(StoreSettings::class)->offers();
        $this->assertTrue($offers['enabled']);
        $this->assertSame(15, $offers['percent']);
        $this->assertSame(30, $offers['valid_days']);
        $this->assertTrue($automations->enabled(RepeatOfferAutomation::KEY));
        $this->assertDatabaseCount('automations', 0);

        // O varrimento de todas as automacoes tambem as manda.
        $this->shippedOrder();
        $this->artisan('automations:scan')->assertSuccessful();
        $this->deliver();
        Mail::assertSent(RepeatOfferMail::class, 1);
        $this->assertSame(15, PromoCode::query()->where('channel', PromoCode::CHANNEL_REPEAT)->sole()->value);

        // Desligar nas definicoes da montra e desligar a automacao.
        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => false, 'percent' => 15]);
        $this->assertFalse($automations->enabled(RepeatOfferAutomation::KEY));

        $automations->enable(RepeatOfferAutomation::KEY, null);
        $automations->disable(RepeatOfferAutomation::KEY, null);
        $this->assertFalse(app(StoreSettings::class)->offers()['enabled']);
        $this->assertSame(15, app(StoreSettings::class)->offers()['percent']);
    }

    public function test_an_offer_turned_off_before_it_goes_out_is_skipped(): void
    {
        $this->shippedOrder();
        $this->artisan('offers:send')->assertSuccessful();

        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => false]);
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_AUTOMATION_OFF, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_an_offer_whose_code_expired_before_leaving_is_skipped(): void
    {
        $this->shippedOrder();
        $this->artisan('offers:send')->assertSuccessful();
        $run = AutomationRun::query()->sole();

        // A linha ficou presa (servidor em baixo, limite diario) ate depois
        // de o codigo expirar: mandar um codigo que ja nao serve e ruido.
        PromoCode::query()->sole()->update(['expires_at' => now()->subMinute()]);

        $this->assertFalse($this->automation()->stillApplies($run));

        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    /**
     * O que muda entre o agendamento e a saida e que tira o direito ao email
     * (a oferta ou o lembrete).
     *
     * @return array<string, array{0: Closure(Order, RepeatOffer): void}>
     */
    public static function reasonsForNoReminder(): array
    {
        return [
            'the code was switched off' => [fn (Order $order, RepeatOffer $offer) => $offer->promoCode->update(['is_active' => false])],
            'the order was cancelled' => [fn (Order $order) => $order->update(['status' => 'cancelled'])],
            'the order was refunded' => [fn (Order $order) => $order->update(['status' => 'refunded', 'payment_status' => 'refunded'])],
            'the customer joined the staff' => [fn (Order $order) => $order->user?->forceFill(['staff_role' => User::ROLE_PRODUCTION])->save()],
            'the customer refused offers' => [fn (Order $order) => $order->user?->forceFill(['marketing_opt_out_at' => now()])->save()],
            'a newer paid order from the same email' => [fn (Order $order) => Order::factory()->paid()->create([
                'email' => strtoupper((string) $order->email),
            ])],
        ];
    }

    /**
     * @param  Closure(Order, RepeatOffer): void  $change
     */
    #[DataProvider('reasonsForNoReminder')]
    public function test_the_offer_no_longer_applies_at_send_time_when(Closure $change): void
    {
        $order = $this->shippedOrder();
        $this->artisan('offers:send')->assertSuccessful();
        $run = AutomationRun::query()->sole();
        $this->assertTrue($this->automation()->stillApplies($run));

        $change($order->fresh() ?? $order, RepeatOffer::query()->sole());

        $this->assertFalse($this->automation()->stillApplies($run));

        $this->deliver();

        // O gate apanha primeiro quem saiu da base; o resto, o `stillApplies`.
        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertContains($row->skip_reason, [GateDecision::REASON_NO_LONGER_APPLIES, GateDecision::REASON_NO_CUSTOMER_BASE]);
        Mail::assertNothingOutgoing();
    }

    public function test_the_reminder_goes_seven_days_before_expiry_and_only_if_unused(): void
    {
        $kept = $this->shippedOrder();
        $used = $this->shippedOrder();
        $refused = $this->shippedOrder();
        $this->sendOffers();
        Mail::assertSent(RepeatOfferMail::class, 3);

        // Usado numa compra: ja nao ha nada a lembrar.
        $usedCode = RepeatOffer::query()->where('order_id', $used->id)->sole()->promoCode;
        PromoCodeRedemption::query()->create([
            'promo_code_id' => $usedCode->id,
            'order_id' => Order::factory()->paid()->create()->id,
            'email' => $usedCode->email,
            'unique_email' => $usedCode->email,
            'discount_cents' => 150,
        ]);
        // Recusou entretanto, pelo link do email ou pela conta.
        $refused->user?->forceFill(['marketing_opt_out_at' => now()])->save();

        // A oito dias de expirar, ainda nao.
        $this->travel(37)->days();
        $this->sendOffers();
        Mail::assertNotSent(RepeatOfferReminderMail::class);

        // A sete, sim — so para o codigo por usar de quem nao recusou.
        $this->travel(1)->days();
        $this->travel(1)->hours();
        $this->sendOffers();
        $this->sendOffers();

        Mail::assertSent(RepeatOfferReminderMail::class, 1);
        Mail::assertSent(RepeatOfferReminderMail::class, fn (RepeatOfferReminderMail $mail): bool => $mail->hasTo($kept->email)
            && $mail->orderNumber === $kept->order_number);
        $this->assertNotNull(RepeatOffer::query()->where('order_id', $kept->id)->sole()->reminded_at);
        $this->assertNull(RepeatOffer::query()->where('order_id', $used->id)->sole()->reminded_at);
        $this->assertNull(RepeatOffer::query()->where('order_id', $refused->id)->sole()->reminded_at);

        $reminderRow = OutboundEmail::query()->where('kind', 'repeat_offer_reminder')->sole();
        $this->assertSame(EmailFamily::CUSTOMER, $reminderRow->family);
        $this->assertSame(OutboundEmail::STATUS_SENT, $reminderRow->status);
        $this->assertSame(2, AutomationRun::query()->findOrFail($reminderRow->automation_run_id)->step);

        $reminder = Mail::sent(RepeatOfferReminderMail::class)->sole();
        $this->assertSame('List-Unsubscribe=One-Click', $reminder->headers()->text['List-Unsubscribe-Post']);
        $this->assertStringContainsString('/ofertas/sair/'.$kept->user_id.'?signature=', $reminder->render());

        // Expirado, nunca.
        $this->travel(8)->days();
        $this->sendOffers();
        Mail::assertSent(RepeatOfferReminderMail::class, 1);
    }

    /**
     * @param  Closure(Order, RepeatOffer): void  $change
     */
    #[DataProvider('reasonsForNoReminder')]
    public function test_no_reminder_when(Closure $change): void
    {
        $order = $this->shippedOrder();
        $this->sendOffers();
        $offer = RepeatOffer::query()->sole();

        $change($order->fresh() ?? $order, $offer);

        $this->travel(38)->days();
        $this->travel(1)->hours();
        $this->sendOffers();

        Mail::assertNotSent(RepeatOfferReminderMail::class);
        $this->assertNull($offer->fresh()?->reminded_at);
        $this->assertFalse(OutboundEmail::query()->where('kind', 'repeat_offer_reminder')->exists());
    }

    public function test_a_reminder_that_no_longer_applies_at_send_time_is_skipped(): void
    {
        $this->shippedOrder();
        $this->sendOffers();

        $this->travel(38)->days();
        $this->travel(1)->hours();
        $this->artisan('offers:send')->assertSuccessful();

        // Usou o codigo entre o agendamento e a saida.
        $code = RepeatOffer::query()->sole()->promoCode;
        PromoCodeRedemption::query()->create([
            'promo_code_id' => $code->id,
            'order_id' => Order::factory()->create()->id,
            'email' => $code->email,
            'unique_email' => $code->email,
            'discount_cents' => 150,
        ]);
        $this->deliver();

        $row = OutboundEmail::query()->where('kind', 'repeat_offer_reminder')->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNotSent(RepeatOfferReminderMail::class);
    }

    public function test_no_reminder_for_an_offer_that_never_went_out(): void
    {
        $this->shippedOrder();
        $this->artisan('offers:send')->assertSuccessful();

        // Desligadas antes de a oferta sair: a linha salta.
        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => false]);
        $this->deliver();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, OutboundEmail::query()->sole()->status);

        // Ligadas outra vez, o lembrete de uma oferta que ninguem recebeu nao sai.
        app(SettingService::class)->set(StoreSettings::KEY_OFFERS, ['enabled' => true]);
        $this->travel(38)->days();
        $this->travel(1)->hours();

        $this->assertSame(0, app(Automations::class)->dueCount(RepeatOfferAutomation::KEY, CarbonImmutable::now()));
        $this->sendOffers();

        $this->assertFalse(OutboundEmail::query()->where('kind', 'repeat_offer_reminder')->exists());
        $this->assertNull(RepeatOffer::query()->sole()->reminded_at);
        Mail::assertNothingOutgoing();
    }

    public function test_two_runs_with_the_same_offer_remind_once(): void
    {
        $this->shippedOrder();
        $this->sendOffers();
        $this->travel(38)->days();
        $this->travel(1)->hours();

        // Duas corridas que leram a mesma oferta antes de qualquer delas a agendar.
        $first = [...$this->automation()->due(CarbonImmutable::now())];
        $second = [...$this->automation()->due(CarbonImmutable::now())];
        $this->assertCount(1, $first);
        $this->assertSame(2, $first[0]->step);

        $this->assertNotNull(app(Automations::class)->schedule($this->automation(), $first[0]));
        $this->assertNull(app(Automations::class)->schedule($this->automation(), $second[0]));
        $this->deliver();

        Mail::assertSent(RepeatOfferReminderMail::class, 1);
        $this->assertSame(1, OutboundEmail::query()->where('kind', 'repeat_offer_reminder')->count());
    }

    public function test_a_reminder_already_marked_is_not_scheduled_again(): void
    {
        $this->shippedOrder();
        $this->sendOffers();
        $this->travel(38)->days();
        $this->travel(1)->hours();

        $candidates = [...$this->automation()->due(CarbonImmutable::now())];
        $this->assertCount(1, $candidates);

        // Marcado por outro lado entre a leitura e o agendamento: tudo ou nada.
        RepeatOffer::query()->update(['reminded_at' => now()]);

        try {
            app(Automations::class)->schedule($this->automation(), $candidates[0]);
            $this->fail('O agendamento devia ter falhado.');
        } catch (RuntimeException) {
            // esperado
        }

        $this->assertFalse(AutomationRun::query()->where('step', 2)->exists());
        $this->assertFalse(OutboundEmail::query()->where('kind', 'repeat_offer_reminder')->exists());
    }

    public function test_one_failing_offer_does_not_stop_the_others(): void
    {
        Exceptions::fake();
        $poisoned = $this->shippedOrder();
        $fine = $this->shippedOrder();

        $this->app->instance(RepeatOfferAutomation::class, new class(app(StoreSettings::class), app(SettingService::class), app(RepeatOffers::class), $poisoned->id) extends RepeatOfferAutomation
        {
            public function __construct(StoreSettings $storeSettings, SettingService $settings, RepeatOffers $offers, private int $poisonedId)
            {
                parent::__construct($storeSettings, $settings, $offers);
            }

            public function scheduled(AutomationRun $run): void
            {
                if ($run->subject_id === $this->poisonedId) {
                    throw new RuntimeException("A BD recusou {$run->email}");
                }

                parent::scheduled($run);
            }
        });

        $this->sendOffers();

        $this->assertTrue(RepeatOffer::query()->where('order_id', $fine->id)->exists());
        $this->assertFalse(RepeatOffer::query()->where('order_id', $poisoned->id)->exists());
        $this->assertFalse(AutomationRun::query()->where('subject_id', $poisoned->id)->exists());
        Mail::assertSent(RepeatOfferMail::class, 1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), "#{$poisoned->id}")
            && ! str_contains($exception->getMessage(), (string) $poisoned->email)
            && $exception->getPrevious() === null);
    }

    public function test_the_offers_command_reports_only_counts(): void
    {
        $order = $this->shippedOrder();

        $this->artisan('offers:send')
            ->expectsOutputToContain('agendados: 1.')
            ->doesntExpectOutputToContain((string) $order->email)
            ->assertSuccessful();
    }

    public function test_offers_are_no_longer_scheduled_on_their_own(): void
    {
        // O automations:scan cobre-as; a hora e a do gate (as 09:00 as 20:00).
        $events = collect(app(Schedule::class)->events());

        $this->assertFalse($events->contains(fn (Event $event): bool => str_contains((string) $event->command, 'offers:send')));
        $this->assertTrue($events->contains(fn (Event $event): bool => str_contains((string) $event->command, 'automations:scan')));
    }

    public function test_the_offer_settings_are_saved_and_change_the_offer(): void
    {
        $admin = User::factory()->admin()->create();
        $form = [
            'open' => true,
            'shop' => 'on',
            'offers' => [
                'enabled' => true,
                'percent' => 15,
                'days_after_shipping' => 14,
                'valid_days' => 30,
                'reminder_days' => 5,
            ],
        ];

        $this->actingAs($admin)
            ->patch(route('admin.montra.update'), $form)
            ->assertSessionHasNoErrors();

        $this->assertSame($form['offers'], app(StoreSettings::class)->offers());
        $this->assertSame($form['offers'], app(StoreSettings::class)->toForm()['offers']);

        // O lembrete tem de caber na validade, e a percentagem tem teto.
        $this->actingAs($admin)
            ->patch(route('admin.montra.update'), array_replace_recursive($form, ['offers' => ['percent' => 51, 'reminder_days' => 30]]))
            ->assertSessionHasErrors(['offers.percent', 'offers.reminder_days']);

        $this->shippedOrder(daysAgo: 14);
        $this->artisan('offers:send')->assertSuccessful();

        $promoCode = PromoCode::query()->where('channel', PromoCode::CHANNEL_REPEAT)->sole();
        $this->assertSame(15, $promoCode->value);
        $this->assertSame(now()->addDays(30)->toDateTimeString(), $promoCode->expires_at?->toDateTimeString());
    }

    public function test_without_saved_settings_the_offers_are_off_with_the_defaults(): void
    {
        app(SettingService::class)->forget(StoreSettings::KEY_OFFERS);

        $this->assertSame([
            'enabled' => false,
            'percent' => 10,
            'days_after_shipping' => 21,
            'valid_days' => 45,
            'reminder_days' => 7,
        ], app(StoreSettings::class)->offers());
        $this->assertFalse(app(Automations::class)->enabled(RepeatOfferAutomation::KEY));
    }

    public function test_the_candidate_is_the_order_with_the_customer_family(): void
    {
        $order = $this->shippedOrder();

        $candidates = [...$this->automation()->due(CarbonImmutable::now())];

        $this->assertCount(1, $candidates);
        $this->assertInstanceOf(AutomationCandidate::class, $candidates[0]);
        $this->assertSame('order', $candidates[0]->subjectType);
        $this->assertSame($order->id, $candidates[0]->subjectId);
        $this->assertSame(1, $candidates[0]->step);
        $this->assertSame(EmailFamily::CUSTOMER, $candidates[0]->family);
        // So le: nada criado.
        $this->assertSame(0, RepeatOffer::query()->count());
        $this->assertSame(0, PromoCode::query()->count());
    }
}
