<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\WinBackAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\WinBackMail;
use App\Marketing\ContactKey;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * Saudades: a clientes da base cuja ultima compra paga foi ha entre 120 e
 * 365 dias. Uma por pessoa a cada 365 dias (o passo e o ano de Lisboa).
 */
class WinBackTest extends TestCase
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
        $this->automations()->enable(WinBackAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    /**
     * Um cliente da base: uma compra paga na loja ha `$daysAgo` dias, com a
     * caixa "nao quero ofertas" por marcar.
     */
    private function customer(string $email, float $daysAgo, ?User $user = null, bool $optOut = false): User
    {
        $user ??= User::factory()->create(['email' => $email, 'name' => 'Ana Silva']);
        $createdAt = now()->subMinutes((int) round($daysAgo * 24 * 60));

        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $email,
            'status' => 'delivered',
            'created_at' => $createdAt,
            'paid_at' => $createdAt,
        ]);
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => null,
            'status' => 'completed',
            'marketing_opt_out' => $optOut,
            'created_at' => $createdAt,
        ]);

        return $user;
    }

    /**
     * Outra encomenda do utilizador (sem checkout: do backoffice).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function otherOrder(User $user, float $daysAgo, array $attributes = []): Order
    {
        $createdAt = now()->subMinutes((int) round($daysAgo * 24 * 60));

        return Order::factory()->paid()->create([
            'user_id' => $user->id,
            'email' => $user->email,
            'created_at' => $createdAt,
            'paid_at' => $createdAt,
            ...$attributes,
        ]);
    }

    /** @return list<int> */
    private function dueIds(): array
    {
        return collect($this->automations()->get(WinBackAutomation::KEY)->due(CarbonImmutable::now()))
            ->map(fn (AutomationCandidate $candidate): int => $candidate->subjectId)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  list<User>  $users
     * @return list<int>
     */
    private function ids(array $users): array
    {
        return collect($users)->map(fn (User $user): int => $user->id)->sort()->values()->all();
    }

    public function test_window_120_to_365_days(): void
    {
        $start = $this->customer('Ana@Exemplo.pt', 120);
        $middle = $this->customer('bruno@exemplo.pt', 200);
        $end = $this->customer('carla@exemplo.pt', 364.9);
        $this->customer('recente@exemplo.pt', 119);
        $this->customer('antigo@exemplo.pt', 366);

        // A ultima compra paga e a que conta, venha de onde vier.
        $this->otherOrder($this->customer('voltou@exemplo.pt', 200), 30);
        // Uma cancelada, reembolsada ou por pagar nao e uma compra.
        $cancelled = $this->customer('cancelou@exemplo.pt', 200);
        $this->otherOrder($cancelled, 30, ['status' => 'cancelled']);
        $refunded = $this->customer('reembolso@exemplo.pt', 200);
        $this->otherOrder($refunded, 30, ['status' => 'refunded', 'payment_status' => 'refunded']);
        $pending = $this->customer('por-pagar@exemplo.pt', 200);
        $this->otherOrder($pending, 30, ['status' => 'pending_payment', 'payment_status' => 'pending', 'paid_at' => null]);

        $this->assertSame($this->ids([$start, $middle, $end, $cancelled, $refunded, $pending]), $this->dueIds());

        foreach ($this->automations()->get(WinBackAutomation::KEY)->due(CarbonImmutable::now()) as $candidate) {
            $this->assertSame('user', $candidate->subjectType);
            $this->assertSame(2026, $candidate->step);
            $this->assertSame(EmailFamily::CUSTOMER, $candidate->family);

            if ($candidate->subjectId === $start->id) {
                $this->assertSame('ana@exemplo.pt', $candidate->email);
            }
        }

        $this->assertSame(6, $this->automations()->dueCount(WinBackAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(6, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(6, OutboundEmail::query()->where('kind', 'win_back')->where('family', EmailFamily::CUSTOMER)->count());
    }

    public function test_not_again_within_365_days_across_new_year(): void
    {
        $user = $this->customer('ana@exemplo.pt', 150);

        $this->assertSame(1, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));

        // Um mes depois, ainda na janela: nada.
        $this->travel(30)->days();
        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));

        // No ano seguinte (de Lisboa), mas so a 38 dias da primeira: nada.
        $this->travelTo(Carbon::parse('2027-01-02 10:00:00'));
        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));

        // Uma corrida saltada tambem conta: a de outra pessoa, saltada ha
        // 300 dias, trava-a na mesma.
        $bruno = $this->customer('bruno@exemplo.pt', 150);
        AutomationRun::factory()->create([
            'automation' => WinBackAutomation::KEY,
            'subject_type' => 'user',
            'subject_id' => $bruno->id,
            'step' => 2026,
            'email' => 'bruno@exemplo.pt',
            'skip_reason' => GateDecision::REASON_NO_LONGER_APPLIES,
            'created_at' => now()->subDays(300),
        ]);
        $this->assertSame([], $this->dueIds());

        // Passados 365 dias, com uma compra que a pos outra vez na janela: outra.
        $this->travelTo(Carbon::parse('2027-05-01 10:00:00'));
        $this->otherOrder($user, 0);
        $this->travelTo(Carbon::parse('2027-11-26 10:00:00'));
        $this->assertSame([$user->id], $this->dueIds());
        $this->assertSame(1, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));

        $this->assertSame([2026, 2027], AutomationRun::query()->where('automation', WinBackAutomation::KEY)->where('subject_id', $user->id)->orderBy('step')->pluck('step')->all());
        $this->assertSame(2, OutboundEmail::query()->where('kind', 'win_back')->count());
    }

    /**
     * O que muda entre o agendamento e a saida.
     *
     * @return array<string, array{0: Closure(User): void, 1: string}>
     */
    public static function reasonsToSkip(): array
    {
        return [
            'bought again' => [fn (User $user) => Order::factory()->paid()->create(['user_id' => $user->id, 'email' => $user->email]), GateDecision::REASON_NO_LONGER_APPLIES],
            'left the customer base' => [fn (User $user) => $user->forceFill(['marketing_opt_out_at' => now()])->save(), GateDecision::REASON_NO_CUSTOMER_BASE],
            'turned off' => [fn (User $user) => app(Automations::class)->disable(WinBackAutomation::KEY, null), GateDecision::REASON_AUTOMATION_OFF],
        ];
    }

    /**
     * @param  Closure(User): void  $change
     */
    #[DataProvider('reasonsToSkip')]
    public function test_a_new_purchase_skips(Closure $change, string $reason): void
    {
        $user = $this->customer('ana@exemplo.pt', 150);
        $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now());
        $this->assertTrue($this->automations()->get(WinBackAutomation::KEY)->stillApplies(AutomationRun::query()->sole()));

        $this->travel(5)->minutes();
        $change($user);
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame($reason, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_an_order_paid_after_scheduling_skips(): void
    {
        // Uma encomenda de ha dois dias, ainda por pagar: nao e uma compra.
        $user = $this->customer('ana@exemplo.pt', 150);
        $order = Order::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'status' => 'pending_payment', 'payment_status' => 'pending', 'paid_at' => null, 'created_at' => now()->subDays(2)]);
        $this->assertSame(1, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->sole();
        $this->assertTrue($this->automations()->get(WinBackAutomation::KEY)->stillApplies($run));

        // Paga depois do agendamento: conta, mesmo criada antes.
        $this->travel(5)->minutes();
        $order->forceFill(['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now()])->save();
        $this->assertFalse($this->automations()->get(WinBackAutomation::KEY)->stillApplies($run));
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_an_unpaid_new_order_does_not_skip(): void
    {
        $user = $this->customer('ana@exemplo.pt', 150);
        $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now());

        $this->travel(5)->minutes();
        Order::factory()->create(['user_id' => $user->id, 'email' => $user->email, 'status' => 'pending_payment', 'payment_status' => 'pending']);
        $this->deliver();

        Mail::assertSent(WinBackMail::class, 1);
    }

    public function test_not_customer_base_gets_nothing(): void
    {
        // Recusou ofertas na conta.
        $this->customer('recusou@exemplo.pt', 150)->forceFill(['marketing_opt_out_at' => now()->subMonth()])->save();
        // Marcou "nao quero ofertas" no checkout.
        $this->customer('caixa@exemplo.pt', 150, optOut: true);
        // So compras sem checkout da loja (backoffice, link de pagamento).
        $this->otherOrder(User::factory()->create(['email' => 'balcao@exemplo.pt']), 150);
        // A compra da loja foi reembolsada.
        $refunded = $this->customer('reembolso@exemplo.pt', 150);
        Order::query()->where('user_id', $refunded->id)->update(['status' => 'refunded', 'payment_status' => 'refunded']);
        // A equipa.
        $this->customer('equipa@exemplo.pt', 150, User::factory()->admin()->create(['email' => 'equipa@exemplo.pt']));

        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(0, AutomationRun::query()->count());
    }

    public function test_the_mail_has_the_shop_button_and_the_opt_out(): void
    {
        $this->customer('Ana@Exemplo.pt', 150);
        $this->customer('sem-nome@exemplo.pt', 150, User::factory()->create(['email' => 'sem-nome@exemplo.pt', 'name' => 'sem-nome']));
        $this->automations()->scanOne(WinBackAutomation::KEY, CarbonImmutable::now());
        $this->deliver();

        /** @var array<string, WinBackMail> $sent */
        $sent = [];
        Mail::assertSent(WinBackMail::class, function (WinBackMail $mail) use (&$sent): bool {
            $sent[$mail->to[0]['address']] = $mail;

            return true;
        });
        $this->assertCount(2, $sent);

        $mail = $sent['ana@exemplo.pt'];
        $mail->assertHasSubject('Há novidades na 12studio');
        $this->assertSame('https://loja.test/', $mail->shopUrl);

        ['html' => $html, 'text' => $text] = $this->renderMail($mail);
        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('Olá Ana Silva, já há algum tempo que não passas pela 12studio.', $part);
            $this->assertStringContainsString('Ver a loja', $part);
            $this->assertStringContainsString('https://loja.test/', $part);
            $this->assertStringContainsString('/ofertas/sair/', $part);
            // Sem desconto.
            $this->assertStringNotContainsString('€', $part);
            $this->assertStringNotContainsStringIgnoringCase('desconto', $part);
        }

        $headers = $mail->headers()->text;
        $this->assertSame(EmailFamily::CUSTOMER, $headers[EmailFamily::HEADER]);
        $this->assertSame('win_back', $headers[EmailFamily::KIND_HEADER]);
        $this->assertStringContainsString('/ofertas/sair/', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);

        // Sem nome verdadeiro (so o que vem antes do @): o recurso.
        $this->assertStringContainsString('Olá cliente, já há algum tempo', $this->renderMail($sent['sem-nome@exemplo.pt'])['text']);
    }

    public function test_preview_with_sample_data(): void
    {
        $definition = TemplateCatalog::get('win_back');
        $this->assertSame(EmailFamily::CUSTOMER, $definition->family);
        $this->assertSame(['nome', 'marca'], array_keys($definition->variables));
        $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
        $this->assertSame(['default' => 'Normal'], TemplatePreview::variants('win_back'));
        $this->assertSame(['win_back'], $this->automations()->get(WinBackAutomation::KEY)->templateKeys());

        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'win_back']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Há novidades na 12studio'))
            ->getContent();
        $this->assertStringContainsString('Olá Ana Silva', $html);
        $this->assertStringContainsString('Ver a loja', $html);
        $this->assertStringNotContainsString('ofertas/sair', $html);

        // "Ver como" um cliente: o nome dele.
        $this->customer('real@exemplo.pt', 150, User::factory()->create(['email' => 'real@exemplo.pt', 'name' => 'Rita Real']));
        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'win_back', 'contacto' => ContactKey::encode('real@exemplo.pt')]))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '0')
            ->getContent();
        $this->assertStringContainsString('Olá Rita Real', $html);
    }
}
