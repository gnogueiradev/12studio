<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\CareTipsAutomation;
use App\Automations\ReviewRequestAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\CareTipsMail;
use App\Mail\ReviewRequestMail;
use App\Marketing\ContactKey;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Models\Variant;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * Depois do envio: os cuidados com a peca (3 a 7 dias, uma vez por email
 * para sempre) e o pedido de opiniao (10 a 14 dias, uma vez por email a cada
 * 90 dias). So encomendas da loja de clientes da base; familia `customer`,
 * com a saida das ofertas.
 */
class ShippedFollowUpsTest extends TestCase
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
        $this->automations()->enable(CareTipsAutomation::KEY, null);
        $this->automations()->enable(ReviewRequestAutomation::KEY, null);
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
     * Uma encomenda da loja, paga e enviada ha `$daysAgo` dias, de um cliente
     * da base (o checkout da propria encomenda tem a caixa por marcar).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function shipped(string $email, float $daysAgo, array $attributes = [], ?User $user = null, bool $optOut = false): Order
    {
        $user ??= User::query()->where('email', mb_strtolower(trim($email)))->first()
            ?? User::factory()->create(['email' => mb_strtolower(trim($email)), 'name' => 'Ana Silva']);

        $shippedAt = now()->subMinutes((int) round($daysAgo * 24 * 60));

        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $email,
            'customer_name' => 'Nome Da Encomenda',
            'status' => 'shipped',
            'shipped_at' => $shippedAt,
            'created_at' => $shippedAt->copy()->subDays(2),
            ...$attributes,
        ]);

        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => null,
            'status' => 'completed',
            'marketing_opt_out' => $optOut,
        ]);

        return $order;
    }

    /** @return list<int> */
    private function dueIds(string $key): array
    {
        return collect($this->automations()->get($key)->due(CarbonImmutable::now()))
            ->map(fn (AutomationCandidate $candidate): int => $candidate->subjectId)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  list<Order>  $orders
     * @return list<int>
     */
    private function ids(array $orders): array
    {
        return collect($orders)->map(fn (Order $order): int => $order->id)->sort()->values()->all();
    }

    public function test_catalog_orders_receive_one_signed_review_invite_after_recorded_delivery(): void
    {
        $delivered = $this->shipped('entregue@exemplo.pt', 11, ['status' => 'delivered', 'delivered_at' => now()->subDays(3)]);
        // Enviada ha 5 dias e sem entrega registada: ainda fora das duas janelas.
        $shipped = $this->shipped('enviado@exemplo.pt', 5);
        $optedOut = $this->shipped('sem-convite@exemplo.pt', 11, [
            'status' => 'delivered', 'delivered_at' => now()->subDays(3),
        ], optOut: true);
        $variant = Variant::factory()->create();
        foreach ([$delivered, $shipped, $optedOut] as $order) {
            OrderItem::factory()->for($order)->for($variant)->create();
        }

        $this->assertSame([$delivered->id], $this->dueIds(ReviewRequestAutomation::KEY));
        $this->assertSame(1, $this->automations()->scanOne(ReviewRequestAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->scanOne(ReviewRequestAutomation::KEY, CarbonImmutable::now()));
        $this->deliver();
        Mail::assertSent(ReviewRequestMail::class, function (ReviewRequestMail $mail) use ($delivered): bool {
            $this->assertSame($delivered->id, $mail->order->id);
            $this->assertNotNull($mail->verifiedReviewUrl);
            $this->assertStringContainsString('signature=', $mail->verifiedReviewUrl);
            $this->get($mail->verifiedReviewUrl)->assertOk();

            return true;
        });
    }

    /**
     * A entrega so se regista a mao. Uma encomenda do catalogo que fica em
     * "enviada" recebe o convite da janela do envio, sem o link verificado.
     */
    public function test_catalog_orders_without_recorded_delivery_still_get_the_shipping_window_invite(): void
    {
        $stuck = $this->shipped('enviada@exemplo.pt', 11);
        $delivered = $this->shipped('entregue-tarde@exemplo.pt', 11, ['status' => 'delivered', 'delivered_at' => now()->subDays(10)]);
        $variant = Variant::factory()->create();
        foreach ([$stuck, $delivered] as $order) {
            OrderItem::factory()->for($order)->for($variant)->create();
        }

        // A entregue ja passou a janela dela: nao volta pela do envio.
        $this->assertSame([$stuck->id], $this->dueIds(ReviewRequestAutomation::KEY));
        $this->assertSame(1, $this->automations()->scanOne(ReviewRequestAutomation::KEY, CarbonImmutable::now()));
        $this->deliver();

        Mail::assertSent(ReviewRequestMail::class, function (ReviewRequestMail $mail) use ($stuck): bool {
            $this->assertSame($stuck->id, $mail->order->id);
            $this->assertNull($mail->verifiedReviewUrl);

            return true;
        });
    }

    public function test_windows_and_once_per_email_rules(): void
    {
        // Cuidados: entre 3 e 7 dias depois do envio.
        $careStart = $this->shipped('Ana@Exemplo.pt ', 3);
        $careMiddle = $this->shipped('bruno@exemplo.pt', 5);
        $careEnd = $this->shipped('carla@exemplo.pt', 6.9);
        $early = $this->shipped('cedo@exemplo.pt', 2.5);
        $this->shipped('tarde@exemplo.pt', 7.5);
        $this->shipped('sem-envio@exemplo.pt', 5, ['shipped_at' => null]);

        // Uma vez por email, para sempre: ja teve (ha um ano), nao volta.
        $this->shipped('dora@exemplo.pt', 5);
        AutomationRun::factory()->create(['automation' => CareTipsAutomation::KEY, 'email' => 'dora@exemplo.pt', 'created_at' => now()->subYear()]);
        // Mesmo uma corrida que saltou conta.
        $this->shipped('eva@exemplo.pt', 5);
        AutomationRun::factory()->create(['automation' => CareTipsAutomation::KEY, 'email' => 'eva@exemplo.pt', 'family' => null, 'skip_reason' => 'no_base', 'created_at' => now()->subMonths(3)]);
        // A corrida de outra automacao nao conta.
        $other = $this->shipped('filipa@exemplo.pt', 5);
        AutomationRun::factory()->create(['automation' => ReviewRequestAutomation::KEY, 'email' => 'filipa@exemplo.pt', 'created_at' => now()->subDay()]);
        // Duas encomendas do mesmo email na janela: so a primeira.
        $first = $this->shipped('gil@exemplo.pt', 6);
        $this->shipped('GIL@exemplo.pt', 4);

        $this->assertSame($this->ids([$careStart, $careMiddle, $careEnd, $other, $first]), $this->dueIds(CareTipsAutomation::KEY));

        // Opiniao: entre 10 e 14 dias depois do envio.
        $reviewStart = $this->shipped('hugo@exemplo.pt', 10);
        $reviewEnd = $this->shipped('ines@exemplo.pt', 13.9);
        $earlyReview = $this->shipped('joana@exemplo.pt', 9.5);
        $this->shipped('luis@exemplo.pt', 14.5);
        // Uma vez a cada 90 dias: ha 30 dias nao, ha 100 dias sim.
        $this->shipped('marta@exemplo.pt', 12);
        AutomationRun::factory()->create(['automation' => ReviewRequestAutomation::KEY, 'email' => 'marta@exemplo.pt', 'created_at' => now()->subDays(30)]);
        $again = $this->shipped('nuno@exemplo.pt', 12);
        AutomationRun::factory()->create(['automation' => ReviewRequestAutomation::KEY, 'email' => 'nuno@exemplo.pt', 'created_at' => now()->subDays(100)]);
        $reviewFirst = $this->shipped('olga@exemplo.pt', 13);
        $this->shipped('olga@exemplo.pt', 11);

        $this->assertSame($this->ids([$reviewStart, $reviewEnd, $again, $reviewFirst]), $this->dueIds(ReviewRequestAutomation::KEY));

        foreach ([CareTipsAutomation::KEY, ReviewRequestAutomation::KEY] as $key) {
            foreach ($this->automations()->get($key)->due(CarbonImmutable::now()) as $candidate) {
                $this->assertSame('order', $candidate->subjectType);
                $this->assertSame(1, $candidate->step);
                $this->assertSame(EmailFamily::CUSTOMER, $candidate->family);

                if ($candidate->subjectId === $careStart->id) {
                    $this->assertSame('ana@exemplo.pt', $candidate->email);
                }
            }
        }

        // O varrimento agenda uma vez; no dia seguinte, so entram as que
        // chegaram a janela (quem ja teve, com outra encomenda, nao volta).
        $this->assertSame(5, $this->automations()->scanOne(CareTipsAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(4, $this->automations()->scanOne(ReviewRequestAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->scanOne(CareTipsAutomation::KEY, CarbonImmutable::now()));

        $this->travel(1)->days();
        $this->assertSame([$early->id], $this->dueIds(CareTipsAutomation::KEY));
        $this->assertSame([$earlyReview->id], $this->dueIds(ReviewRequestAutomation::KEY));

        $this->assertSame(
            ['care_tips' => 5, 'review_request' => 4],
            OutboundEmail::query()->selectRaw('kind, count(*) as total')->groupBy('kind')->orderBy('kind')->pluck('total', 'kind')->map(fn ($total): int => (int) $total)->all(),
        );
    }

    public function test_only_customer_base_orders(): void
    {
        $base = $this->shipped('cliente@exemplo.pt', 5);
        $reviewBase = $this->shipped('opiniao@exemplo.pt', 12);

        // Recusou ofertas na conta.
        $this->shipped('recusou@exemplo.pt', 5);
        User::query()->where('email', 'recusou@exemplo.pt')->update(['marketing_opt_out_at' => now()->subDay()]);
        // Marcou "nao quero ofertas" no checkout desta encomenda (mesmo sendo
        // cliente da base por outra).
        $old = $this->shipped('caixa@exemplo.pt', 40);
        $this->shipped('caixa@exemplo.pt', 5, user: $old->user()->firstOrFail(), optOut: true);
        $this->shipped('caixa-opiniao@exemplo.pt', 12, optOut: true);
        // Sem checkout (backoffice, link de pagamento).
        Order::factory()->paid()->channel('manual')->create([
            'user_id' => User::factory()->create(['email' => 'balcao@exemplo.pt'])->id,
            'email' => 'balcao@exemplo.pt',
            'status' => 'shipped',
            'shipped_at' => now()->subDays(5),
        ]);
        // Sem conta.
        $this->shipped('sem-conta@exemplo.pt', 5)->update(['user_id' => null]);
        // A equipa.
        $this->shipped('equipa@exemplo.pt', 5, user: User::factory()->admin()->create(['email' => 'equipa@exemplo.pt']));
        // Outros canais.
        $this->shipped('etsy@exemplo.pt', 5, ['sales_channel' => 'etsy']);
        $this->shipped('vinted@exemplo.pt', 12, ['sales_channel' => 'vinted']);
        // Cancelada, reembolsada ou por pagar.
        $this->shipped('cancelada@exemplo.pt', 5, ['status' => 'cancelled']);
        $this->shipped('reembolsada@exemplo.pt', 12, ['status' => 'refunded']);
        $this->shipped('por-pagar@exemplo.pt', 5, ['payment_status' => 'pending', 'paid_at' => null]);
        // O email da encomenda nao e o da conta: o gate nunca a deixaria sair.
        $this->shipped('outro@exemplo.pt', 5, user: User::factory()->create(['email' => 'conta@exemplo.pt']));

        $this->assertSame([$base->id], $this->dueIds(CareTipsAutomation::KEY));
        $this->assertSame([$reviewBase->id], $this->dueIds(ReviewRequestAutomation::KEY));
        $this->assertSame(1, $this->automations()->dueCount(CareTipsAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(1, $this->automations()->dueCount(ReviewRequestAutomation::KEY, CarbonImmutable::now()));
    }

    public function test_review_button_only_with_a_url_and_the_url_is_validated(): void
    {
        $this->assertNull(ReviewRequestAutomation::validateUrl(null));
        $this->assertNull(ReviewRequestAutomation::validateUrl(''));
        $this->assertNull(ReviewRequestAutomation::validateUrl('   '));
        $this->assertSame('https://g.page/r/12studio/review', ReviewRequestAutomation::validateUrl(' https://g.page/r/12studio/review '));

        foreach (['http://g.page/r/12studio', 'javascript:alert(1)', 'https://', 'uma opinião', 'ftp://loja.test/x', 'https://loja.test/'.str_repeat('a', 500)] as $invalid) {
            try {
                ReviewRequestAutomation::validateUrl($invalid);
                $this->fail("Devia recusar {$invalid}");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey('url', $exception->errors());
            }
        }

        $this->assertNull(ReviewRequestAutomation::reviewUrl());

        // Sem link: a linha fixa, e nada de botao.
        $this->shipped('sem-link@exemplo.pt', 12);
        $this->automations()->scanOne(ReviewRequestAutomation::KEY, CarbonImmutable::now());
        $this->deliver();
        $mail = $this->sentMail(ReviewRequestMail::class, 'sem-link@exemplo.pt');
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);
        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('Basta responder a este email.', $part);
            $this->assertStringNotContainsString('Deixar a minha opinião', $part);
        }

        // Com link (lido na hora de sair): o botao, e a linha fixa sai.
        ReviewRequestAutomation::saveUrl('https://g.page/r/12studio/review');
        $this->assertSame(['url' => 'https://g.page/r/12studio/review'], $this->automations()->settings(ReviewRequestAutomation::KEY));
        $this->assertSame('https://g.page/r/12studio/review', ReviewRequestAutomation::reviewUrl());

        $this->shipped('com-link@exemplo.pt', 12);
        $this->automations()->scanOne(ReviewRequestAutomation::KEY, CarbonImmutable::now());
        $this->deliver();
        $mail = $this->sentMail(ReviewRequestMail::class, 'com-link@exemplo.pt');
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);
        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('Deixar a minha opinião', $part);
            $this->assertStringContainsString('https://g.page/r/12studio/review', $part);
            $this->assertStringNotContainsString('Basta responder a este email.', $part);
            // Nunca ha premio por opinar.
            $this->assertStringNotContainsString('€', $part);
            $this->assertStringNotContainsStringIgnoringCase('desconto', $part);
            $this->assertStringNotContainsStringIgnoringCase('código', $part);
        }

        // Um link invalido gravado por outra via nao chega ao email.
        $this->automations()->saveSettings(ReviewRequestAutomation::KEY, ['url' => 'javascript:alert(1)']);
        $this->assertNull(ReviewRequestAutomation::reviewUrl());
        $this->assertStringNotContainsString('javascript:', $this->renderMail($mail)['html']);

        // Apagar o link volta a linha fixa.
        ReviewRequestAutomation::saveUrl('');
        $this->assertSame(['url' => null], $this->automations()->settings(ReviewRequestAutomation::KEY));
    }

    /**
     * O que muda entre o agendamento e a saida.
     *
     * @return array<string, array{0: Closure(Order): void, 1: string}>
     */
    public static function reasonsToSkip(): array
    {
        return [
            'refunded' => [fn (Order $order) => $order->update(['status' => 'refunded', 'payment_status' => 'refunded']), GateDecision::REASON_NO_LONGER_APPLIES],
            'cancelled' => [fn (Order $order) => $order->update(['status' => 'cancelled']), GateDecision::REASON_NO_LONGER_APPLIES],
            'no longer paid' => [fn (Order $order) => $order->update(['payment_status' => 'pending']), GateDecision::REASON_NO_LONGER_APPLIES],
            'deleted' => [fn (Order $order) => $order->delete(), GateDecision::REASON_NO_LONGER_APPLIES],
            'turned off' => [fn (Order $order) => app(Automations::class)->disable(CareTipsAutomation::KEY, null), GateDecision::REASON_AUTOMATION_OFF],
        ];
    }

    /**
     * @param  Closure(Order): void  $change
     */
    #[DataProvider('reasonsToSkip')]
    public function test_refunded_after_scheduling_skips(Closure $change, string $reason): void
    {
        // Clientes da base tambem por uma compra antiga: senao, o gate
        // salta primeiro (`no_customer_base`).
        $this->shipped('cuidados@exemplo.pt', 60);
        $this->shipped('opiniao@exemplo.pt', 60);
        $care = $this->shipped('cuidados@exemplo.pt', 5);
        $review = $this->shipped('opiniao@exemplo.pt', 12);
        $this->automations()->scan(CarbonImmutable::now());
        $this->assertSame(2, OutboundEmail::query()->where('status', OutboundEmail::STATUS_QUEUED)->count());

        foreach (AutomationRun::query()->get() as $run) {
            $this->assertTrue($this->automations()->get($run->automation)->stillApplies($run));
        }

        $this->travel(5)->minutes();
        $change($care);
        if ($reason === GateDecision::REASON_AUTOMATION_OFF) {
            $this->automations()->disable(ReviewRequestAutomation::KEY, null);
        } else {
            $change($review);
        }
        $this->deliver();

        foreach (OutboundEmail::query()->get() as $row) {
            $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
            $this->assertSame($reason, $row->skip_reason);
        }
        Mail::assertNothingOutgoing();
    }

    public function test_both_carry_the_opt_out(): void
    {
        $care = $this->shipped('Cuidados@Exemplo.pt', 5);
        $review = $this->shipped('opiniao@exemplo.pt', 12, user: User::factory()->create(['email' => 'opiniao@exemplo.pt', 'name' => 'opiniao']));
        $this->automations()->scan(CarbonImmutable::now());
        $this->deliver();

        $careMail = $this->sentMail(CareTipsMail::class, 'cuidados@exemplo.pt');
        $this->assertTrue($careMail->order->is($care));
        $careMail->assertHasSubject('Como cuidar da tua peça da 12studio');

        $reviewMail = $this->sentMail(ReviewRequestMail::class, 'opiniao@exemplo.pt');
        $this->assertTrue($reviewMail->order->is($review));
        $reviewMail->assertHasSubject("O que achaste da encomenda {$review->order_number}?");

        ['html' => $html, 'text' => $text] = $this->renderMail($careMail);
        foreach ([$html, $text] as $part) {
            // O nome e o da conta (`givenName`), nao o da encomenda.
            $this->assertStringContainsString('Olá Ana Silva, a encomenda', $part);
            $this->assertStringContainsString($care->order_number, $part);
            $this->assertStringContainsString('Longe do sol direto', $part);
            $this->assertStringContainsString('Qualquer dúvida, responde a este email.', $part);
            $this->assertStringNotContainsString('Nome Da Encomenda', $part);
        }

        ['html' => $html, 'text' => $text] = $this->renderMail($reviewMail);
        foreach ([$html, $text] as $part) {
            // Sem nome verdadeiro (so o que vem antes do @): o recurso.
            $this->assertStringContainsString('Olá cliente, já passaram uns dias', $part);
            $this->assertStringContainsString('Gostávamos muito de saber o que achaste', $part);
        }

        foreach ([[$careMail, 'care_tips'], [$reviewMail, 'review_request']] as [$mail, $kind]) {
            ['html' => $html, 'text' => $text] = $this->renderMail($mail);
            foreach ([$html, $text] as $part) {
                $this->assertStringContainsString('/ofertas/sair/', $part);
                $this->assertStringNotContainsString('newsletter/sair', $part);
            }

            $headers = $mail->headers()->text;
            $this->assertSame(EmailFamily::CUSTOMER, $headers[EmailFamily::HEADER]);
            $this->assertSame($kind, $headers[EmailFamily::KIND_HEADER]);
            $this->assertStringContainsString('/ofertas/sair/', $headers['List-Unsubscribe']);
            $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
        }

        $this->assertSame(2, OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->count());
    }

    public function test_preview_with_sample_data(): void
    {
        foreach (['care_tips' => CareTipsAutomation::KEY, 'review_request' => ReviewRequestAutomation::KEY] as $template => $key) {
            $definition = TemplateCatalog::get($template);
            $this->assertSame(EmailFamily::CUSTOMER, $definition->family);
            $this->assertSame(['nome', 'encomenda', 'marca'], array_keys($definition->variables));
            $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
            $this->assertSame(['default' => 'Normal'], TemplatePreview::variants($template));
            $this->assertSame([$template], $this->automations()->get($key)->templateKeys());
        }

        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'care_tips']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Como cuidar da tua peça da 12studio'))
            ->getContent();
        $this->assertStringContainsString('Olá Ana Silva', $html);
        $this->assertStringNotContainsString('ofertas/sair', $html);

        ReviewRequestAutomation::saveUrl('https://g.page/r/12studio/review');
        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'review_request']))
            ->assertOk()
            ->assertHeader('X-Template-Subject', rawurlencode('O que achaste da encomenda 2026-0042?'))
            ->getContent();
        $this->assertStringContainsString('Deixar a minha opinião', $html);
        // Links inertes: so a loja.
        $this->assertStringNotContainsString('g.page', $html);
        $this->assertDatabaseCount('orders', 0);

        // "Ver como" um cliente com uma encomenda paga: os dados dele.
        $order = $this->shipped('real@exemplo.pt', 5);
        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'care_tips', 'contacto' => ContactKey::encode('real@exemplo.pt')]))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '0')
            ->getContent();
        $this->assertStringContainsString($order->order_number, $html);
    }

    public function test_preview_shows_the_review_button_without_an_external_link(): void
    {
        // O envio real leva o link das avaliacoes verificadas; a pre-visualizacao
        // mostra esse botao (inerte), e nao a linha de recurso de responder.
        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'review_request']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Deixar a minha opinião', $html);
        $this->assertStringNotContainsString('Basta responder a este email.', $html);
    }

    /**
     * @template TMail of Mailable
     *
     * @param  class-string<TMail>  $class
     * @return TMail
     */
    private function sentMail(string $class, string $to): Mailable
    {
        $found = null;

        Mail::assertSent($class, function (Mailable $mail) use ($to, &$found): bool {
            if ($mail->hasTo($to)) {
                $found = $mail;
            }

            return true;
        });

        $this->assertInstanceOf($class, $found);

        return $found;
    }
}
