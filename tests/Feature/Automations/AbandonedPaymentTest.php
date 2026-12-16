<?php

namespace Tests\Feature\Automations;

use App\Automations\AbandonedPaymentAutomation;
use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\ReminderPermission;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\AbandonedPaymentMail;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\User;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use App\Shop\CartEmail;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * O pagamento abandonado: um checkout da loja que expirou sem pagamento, ha
 * entre 1 e 48 horas, so o mais recente de cada email e uma vez por semana.
 * A familia segue a regra D1(a); sem base, a corrida fica sem email.
 */
class AbandonedPaymentTest extends TestCase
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
        $this->automations()->enable(AbandonedPaymentAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function automation(): AbandonedPaymentAutomation
    {
        $automation = $this->automations()->get(AbandonedPaymentAutomation::KEY);
        $this->assertInstanceOf(AbandonedPaymentAutomation::class, $automation);

        return $automation;
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    /**
     * Um checkout aberto cuja sessao expirou ha `$hoursAgo` horas.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function abandoned(string $email = 'Ana@Exemplo.pt ', float $hoursAgo = 2, array $attributes = []): Checkout
    {
        $expiresAt = now()->subMinutes((int) round($hoursAgo * 60));

        return Checkout::factory()->create([
            'customer' => ['name' => 'Ana Silva', 'email' => $email, 'phone' => '912345678', 'nif' => null],
            'status' => 'open',
            'expires_at' => $expiresAt,
            'created_at' => $expiresAt->copy()->subMinutes(30),
            'updated_at' => $expiresAt->copy()->subMinutes(30),
            'items_snapshot' => [
                $this->line('Vaso Geométrico', 'Grande', 2),
                $this->line('Marcador de livro', null, 1),
            ],
            ...$attributes,
        ]);
    }

    /** @return array<string, mixed> */
    private function line(string $name, ?string $label, int $qty): array
    {
        return [
            'variant_id' => null,
            'product_name' => $name,
            'variant_label' => $label,
            'sku' => 'SKU',
            'qty' => $qty,
            'unit_price_cents' => 1500,
            'personalization_surcharge_cents' => 0,
            'line_total_cents' => 1500 * $qty,
            'vat_rate' => 23,
            'personalization' => null,
            'fulfillment_mode' => 'in_stock',
            'image_url' => null,
        ];
    }

    /** Um cliente da base (CustomerBase), com a compra paga de ha um mes. */
    private function customer(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $email,
            'status' => 'shipped',
            'created_at' => now()->subMonth(),
        ]);
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => null,
            'status' => 'completed',
            'marketing_opt_out' => false,
            'created_at' => now()->subMonth(),
        ]);

        return $user;
    }

    /** @return list<int> */
    private function dueIds(): array
    {
        return collect($this->automation()->due(CarbonImmutable::now()))
            ->map(fn (AutomationCandidate $candidate): int => $candidate->subjectId)
            ->sort()
            ->values()
            ->all();
    }

    public function test_due_window_newest_checkout_per_email_and_once_a_week(): void
    {
        // Todos com base (inscritos com os lembretes): um checkout de visitante
        // sem base nem e candidato (R16).
        foreach (['ana', 'bruno', 'carla', 'dora', 'ines', 'joana'] as $name) {
            NewsletterSubscription::factory()->create(['email' => "{$name}@exemplo.pt", 'topics' => NewsletterTopics::ALL]);
        }

        $inside = $this->abandoned('Ana@Exemplo.pt ', 2);
        $nearStart = $this->abandoned('bruno@exemplo.pt', 1.25);
        $nearEnd = $this->abandoned('carla@exemplo.pt', 47.5);

        // Fora da janela, ainda a decorrer, ou ja com encomenda.
        $this->abandoned('cedo@exemplo.pt', 0.5);
        $this->abandoned('tarde@exemplo.pt', 49);
        $this->abandoned('a-pagar@exemplo.pt', -0.25);
        $this->abandoned('expirado@exemplo.pt', 2, ['status' => 'expired']);
        $this->abandoned('completo@exemplo.pt', 2, ['status' => 'completed', 'order_id' => Order::factory()->create()->id]);
        $this->abandoned('com-encomenda@exemplo.pt', 2, ['order_id' => Order::factory()->create()->id]);
        $this->abandoned('x', 2, ['customer' => null]);

        // Do mesmo email, so o mais recente: o de ontem nao, o de hoje sim.
        $this->abandoned('dora@exemplo.pt', 20);
        $newest = $this->abandoned('dora@exemplo.pt', 3);
        // E um mais recente ainda a decorrer tira o anterior.
        $this->abandoned('eva@exemplo.pt', 3);
        $this->abandoned('EVA@exemplo.pt', -0.25);

        // Pagou (ou ficou a pagar no Multibanco) depois do checkout.
        $this->abandoned('filipa@exemplo.pt', 3);
        Order::factory()->paid()->create(['email' => 'Filipa@Exemplo.pt']);
        $this->abandoned('gil@exemplo.pt', 3);
        Order::factory()->create(['email' => 'gil@exemplo.pt', 'status' => 'pending_payment', 'payment_status' => 'pending']);
        // Uma encomenda paga de antes do checkout nao conta.
        Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'created_at' => now()->subDays(10)]);

        // Uma vez por semana: ha 3 dias ja teve um, ha 8 dias ja pode voltar.
        $this->abandoned('hugo@exemplo.pt', 3);
        AutomationRun::factory()->create(['automation' => AbandonedPaymentAutomation::KEY, 'subject_type' => 'checkout', 'email' => 'hugo@exemplo.pt', 'created_at' => now()->subDays(3)]);
        $again = $this->abandoned('ines@exemplo.pt', 3);
        AutomationRun::factory()->create(['automation' => AbandonedPaymentAutomation::KEY, 'subject_type' => 'checkout', 'email' => 'ines@exemplo.pt', 'created_at' => now()->subDays(8)]);
        // A corrida de outra automacao nao conta.
        $other = $this->abandoned('joana@exemplo.pt', 3);
        AutomationRun::factory()->create(['automation' => 'teste', 'email' => 'joana@exemplo.pt', 'created_at' => now()->subDay()]);

        $expected = collect([$inside, $nearStart, $nearEnd, $newest, $again, $other])->map(fn (Checkout $checkout): int => $checkout->id)->sort()->values()->all();
        $this->assertSame($expected, $this->dueIds());

        foreach ($this->automation()->due(CarbonImmutable::now()) as $candidate) {
            $this->assertSame('checkout', $candidate->subjectType);
            $this->assertSame(1, $candidate->step);
            $this->assertSame(now()->toDateTimeString(), $candidate->runAt->toDateTimeString());

            if ($candidate->subjectId === $inside->id) {
                $this->assertSame('ana@exemplo.pt', $candidate->email);
            }
        }

        // O varrimento agenda uma vez, corra as vezes que correr.
        $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now());
        $runs = AutomationRun::query()->where('automation', AbandonedPaymentAutomation::KEY)->where('subject_type', 'checkout')->count();
        $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now());
        $this->assertSame($runs, AutomationRun::query()->where('automation', AbandonedPaymentAutomation::KEY)->where('subject_type', 'checkout')->count());

        // Uma hora depois, ninguem volta: cada um ja tem a sua corrida.
        $this->travel(1)->hours();
        $this->assertSame(0, $this->automations()->dueCount(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
    }

    public function test_family_follows_d1a_and_without_base_no_email(): void
    {
        $this->customer('cliente@exemplo.pt');
        $this->customer('ambos@exemplo.pt');
        NewsletterSubscription::factory()->create(['email' => 'ambos@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'leitor@exemplo.pt', 'topics' => NewsletterTopics::ALL]);
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@exemplo.pt']);
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'saiu@exemplo.pt']);

        $checkouts = [];
        foreach (['Cliente@Exemplo.pt', 'ambos@exemplo.pt', 'leitor@exemplo.pt', 'pendente@exemplo.pt', 'saiu@exemplo.pt', 'ninguem@exemplo.pt'] as $email) {
            $checkouts[(string) PromoCode::normalizeEmail($email)] = $this->abandoned($email);
        }

        $families = collect($this->automation()->due(CarbonImmutable::now()))
            ->mapWithKeys(fn (AutomationCandidate $candidate): array => [$candidate->email => $candidate->family])
            ->all();
        // Um checkout de visitante sem base nem e candidato (R16): o email
        // escrito pode ser de um estranho e nao fica 24 meses numa corrida.
        $this->assertSame([
            'ambos@exemplo.pt' => EmailFamily::CUSTOMER,
            'cliente@exemplo.pt' => EmailFamily::CUSTOMER,
            'leitor@exemplo.pt' => EmailFamily::MARKETING,
        ], collect($families)->sortKeys()->all());

        $this->assertSame(3, $this->automations()->dueCount(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(3, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));

        // Sem base: nenhuma corrida, nem linha na caixa de saida.
        foreach (['pendente@exemplo.pt', 'saiu@exemplo.pt', 'ninguem@exemplo.pt'] as $email) {
            $this->assertFalse(AutomationRun::query()->where('subject_id', $checkouts[$email]->id)->exists());
            $this->assertFalse(AutomationRun::query()->where('email', $email)->exists());
        }

        $this->assertSame(
            ['ambos@exemplo.pt' => EmailFamily::CUSTOMER, 'cliente@exemplo.pt' => EmailFamily::CUSTOMER, 'leitor@exemplo.pt' => EmailFamily::MARKETING],
            OutboundEmail::query()->where('kind', 'abandoned_payment')->orderBy('email')->pluck('family', 'email')->all(),
        );
        // Como marketing, a linha leva o tema dos lembretes; como cliente, nenhum.
        $this->assertSame(
            ['ambos@exemplo.pt' => null, 'cliente@exemplo.pt' => null, 'leitor@exemplo.pt' => NewsletterTopics::REMINDERS],
            OutboundEmail::query()->where('kind', 'abandoned_payment')->orderBy('email')->pluck('topic', 'email')->all(),
        );

        $this->deliver();

        Mail::assertSent(AbandonedPaymentMail::class, 3);
        Mail::assertSent(AbandonedPaymentMail::class, fn (AbandonedPaymentMail $mail): bool => $mail->hasTo('leitor@exemplo.pt')
            && $mail->familyHeaders()[EmailFamily::HEADER] === EmailFamily::MARKETING);
        Mail::assertSent(AbandonedPaymentMail::class, fn (AbandonedPaymentMail $mail): bool => $mail->hasTo('cliente@exemplo.pt')
            && $mail->familyHeaders()[EmailFamily::HEADER] === EmailFamily::CUSTOMER);
        $this->assertSame(3, OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->count());
    }

    /**
     * O que muda entre o agendamento e a saida.
     *
     * @return array<string, array{0: Closure(Checkout): void, 1: string}>
     */
    public static function reasonsToSkip(): array
    {
        return [
            'paid with another checkout' => [fn (Checkout $checkout) => Order::factory()->paid()->create(['email' => 'cliente@exemplo.pt']), GateDecision::REASON_NO_LONGER_APPLIES],
            'this checkout got its order' => [fn (Checkout $checkout) => $checkout->update(['status' => 'completed', 'order_id' => Order::factory()->create()->id, 'customer' => null]), GateDecision::REASON_NO_LONGER_APPLIES],
            'the checkout was pruned' => [fn (Checkout $checkout) => $checkout->delete(), GateDecision::REASON_NO_LONGER_APPLIES],
            'the automation was turned off' => [fn (Checkout $checkout) => app(Automations::class)->disable(AbandonedPaymentAutomation::KEY, null), GateDecision::REASON_AUTOMATION_OFF],
        ];
    }

    /**
     * @param  Closure(Checkout): void  $change
     */
    #[DataProvider('reasonsToSkip')]
    public function test_paid_after_scheduling_skips(Closure $change, string $reason): void
    {
        $this->customer('cliente@exemplo.pt');
        $checkout = $this->abandoned('cliente@exemplo.pt');
        $this->assertSame(1, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $this->assertTrue($this->automation()->stillApplies(AutomationRun::query()->sole()));

        $this->travel(5)->minutes();
        $change($checkout);
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame($reason, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_a_customer_who_unticked_the_reminders_gets_no_abandoned_payment(): void
    {
        // Cliente da base com uma inscricao v2 sem os lembretes: nem agendado...
        $this->customer('desmarcou@exemplo.pt');
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::PROMOS])->create(['email' => 'desmarcou@exemplo.pt']);
        $this->abandoned('desmarcou@exemplo.pt');
        // ...e, se os tirar depois de agendado, salta na hora de sair.
        $this->customer('depois@exemplo.pt');
        $later = NewsletterSubscription::factory()->create(['email' => 'depois@exemplo.pt']);
        $this->abandoned('depois@exemplo.pt');

        $families = collect($this->automation()->due(CarbonImmutable::now()))
            ->mapWithKeys(fn (AutomationCandidate $candidate): array => [$candidate->email => $candidate->family])
            ->all();
        // Um checkout de visitante sem familia nem e candidato (R16).
        $this->assertArrayNotHasKey('desmarcou@exemplo.pt', $families);
        $this->assertSame(EmailFamily::CUSTOMER, $families['depois@exemplo.pt']);

        $this->assertSame(1, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        app(Subscriptions::class)->updateTopics($later, [NewsletterTopics::NEWS]);
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame('depois@exemplo.pt', $row->email);
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_a_newer_checkout_after_scheduling_skips(): void
    {
        $this->customer('cliente@exemplo.pt');
        $this->abandoned('cliente@exemplo.pt');
        $this->assertSame(1, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->sole();
        $this->assertTrue($this->automation()->stillApplies($run));

        // Entretanto voltou ao pagamento (o mesmo email, escrito de outra
        // maneira): essa compra ainda decorre, o lembrete ja nao faz sentido.
        $this->travel(5)->minutes();
        Checkout::factory()->create([
            'customer' => ['name' => 'Ana Silva', 'email' => ' Cliente@Exemplo.pt', 'phone' => '912345678', 'nif' => null],
            'status' => 'open',
            'expires_at' => now()->addMinutes(30),
        ]);
        $this->assertFalse($this->automation()->stillApplies($run));
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_the_mail_lists_items_has_the_link_and_the_opt_out(): void
    {
        $this->customer('cliente@exemplo.pt');
        NewsletterSubscription::factory()->create(['email' => 'leitor@exemplo.pt', 'topics' => NewsletterTopics::ALL]);
        $checkout = $this->abandoned('Cliente@Exemplo.pt');
        $this->abandoned('leitor@exemplo.pt');
        $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now());
        $this->deliver();

        /** @var array<string, AbandonedPaymentMail> $sent */
        $sent = [];
        Mail::assertSent(AbandonedPaymentMail::class, function (AbandonedPaymentMail $mail) use (&$sent): bool {
            $sent[$mail->to[0]['address']] = $mail;

            return true;
        });
        $this->assertCount(2, $sent);

        $mail = $sent['cliente@exemplo.pt'];
        $this->assertTrue($mail->checkout->is($checkout));
        $mail->assertHasSubject('Ficou uma compra a meio na 12studio');

        // O link: assinado sobre o caminho, com o host do APP_URL, 14 dias e
        // sem dados pessoais.
        $url = $mail->recoverUrl;
        $this->assertStringStartsWith("https://loja.test/carrinho/recuperar/{$checkout->id}?", $url);
        $this->assertTrue(URL::hasValidRelativeSignature(Request::create($url)));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame((string) now()->addDays(14)->getTimestamp(), $query['expires']);
        $this->assertStringNotContainsStringIgnoringCase('cliente', $url);
        $this->assertStringNotContainsString('%40', $url);

        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('Começaste uma compra na 12studio e o pagamento não chegou ao fim.', $part);
            $this->assertStringContainsString('Vaso Geométrico', $part);
            $this->assertStringContainsString('Grande', $part);
            $this->assertStringContainsString('× 2', $part);
            $this->assertStringContainsString('Marcador de livro', $part);
            $this->assertStringContainsString('Voltar ao carrinho', $part);
            $this->assertStringContainsString('/carrinho/recuperar/'.$checkout->id, $part);
            $this->assertStringContainsString('Se tiveres alguma dúvida, responde a este email.', $part);
            // A saida da familia `customer`: a das ofertas.
            $this->assertStringContainsString('/ofertas/sair/', $part);
            $this->assertStringNotContainsString('newsletter/sair', $part);
            // Sem precos (podem ter mudado) e sem nome.
            $this->assertStringNotContainsString('€', $part);
            $this->assertStringNotContainsString('15,00', $part);
            $this->assertStringNotContainsString('Ana Silva', $part);
        }

        $headers = $mail->headers()->text;
        $this->assertSame(EmailFamily::CUSTOMER, $headers[EmailFamily::HEADER]);
        $this->assertSame('abandoned_payment', $headers[EmailFamily::KIND_HEADER]);
        $this->assertStringContainsString('/ofertas/sair/', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);

        // A familia `marketing` sai pela newsletter.
        $marketing = $sent['leitor@exemplo.pt'];
        ['html' => $html, 'text' => $text] = $this->renderMail($marketing);
        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('/newsletter/sair/', $part);
            $this->assertStringNotContainsString('ofertas/sair', $part);
        }
        $headers = $marketing->headers()->text;
        $this->assertSame(EmailFamily::MARKETING, $headers[EmailFamily::HEADER]);
        $this->assertStringContainsString('/newsletter/sair/', $headers['List-Unsubscribe']);
    }

    public function test_checkout_de_visitante_com_caixa_sai_como_reminder(): void
    {
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt');
        $checkout = $this->abandoned('Ana@Exemplo.pt ', 2, ['cart_id' => $cart->id]);

        $this->assertSame(1, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::REMINDER, AutomationRun::query()->where('subject_id', $checkout->id)->sole()->family);

        $this->deliver();

        Mail::assertSent(AbandonedPaymentMail::class, 1);
        Mail::assertSent(AbandonedPaymentMail::class, fn (AbandonedPaymentMail $mail): bool => $mail->hasTo('ana@exemplo.pt')
            && $mail->familyHeaders()[EmailFamily::HEADER] === EmailFamily::REMINDER
            && str_contains($mail->render(), 'lembretes/sair/')
            && str_contains($mail->headers()->text['List-Unsubscribe'], 'lembretes/sair/'));
    }

    public function test_checkout_com_outro_email_que_o_da_caixa_fica_no_base(): void
    {
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt');
        $checkout = $this->abandoned('rui@exemplo.pt', 2, ['cart_id' => $cart->id]);

        $this->assertSame(0, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $this->assertFalse(AutomationRun::query()->where('subject_id', $checkout->id)->exists());
    }

    public function test_checkout_de_conta_sem_base_continua_a_guardar_a_corrida_no_base(): void
    {
        // So o de visitante deixa de ter corrida (R16); o de uma conta fica como estava.
        $user = User::factory()->create(['email' => 'conta@exemplo.pt']);
        $checkout = $this->abandoned('conta@exemplo.pt', 2, ['user_id' => $user->id]);

        $this->assertSame([$checkout->id], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->where('subject_id', $checkout->id)->sole();
        $this->assertNull($run->family);
        $this->assertSame(GateDecision::REASON_NO_BASE, $run->skip_reason);
    }

    public function test_o_rodape_do_lembrete_de_pagamento_diz_a_razao_certa(): void
    {
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt');
        $this->abandoned('ana@exemplo.pt', 2, ['cart_id' => $cart->id]);
        $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now());
        $this->deliver();

        Mail::assertSent(AbandonedPaymentMail::class, function (AbandonedPaymentMail $mail): bool {
            $html = $mail->render();

            return str_contains($html, 'ao finalizar uma compra na loja, marcaste a caixa para receberes lembretes de compra')
                && str_contains($html, 'Não quero mais lembretes')
                && str_contains($html, 'lembretes/sair/')
                && ! str_contains($html, 'compraste');
        });
    }

    public function test_um_lembrete_so_por_compra_o_do_carrinho_ja_enviado_tira_o_do_pagamento(): void
    {
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt');
        // O lembrete do carrinho ja saiu.
        $run = AutomationRun::factory()->create([
            'automation' => 'abandoned_cart', 'subject_type' => 'cart', 'subject_id' => $cart->id,
            'email' => 'ana@exemplo.pt', 'family' => EmailFamily::REMINDER,
        ]);
        OutboundEmail::factory()->create(['automation_run_id' => $run->id, 'email' => 'ana@exemplo.pt', 'family' => EmailFamily::REMINDER, 'status' => OutboundEmail::STATUS_SENT]);

        // Abriu o checkout pelo link e este expirou.
        $checkout = $this->abandoned('ana@exemplo.pt', 2, ['cart_id' => $cart->id]);

        $this->assertSame(0, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $this->assertFalse(AutomationRun::query()->where('subject_id', $checkout->id)->where('automation', AbandonedPaymentAutomation::KEY)->exists());

        // O proprio lembrete do carrinho continua a ter aval (so conta o dos outros).
        $this->assertTrue(app(ReminderPermission::class)->allows('ana@exemplo.pt', $run));

        // E o gate recusaria um segundo, mesmo que a linha existisse.
        $second = AutomationRun::factory()->create([
            'automation' => AbandonedPaymentAutomation::KEY, 'subject_type' => 'checkout', 'subject_id' => $checkout->id, 'step' => 2,
            'email' => 'ana@exemplo.pt', 'family' => EmailFamily::REMINDER,
        ]);
        $this->assertFalse(app(ReminderPermission::class)->allows('ana@exemplo.pt', $second));
    }

    public function test_um_lembrete_so_por_compra_tambem_para_cliente_da_base_com_a_caixa(): void
    {
        $this->customer('cliente@exemplo.pt');
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'cliente@exemplo.pt', true, 'pt');
        // O lembrete do carrinho (reminder) ja saiu.
        $run = AutomationRun::factory()->create([
            'automation' => 'abandoned_cart', 'subject_type' => 'cart', 'subject_id' => $cart->id,
            'email' => 'cliente@exemplo.pt', 'family' => EmailFamily::REMINDER,
        ]);
        OutboundEmail::factory()->create(['automation_run_id' => $run->id, 'email' => 'cliente@exemplo.pt', 'family' => EmailFamily::REMINDER, 'status' => OutboundEmail::STATUS_SENT]);

        $checkout = $this->abandoned('cliente@exemplo.pt', 2, ['cart_id' => $cart->id]);

        $this->assertSame(0, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $this->assertFalse(AutomationRun::query()->where('subject_id', $checkout->id)->where('automation', AbandonedPaymentAutomation::KEY)->exists());
    }

    public function test_um_lembrete_que_saltou_nao_tira_o_seguinte(): void
    {
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt');
        $run = AutomationRun::factory()->create([
            'automation' => 'abandoned_cart', 'subject_type' => 'cart', 'subject_id' => $cart->id,
            'email' => 'ana@exemplo.pt', 'family' => EmailFamily::REMINDER,
        ]);
        OutboundEmail::factory()->create(['automation_run_id' => $run->id, 'email' => 'ana@exemplo.pt', 'family' => EmailFamily::REMINDER, 'status' => OutboundEmail::STATUS_SKIPPED]);

        $this->assertTrue(app(ReminderPermission::class)->allowsForCart('ana@exemplo.pt', $cart));
    }

    public function test_checkout_de_visitante_com_email_de_cliente_continua_como_customer(): void
    {
        $this->customer('cliente@exemplo.pt');
        $cart = Cart::factory()->create();
        $checkout = $this->abandoned('cliente@exemplo.pt', 2, ['cart_id' => $cart->id]);

        $this->assertSame(1, $this->automations()->scanOne(AbandonedPaymentAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::CUSTOMER, AutomationRun::query()->where('subject_id', $checkout->id)->sole()->family);
    }

    public function test_preview_with_sample_data(): void
    {
        $definition = TemplateCatalog::get('abandoned_payment');
        $this->assertSame(['marca'], array_keys($definition->variables));
        $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
        $this->assertSame(['default' => 'Normal'], TemplatePreview::variants('abandoned_payment'));
        $this->assertSame(['abandoned_payment'], $this->automation()->templateKeys());

        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'abandoned_payment']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Ficou uma compra a meio na 12studio'))
            ->getContent();

        $this->assertStringContainsString('Vaso Geométrico', $html);
        $this->assertStringContainsString('Voltar ao carrinho', $html);
        // Links inertes: so a loja.
        $this->assertStringNotContainsString('carrinho/recuperar', $html);
        $this->assertStringNotContainsString('signature=', $html);
        $this->assertDatabaseCount('checkouts', 0);
    }
}
