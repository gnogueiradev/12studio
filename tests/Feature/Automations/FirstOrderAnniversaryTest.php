<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\FirstOrderAnniversaryAutomation;
use App\Email\EmailFamily;
use App\Email\Locale\LocalizedEmails;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\FirstOrderAnniversaryMail;
use App\Models\Automation as AutomationState;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * Aniversario da 1.ª compra: no dia (de Lisboa) em que faz 1, 2, 3... anos da
 * primeira compra paga na montra, a um cliente da base que nao comprou nos
 * ultimos 30 dias. O passo e o numero de anos.
 */
class FirstOrderAnniversaryTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Lisboa = UTC em novembro; dentro das horas de envio.
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00'));
        $this->fixMailEnvironment();
        Mail::fake();
        $this->automations()->enable(FirstOrderAnniversaryAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function automation(): FirstOrderAnniversaryAutomation
    {
        $automation = $this->automations()->get(FirstOrderAnniversaryAutomation::KEY);
        $this->assertInstanceOf(FirstOrderAnniversaryAutomation::class, $automation);

        return $automation;
    }

    /**
     * Um cliente da base: uma compra paga na montra a `$paidAt` (UTC), com a
     * caixa "nao quero ofertas" por marcar.
     */
    private function customer(string $email, string $paidAt, ?string $locale = null): User
    {
        $user = User::factory()->create(['email' => $email, 'name' => 'Ana Silva', 'locale' => $locale]);
        $this->websiteOrder($user, $paidAt);

        return $user;
    }

    private function websiteOrder(User $user, string $paidAt): Order
    {
        $order = $this->order($user, $paidAt, 'website');
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => null,
            'status' => 'completed',
            'marketing_opt_out' => false,
            'created_at' => $paidAt,
        ]);

        return $order;
    }

    /** @param  array<string, mixed>  $attributes */
    private function order(User $user, string $paidAt, string $channel, array $attributes = []): Order
    {
        return Order::factory()->paid()->channel($channel)->create([
            'user_id' => $user->id,
            'email' => $user->email,
            'status' => 'delivered',
            'created_at' => $paidAt,
            'paid_at' => $paidAt,
            ...$attributes,
        ]);
    }

    /** @return list<AutomationCandidate> */
    private function due(): array
    {
        return array_values((array) $this->automation()->due(CarbonImmutable::now()));
    }

    /** @return list<int> */
    private function dueIds(): array
    {
        $ids = array_map(fn (AutomationCandidate $candidate): int => $candidate->subjectId, $this->due());
        sort($ids);

        return $ids;
    }

    private function scan(): int
    {
        return $this->automations()->scanOne(FirstOrderAnniversaryAutomation::KEY, CarbonImmutable::now());
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    public function test_it_goes_out_on_the_first_anniversary_in_lisbon(): void
    {
        $user = $this->customer('Ana@Exemplo.pt', '2025-11-25 08:30:00');
        // Quem comprou um dia depois ou antes faz anos noutro dia.
        $this->customer('bruno@exemplo.pt', '2025-11-26 08:30:00');
        $this->customer('carla@exemplo.pt', '2025-11-24 08:30:00');

        $candidates = $this->due();
        $this->assertCount(1, $candidates);
        $this->assertSame('user', $candidates[0]->subjectType);
        $this->assertSame($user->id, $candidates[0]->subjectId);
        $this->assertSame(1, $candidates[0]->step);
        $this->assertSame('ana@exemplo.pt', $candidates[0]->email);
        $this->assertSame(EmailFamily::CUSTOMER, $candidates[0]->family);

        $this->assertSame(1, $this->automations()->dueCount(FirstOrderAnniversaryAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(1, $this->scan());
        $this->assertSame(1, OutboundEmail::query()->where('kind', 'first_order_anniversary')->where('family', EmailFamily::CUSTOMER)->count());

        $this->deliver();
        Mail::assertSent(FirstOrderAnniversaryMail::class, 1);

        // Nao e o aniversario no dia anterior nem no seguinte.
        $this->travelTo(Carbon::parse('2026-11-24 10:00:00'));
        $this->assertSame([], array_values(array_filter($this->dueIds(), fn (int $id): bool => $id === $user->id)));
        $this->travelTo(Carbon::parse('2026-11-26 10:00:00'));
        $this->assertSame([], array_values(array_filter($this->dueIds(), fn (int $id): bool => $id === $user->id)));
    }

    public function test_the_day_counts_in_lisbon_not_in_utc(): void
    {
        // Em julho Lisboa e UTC+1: as 23:30 UTC de 10/07/2025 ja sao 11/07 la.
        $user = $this->customer('ana@exemplo.pt', '2025-07-10 23:30:00');

        $this->travelTo(Carbon::parse('2026-07-10 22:30:00'));
        $this->assertSame([], $this->dueIds());

        // 10/07 23:30 UTC = 11/07 00:30 em Lisboa: o aniversario.
        $this->travelTo(Carbon::parse('2026-07-10 23:30:00'));
        $this->assertSame([$user->id], $this->dueIds());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function channelsThatDoNotCount(): array
    {
        return [
            'etsy' => ['etsy'],
            'manual (backoffice)' => ['manual'],
            'vinted' => ['vinted'],
            'instagram' => ['instagram'],
        ];
    }

    #[DataProvider('channelsThatDoNotCount')]
    public function test_only_website_orders_count(string $channel): void
    {
        // A compra da montra e recente (fora dos 30 dias, mas nao um ano); a
        // do outro canal, ha um ano certo, nao e a primeira compra da montra.
        $user = $this->customer('ana@exemplo.pt', '2026-08-01 10:00:00');
        $this->order($user, '2025-11-25 08:30:00', $channel);

        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->scan());
        $this->assertSame(0, AutomationRun::query()->count());
    }

    public function test_a_cancelled_refunded_or_unpaid_order_is_not_the_first(): void
    {
        $cancelled = $this->customer('cancelou@exemplo.pt', '2026-08-01 10:00:00');
        $this->order($cancelled, '2025-11-25 08:30:00', 'website', ['status' => 'cancelled']);
        $refunded = $this->customer('reembolso@exemplo.pt', '2026-08-01 10:00:00');
        $this->order($refunded, '2025-11-25 08:30:00', 'website', ['status' => 'refunded', 'payment_status' => 'refunded']);
        $unpaid = $this->customer('por-pagar@exemplo.pt', '2026-08-01 10:00:00');
        $this->order($unpaid, '2025-11-25 08:30:00', 'website', ['status' => 'pending_payment', 'payment_status' => 'pending', 'paid_at' => null]);

        $this->assertSame([], $this->dueIds());
    }

    public function test_the_same_person_by_email_counts_before_the_account(): void
    {
        // Uma compra sem conta, com o mesmo email, ha um ano: a primeira compra da pessoa.
        $user = $this->customer('ana@exemplo.pt', '2026-08-01 10:00:00');
        Order::factory()->paid()->channel('website')->create([
            'user_id' => null,
            'email' => ' Ana@Exemplo.pt ',
            'status' => 'delivered',
            'created_at' => '2025-11-25 08:30:00',
            'paid_at' => '2025-11-25 08:30:00',
        ]);

        $this->assertSame([$user->id], $this->dueIds());
    }

    public function test_not_twice_in_the_same_year_and_again_on_the_second_anniversary(): void
    {
        $user = $this->customer('ana@exemplo.pt', '2025-11-25 08:30:00');

        $this->assertSame(1, $this->scan());
        $this->assertSame(0, $this->scan());
        $this->assertSame(0, $this->automations()->dueCount(FirstOrderAnniversaryAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(1, AutomationRun::query()->count());

        // A segunda vez no mesmo dia nao repete o email.
        $this->deliver();
        Mail::assertSent(FirstOrderAnniversaryMail::class, 1);

        // Dois anos depois: outra vez, com "2 anos".
        $this->travelTo(Carbon::parse('2027-11-25 10:00:00'));
        $this->assertSame([$user->id], $this->dueIds());
        $this->assertSame(1, $this->scan());
        $this->assertSame([1, 2], AutomationRun::query()->where('subject_id', $user->id)->orderBy('step')->pluck('step')->all());

        $this->deliver();
        Mail::assertSent(FirstOrderAnniversaryMail::class, 2);
        Mail::assertSent(FirstOrderAnniversaryMail::class, fn (FirstOrderAnniversaryMail $mail): bool => $mail->years === 2
            && str_contains($mail->envelope()->subject, '2 anos'));
        Mail::assertSent(FirstOrderAnniversaryMail::class, fn (FirstOrderAnniversaryMail $mail): bool => $mail->years === 1
            && str_contains($mail->envelope()->subject, 'um ano'));
    }

    public function test_february_29(): void
    {
        $user = $this->customer('ana@exemplo.pt', '2024-02-29 12:00:00');

        // 2025 nao e bissexto: sai a 28 de fevereiro, e so a 28.
        $this->travelTo(Carbon::parse('2025-02-27 10:00:00'));
        $this->assertSame([], $this->dueIds());
        $this->travelTo(Carbon::parse('2025-02-28 10:00:00'));
        $this->assertSame([$user->id], $this->dueIds());
        $this->assertSame(1, $this->due()[0]->step);
        $this->travelTo(Carbon::parse('2025-03-01 10:00:00'));
        $this->assertSame([], $this->dueIds());

        // 2026 tambem nao.
        $this->travelTo(Carbon::parse('2026-02-28 10:00:00'));
        $this->assertSame(2, $this->due()[0]->step);

        // 2028 e bissexto: sai a 29, e nao a 28.
        $this->travelTo(Carbon::parse('2028-02-28 10:00:00'));
        $this->assertSame([], $this->dueIds());
        $this->travelTo(Carbon::parse('2028-02-29 10:00:00'));
        $this->assertSame([$user->id], $this->dueIds());
        $this->assertSame(4, $this->due()[0]->step);
    }

    public function test_a_paid_purchase_in_the_last_30_days_holds_it_back(): void
    {
        $recent = $this->customer('recente@exemplo.pt', '2025-11-25 08:30:00');
        $this->websiteOrder($recent, '2026-10-30 10:00:00');
        // Qualquer canal conta como "ja esta em contacto connosco".
        $manual = $this->customer('manual@exemplo.pt', '2025-11-25 08:30:00');
        $this->order($manual, '2026-11-20 10:00:00', 'manual');
        // Fora dos 30 dias, sai.
        $old = $this->customer('antiga@exemplo.pt', '2025-11-25 08:30:00');
        $this->websiteOrder($old, '2026-10-20 10:00:00');
        // Uma compra por pagar ou cancelada nao e uma compra.
        $unpaid = $this->customer('por-pagar@exemplo.pt', '2025-11-25 08:30:00');
        $this->order($unpaid, '2026-11-20 10:00:00', 'website', ['status' => 'pending_payment', 'payment_status' => 'pending', 'paid_at' => null]);
        $cancelled = $this->customer('cancelou@exemplo.pt', '2025-11-25 08:30:00');
        $this->order($cancelled, '2026-11-20 10:00:00', 'website', ['status' => 'cancelled']);

        $this->assertSame([$old->id, $unpaid->id, $cancelled->id], $this->dueIds());
        $this->assertSame(3, $this->scan());
    }

    public function test_a_purchase_after_scheduling_skips(): void
    {
        $user = $this->customer('ana@exemplo.pt', '2025-11-25 08:30:00');
        $this->scan();
        $this->assertTrue($this->automation()->stillApplies(AutomationRun::query()->sole()));

        $this->travel(5)->minutes();
        $this->order($user, now()->toDateTimeString(), 'website');
        $this->assertFalse($this->automation()->stillApplies(AutomationRun::query()->sole()));
        $this->deliver();

        $this->assertSame(OutboundEmail::STATUS_SKIPPED, OutboundEmail::query()->sole()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_not_customer_base_gets_nothing(): void
    {
        $this->customer('recusou@exemplo.pt', '2025-11-25 08:30:00')->forceFill(['marketing_opt_out_at' => now()->subMonth()])->save();
        $this->websiteOrder(User::factory()->admin()->create(['email' => 'equipa@exemplo.pt']), '2025-11-25 08:30:00');
        // So uma compra do Etsy: nem e da base.
        $this->order(User::factory()->create(['email' => 'etsy@exemplo.pt']), '2025-11-25 08:30:00', 'etsy');

        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->scan());
    }

    public function test_off_sends_nothing(): void
    {
        $this->customer('ana@exemplo.pt', '2025-11-25 08:30:00');
        $this->automations()->disable(FirstOrderAnniversaryAutomation::KEY, null);

        $this->assertSame(0, $this->scan());
        $this->assertSame([], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(0, AutomationRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        Mail::assertNothingOutgoing();
    }

    public function test_it_starts_off_and_is_listed(): void
    {
        // O estado por omissao: sem linha na tabela, e desligada. (O setUp liga-a, por isso apaga-se.)
        AutomationState::query()->where('key', FirstOrderAnniversaryAutomation::KEY)->delete();
        $this->assertDatabaseMissing('automations', ['key' => FirstOrderAnniversaryAutomation::KEY]);
        $this->assertFalse($this->automations()->enabled(FirstOrderAnniversaryAutomation::KEY));

        $automation = $this->automation();
        $this->assertSame('Aniversário da primeira compra', $automation->label());
        $this->assertNotSame('', $automation->description());
        $this->assertSame(['first_order_anniversary'], $automation->templateKeys());
        $this->assertSame([EmailFamily::CUSTOMER], $automation->families());
    }

    public function test_a_backoffice_order_on_the_website_channel_is_not_a_shop_purchase(): void
    {
        $admin = User::factory()->admin()->create();

        // So uma encomenda do backoffice (canal website, com autor): nada.
        $only = $this->customer('so@exemplo.pt', '2026-06-01 10:00:00');
        $this->order($only, '2025-11-25 08:30:00', 'website', ['created_by_user_id' => $admin->id]);
        $alone = User::factory()->create(['email' => 'sozinha@exemplo.pt']);
        $this->websiteOrder($alone, '2025-11-25 08:30:00')->forceFill(['created_by_user_id' => $admin->id])->save();
        $this->assertSame([], $this->dueIds());

        // A primeira foi do backoffice, a segunda (um ano depois) da loja: conta a da loja.
        $second = User::factory()->create(['email' => 'segunda@exemplo.pt']);
        $this->order($second, '2024-11-25 08:30:00', 'website', ['created_by_user_id' => $admin->id]);
        $this->websiteOrder($second, '2025-11-25 08:30:00');
        $this->assertSame([$second->id], $this->dueIds());
        $this->assertSame(1, $this->due()[0]->step);
    }

    public function test_a_first_purchase_on_another_day_is_not_picked(): void
    {
        $this->customer('outro-dia@exemplo.pt', '2025-03-14 10:00:00');
        $this->customer('semana@exemplo.pt', '2025-11-18 10:00:00');

        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->scan());
        $this->assertSame(0, AutomationRun::query()->count());
    }

    public function test_english_with_the_switch_on_has_an_english_subject(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
        app(LocalizedEmails::class)->enable();
        $this->customer('ana@exemplo.pt', '2025-11-25 08:30:00', 'en');

        $this->assertSame(1, $this->scan());
        $this->assertSame('en', OutboundEmail::query()->sole()->locale);
        $this->deliver();

        Mail::assertSent(FirstOrderAnniversaryMail::class, function (FirstOrderAnniversaryMail $mail): bool {
            $this->assertSame('en', $mail->locale);
            $mail->assertHasSubject('Today marks one year since your first order');

            $html = (string) $mail->render();
            $this->assertStringContainsString('lang="en"', $html);
            $this->assertStringContainsString('one year ago', $html);
            $this->assertStringContainsString('/en', $html);

            return true;
        });
    }

    public function test_the_portuguese_mail_matches_the_fixture(): void
    {
        $user = User::factory()->create(['email' => 'ana@exemplo.pt', 'name' => 'Ana Silva']);

        $mail = new FirstOrderAnniversaryMail($user, 1, 'https://loja.test/', 'https://loja.test/ofertas/sair/fixo');

        $mail->assertHasSubject('Faz hoje um ano que fizeste a tua primeira encomenda');
        $this->assertMatchesMailFixture($mail, 'automations/first-order-anniversary');
    }

    public function test_the_mail_has_the_shop_button_and_the_opt_out(): void
    {
        $this->customer('ana@exemplo.pt', '2025-11-25 08:30:00');
        $this->scan();
        $this->deliver();

        Mail::assertSent(FirstOrderAnniversaryMail::class, function (FirstOrderAnniversaryMail $mail): bool {
            $this->assertSame('https://loja.test/', $mail->shopUrl);
            ['html' => $html, 'text' => $text] = $this->renderMail($mail);

            foreach ([$html, $text] as $part) {
                $this->assertStringContainsString('Olá Ana Silva, foi há um ano que escolheste a 12studio pela primeira vez.', $part);
                $this->assertStringContainsString('Ver a loja', $part);
                $this->assertStringContainsString('/ofertas/sair/', $part);
                // Sem desconto.
                $this->assertStringNotContainsString('€', $part);
                $this->assertStringNotContainsStringIgnoringCase('desconto', $part);
            }

            $headers = $mail->headers()->text;
            $this->assertSame(EmailFamily::CUSTOMER, $headers[EmailFamily::HEADER]);
            $this->assertSame('first_order_anniversary', $headers[EmailFamily::KIND_HEADER]);
            $this->assertStringContainsString('/ofertas/sair/', $headers['List-Unsubscribe']);

            return true;
        });
    }

    public function test_the_template_and_the_preview(): void
    {
        $definition = TemplateCatalog::get('first_order_anniversary');
        $this->assertSame(EmailFamily::CUSTOMER, $definition->family);
        $this->assertSame(['nome', 'anos', 'marca'], array_keys($definition->variables));
        $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
        $this->assertSame(['default' => 'Normal'], TemplatePreview::variants('first_order_anniversary'));

        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'first_order_anniversary']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Faz hoje um ano que fizeste a tua primeira encomenda'))
            ->getContent();
        $this->assertStringContainsString('Olá Ana Silva', $html);
        $this->assertStringContainsString('Ver a loja', $html);
        $this->assertStringNotContainsString('ofertas/sair', $html);
    }
}
