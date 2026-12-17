<?php

namespace Tests\Feature\Automations;

use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\OrderCancelledAutomation;
use App\Automations\OrderInProductionAutomation;
use App\Automations\OrderRefundedAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Etsy\EtsyOrderImporter;
use App\Events\OrderItemProductionChanged;
use App\Events\OrderStatusChanged;
use App\Jobs\SyncEtsyListing;
use App\Mail\OrderCancelledMail;
use App\Mail\OrderInProductionMail;
use App\Mail\OrderRefundedMail;
use App\Mail\OrderShippedMail;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\Feature\Etsy\FakesEtsy;
use Tests\TestCase;

/**
 * Os eventos da encomenda, despachados depois do commit: o "enviada" (o
 * email de sempre, agora por um listener) e as automacoes transacionais de
 * em producao, cancelada e reembolsada. So encomendas da loja (`website` ou
 * `manual`) com email; nunca as da Etsy, Vinted ou Instagram.
 */
class OrderEventsTest extends TestCase
{
    use ComparesMailFixtures;
    use FakesEtsy;
    use RefreshDatabase;

    private const KEYS = [
        OrderInProductionAutomation::KEY,
        OrderCancelledAutomation::KEY,
        OrderRefundedAutomation::KEY,
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Lisboa = UTC em novembro; dentro das horas de envio.
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00'));
        $this->fixMailEnvironment();
        Mail::fake();

        foreach (self::KEYS as $key) {
            $this->automations()->enable($key, null);
        }
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function orders(): OrderService
    {
        return app(OrderService::class);
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    /**
     * Uma encomenda paga, com email (por normalizar).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function paidOrder(string $channel = 'website', array $attributes = []): Order
    {
        return Order::factory()->paid()->channel($channel)->create([
            'email' => 'Ana@Exemplo.pt ',
            'customer_name' => 'Ana Silva',
            'total_cents' => 4250,
            ...$attributes,
        ]);
    }

    private function printedItem(Order $order): OrderItem
    {
        return OrderItem::factory()->madeToOrder()->create(['order_id' => $order->id]);
    }

    /** @return list<AutomationRun> */
    private function runs(string $key): array
    {
        return AutomationRun::query()->where('automation', $key)->orderBy('id')->get()->all();
    }

    public function test_events_fire_after_commit_and_not_on_rollback(): void
    {
        /** @var list<string> $seen */
        $seen = [];
        Event::listen(OrderStatusChanged::class, function (OrderStatusChanged $event) use (&$seen): void {
            $seen[] = "order #{$event->order->id}: {$event->from} -> {$event->to}";
        });
        Event::listen(OrderItemProductionChanged::class, function (OrderItemProductionChanged $event) use (&$seen): void {
            $seen[] = "item #{$event->item->id}: {$event->from} -> {$event->to}";
        });

        $order = $this->paidOrder();
        $item = $this->printedItem($order);

        DB::transaction(function () use ($order, $item, &$seen): void {
            $this->orders()->transitionOrder($order, 'in_production');
            $this->orders()->setItemProductionStatus($item, 'printing');

            // Dentro da transacao de quem chama, ainda nada.
            $this->assertSame([], $seen);
        });

        $this->assertSame([
            "order #{$order->id}: paid -> in_production",
            "item #{$item->id}: awaiting_production -> printing",
        ], $seen);
        $this->assertCount(1, $this->runs(OrderInProductionAutomation::KEY));

        // Uma transicao que nao muda nada nao e um evento.
        $this->orders()->transitionOrder($order->refresh(), 'in_production');
        $this->orders()->setItemProductionStatus($item->refresh(), 'printing');
        $this->assertCount(2, $seen);

        // Desfeita a transacao de fora: nem evento, nem email, nem corrida.
        $other = $this->paidOrder();

        try {
            DB::transaction(function () use ($other): void {
                $this->orders()->transitionOrder($other, 'shipped');
                $this->orders()->transitionOrder($other, 'cancelled');

                throw new RuntimeException('Desfaz.');
            });
        } catch (RuntimeException) {
            // De proposito.
        }

        $this->assertCount(2, $seen);
        $this->assertSame('paid', $other->refresh()->status);
        Mail::assertNotQueued(OrderShippedMail::class);
        $this->assertSame([], $this->runs(OrderCancelledAutomation::KEY));
    }

    public function test_reopening_production_dispatches_the_status_event(): void
    {
        $order = $this->paidOrder();
        $item = $this->printedItem($order);
        $this->orders()->transitionOrder($order, 'in_production');
        $this->orders()->setItemProductionStatus($item, 'ready');
        $this->assertSame('ready_to_ship', $order->refresh()->status);

        /** @var list<string> $seen */
        $seen = [];
        Event::listen(OrderStatusChanged::class, function (OrderStatusChanged $event) use (&$seen): void {
            $seen[] = "order #{$event->order->id}: {$event->from} -> {$event->to}";
        });

        // Desfeito por fora: nem estado nem evento.
        try {
            DB::transaction(function () use ($item, &$seen): void {
                $this->orders()->setItemProductionStatus($item->refresh(), 'printing');
                $this->assertSame([], $seen);

                throw new RuntimeException('Desfaz.');
            });
        } catch (RuntimeException) {
            // De proposito.
        }

        $this->assertSame([], $seen);
        $this->assertSame('ready_to_ship', $order->refresh()->status);

        // Um item volta a producao: a encomenda tambem, e o evento sai.
        $this->orders()->setItemProductionStatus($item->refresh(), 'printing');
        $this->assertSame('in_production', $order->refresh()->status);
        $this->assertSame(["order #{$order->id}: ready_to_ship -> in_production"], $seen);

        // Outro recuo, com a encomenda ja em producao: nada muda, nada sai.
        $this->orders()->setItemProductionStatus($item->refresh(), 'awaiting_production');
        $this->assertCount(1, $seen);
    }

    public function test_shipped_mail_still_goes_through_the_listener(): void
    {
        $order = $this->paidOrder();
        $this->orders()->transitionOrder($order, 'shipped', null, 'Entregue nos CTT.');

        // Um so email (o envio em linha saiu), o de hoje: na fila, nao na
        // caixa de saida das automacoes.
        Mail::assertQueued(OrderShippedMail::class, 1);
        Mail::assertQueued(OrderShippedMail::class, fn (OrderShippedMail $mail): bool => $mail->hasTo('Ana@Exemplo.pt ') && $mail->order->is($order));
        $this->assertSame(0, OutboundEmail::query()->count());

        // Sem email, nada (a venda em maos); a encomenda segue na mesma.
        $inHand = $this->paidOrder('manual', ['email' => null]);
        $this->orders()->transitionOrder($inHand, 'shipped');
        $this->assertSame('shipped', $inHand->refresh()->status);
        Mail::assertQueued(OrderShippedMail::class, 1);

        // Um listener que falha nao para a encomenda: vai ao relatorio, sem o
        // email.
        Exceptions::fake();
        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP recusou ana@exemplo.pt'));

        $failing = $this->paidOrder();
        $this->orders()->transitionOrder($failing, 'shipped');

        $this->assertSame('shipped', $failing->refresh()->status);
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), "#{$failing->id}")
            && str_contains($exception->getMessage(), 'RuntimeException')
            && ! str_contains($exception->getMessage(), 'exemplo.pt'));
    }

    public function test_in_production_once_per_order_and_only_when_paid(): void
    {
        $order = $this->paidOrder();
        $first = $this->printedItem($order);
        $second = $this->printedItem($order);
        $this->orders()->transitionOrder($order, 'in_production');

        // A espera ainda nao e "a ser feita".
        $this->assertSame([], $this->runs(OrderInProductionAutomation::KEY));

        $this->orders()->setItemProductionStatus($first->refresh(), 'printing');
        $this->orders()->setItemProductionStatus($second, 'printing');
        $this->orders()->setItemProductionStatus($first->refresh(), 'awaiting_production');
        $this->orders()->setItemProductionStatus($first->refresh(), 'printing');

        $runs = $this->runs(OrderInProductionAutomation::KEY);
        $this->assertCount(1, $runs);
        $this->assertSame('order', $runs[0]->subject_type);
        $this->assertSame($order->id, $runs[0]->subject_id);
        $this->assertSame(1, $runs[0]->step);
        $this->assertSame('ana@exemplo.pt', $runs[0]->email);
        $this->assertSame(EmailFamily::TRANSACTIONAL, $runs[0]->family);

        $row = OutboundEmail::query()->sole();
        $this->assertSame('order_in_production', $row->kind);
        $this->assertSame(EmailFamily::TRANSACTIONAL, $row->family);
        $this->assertSame(now()->toDateTimeString(), $row->next_attempt_at?->toDateTimeString());

        // Por pagar (avancada a mao), nao.
        $unpaid = Order::factory()->channel('website')->create(['email' => 'rui@exemplo.pt', 'status' => 'in_production']);
        $this->orders()->setItemProductionStatus($this->printedItem($unpaid), 'printing');
        $this->assertCount(1, $this->runs(OrderInProductionAutomation::KEY));

        $this->deliver();

        $sent = null;
        Mail::assertSent(OrderInProductionMail::class, function (OrderInProductionMail $mail) use (&$sent): bool {
            $sent = $mail;

            return $mail->hasTo('ana@exemplo.pt');
        });
        Mail::assertSent(OrderInProductionMail::class, 1);
        $this->assertInstanceOf(OrderInProductionMail::class, $sent);
        $sent->assertHasSubject("A encomenda {$order->order_number} já está a ser feita");

        ['html' => $html, 'text' => $text] = $this->renderMail($sent);

        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('Olá Ana Silva, começámos a fazer a encomenda', $part);
            $this->assertStringContainsString('Avisamos-te quando seguir.', $part);
            $this->assertStringNotContainsString('ofertas/sair', $part);
            $this->assertStringNotContainsString('newsletter', $part);
        }

        $this->assertSame(EmailFamily::TRANSACTIONAL, $sent->familyHeaders()[EmailFamily::HEADER]);
        $this->assertSame('order_in_production', $sent->familyHeaders()[EmailFamily::KIND_HEADER]);

        // Cancelada entre o agendamento e a saida: salta.
        $later = $this->paidOrder();
        $this->orders()->setItemProductionStatus($this->printedItem($later), 'printing');
        $this->orders()->transitionOrder($later->refresh(), 'cancelled');
        $this->deliver();

        $skipped = OutboundEmail::query()->where('kind', 'order_in_production')->where('status', OutboundEmail::STATUS_SKIPPED)->sole();
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $skipped->skip_reason);
        Mail::assertSent(OrderInProductionMail::class, 1);
    }

    public function test_in_production_also_when_a_later_stage_comes_first(): void
    {
        // Sem passar pela impressora (o quadro deixa saltar colunas).
        $skipped = $this->paidOrder();
        $this->orders()->setItemProductionStatus($this->printedItem($skipped), 'quality_check');

        $straight = $this->paidOrder();
        $this->orders()->setItemProductionStatus($this->printedItem($straight), 'ready');

        $this->assertSame([$skipped->id, $straight->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs(OrderInProductionAutomation::KEY)));

        // Feito antes de estar paga: so um avanco depois de paga conta, e
        // um recuo (o controlo de qualidade chumbou) nao e "comecamos".
        $late = Order::factory()->channel('website')->create(['email' => 'rui@exemplo.pt', 'status' => 'in_production']);
        $item = $this->printedItem($late);
        $this->orders()->setItemProductionStatus($item, 'quality_check');
        $late->update(['payment_status' => 'paid', 'paid_at' => now()]);
        $this->orders()->setItemProductionStatus($item->refresh(), 'printing');
        $this->assertCount(2, $this->runs(OrderInProductionAutomation::KEY));

        $this->orders()->setItemProductionStatus($item->refresh(), 'quality_check');
        $this->assertSame($late->id, $this->runs(OrderInProductionAutomation::KEY)[2]->subject_id);

        // Uma so vez por encomenda, venham os avancos que vierem.
        $this->orders()->setItemProductionStatus($item->refresh(), 'printing');
        $this->orders()->setItemProductionStatus($item->refresh(), 'quality_check');
        $this->assertCount(3, $this->runs(OrderInProductionAutomation::KEY));
    }

    public function test_cancelled_and_refunded_only_for_website_and_manual_with_email(): void
    {
        $website = $this->paidOrder('website');
        $manual = $this->paidOrder('manual', ['email' => 'rui@exemplo.pt']);
        $this->orders()->transitionOrder($website, 'cancelled', null, 'O cliente desistiu.');
        $this->orders()->setPaymentStatus($manual, 'refunded', null, 'Devolvido.');

        foreach (['vinted', 'instagram', 'etsy'] as $channel) {
            $this->orders()->transitionOrder($this->paidOrder($channel), 'cancelled');
            $this->orders()->setPaymentStatus($this->paidOrder($channel), 'refunded');
        }

        $this->orders()->transitionOrder($this->paidOrder('website', ['email' => null]), 'cancelled');
        $this->orders()->setPaymentStatus($this->paidOrder('manual', ['email' => null]), 'refunded');

        $cancelled = $this->runs(OrderCancelledAutomation::KEY);
        $refunded = $this->runs(OrderRefundedAutomation::KEY);
        $this->assertSame([$website->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $cancelled));
        $this->assertSame([$manual->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $refunded));
        $this->assertSame('ana@exemplo.pt', $cancelled[0]->email);
        $this->assertSame(EmailFamily::TRANSACTIONAL, $cancelled[0]->family);
        $this->assertSame(EmailFamily::TRANSACTIONAL, $refunded[0]->family);
        $this->assertSame([], $this->runs(OrderInProductionAutomation::KEY));

        $this->deliver();

        Mail::assertSent(OrderCancelledMail::class, 1);
        Mail::assertSent(OrderRefundedMail::class, 1);

        $cancelledMail = null;
        Mail::assertSent(OrderCancelledMail::class, function (OrderCancelledMail $mail) use (&$cancelledMail): bool {
            $cancelledMail = $mail;

            return $mail->hasTo('ana@exemplo.pt');
        });
        $this->assertInstanceOf(OrderCancelledMail::class, $cancelledMail);
        $cancelledMail->assertHasSubject("A encomenda {$website->order_number} foi cancelada");
        ['text' => $text] = $this->renderMail($cancelledMail);
        $this->assertStringContainsString('Se não pediste o cancelamento ou tens alguma dúvida, responde a este email.', $text);

        $refundedMail = null;
        Mail::assertSent(OrderRefundedMail::class, function (OrderRefundedMail $mail) use (&$refundedMail): bool {
            $refundedMail = $mail;

            return $mail->hasTo('rui@exemplo.pt');
        });
        $this->assertInstanceOf(OrderRefundedMail::class, $refundedMail);
        $refundedMail->assertHasSubject("Reembolso da encomenda {$manual->order_number}");
        ['html' => $html, 'text' => $text] = $this->renderMail($refundedMail);

        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('(42,50 €)', $part);
            $this->assertStringContainsString('pode demorar uns dias a aparecer na tua conta', $part);
            $this->assertStringNotContainsString('ofertas/sair', $part);
        }

        $this->assertSame(['order_cancelled', 'order_refunded'], OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->orderBy('kind')->pluck('kind')->all());
    }

    public function test_a_cancelled_order_refunded_afterwards_tells_the_customer_about_the_money(): void
    {
        // Cancelada a pedido do cliente, e o reembolso feito depois no Stripe.
        $order = $this->paidOrder('website');
        $this->orders()->transitionOrder($order, 'cancelled', null, 'O cliente desistiu.');

        $this->orders()->setPaymentStatus($order->refresh(), 'refunded', null, 'Reembolso no Stripe: 42,50 €.');

        $this->assertSame('refunded', $order->refresh()->status);
        $this->assertSame('refunded', $order->payment_status);
        $this->assertNotNull($order->cancelled_at);
        $this->assertSame([$order->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs(OrderRefundedAutomation::KEY)));
    }

    public function test_a_refunded_order_still_never_moves_again(): void
    {
        $order = $this->paidOrder('website');
        $this->orders()->setPaymentStatus($order, 'refunded');

        $this->expectException(RuntimeException::class);
        $this->orders()->transitionOrder($order->refresh(), 'cancelled');
    }

    public function test_disabled_automations_do_nothing(): void
    {
        foreach (self::KEYS as $key) {
            $this->automations()->disable($key, null);
        }

        $order = $this->paidOrder();
        $this->orders()->setItemProductionStatus($this->printedItem($order), 'printing');
        $this->orders()->transitionOrder($order->refresh(), 'cancelled');
        $this->orders()->setPaymentStatus($this->paidOrder(), 'refunded');
        $this->deliver();

        $this->assertSame(0, AutomationRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        Mail::assertNothingOutgoing();
    }

    public function test_etsy_import_never_triggers(): void
    {
        Storage::fake('public');
        Queue::fake([SyncEtsyListing::class]);
        $this->configureEtsy();
        $this->connectEtsy(['orders_since' => now()->subHour()]);
        $this->fakeEtsyShopConfig();
        $this->etsyPushedProduct('active');

        $this->fakeEtsyReceipts([$this->etsyReceipt()]);
        app(EtsyOrderImporter::class)->run();
        $this->fakeEtsyReceipts([$this->etsyReceipt(['status' => 'canceled', 'update_timestamp' => now()->addMinute()->timestamp])]);
        app(EtsyOrderImporter::class)->run();

        $this->assertSame('cancelled', Order::query()->where('sales_channel', 'etsy')->sole()->status);

        // Mesmo com um email gravado, a Etsy nunca: quem fala com o
        // comprador e ela.
        $withEmail = $this->paidOrder('etsy');
        $item = $this->printedItem($withEmail);
        $this->orders()->setItemProductionStatus($item, 'printing');
        $this->orders()->setPaymentStatus($withEmail, 'refunded');
        $this->deliver();

        $this->assertSame(0, AutomationRun::query()->count());
        $this->assertSame(0, OutboundEmail::query()->count());
        Mail::assertNothingSent();
    }

    public function test_templates_and_preview(): void
    {
        $admin = User::factory()->admin()->create();
        $expected = [
            'order_in_production' => 'A encomenda 2026-0042 já está a ser feita',
            'order_cancelled' => 'A encomenda 2026-0042 foi cancelada',
            'order_refunded' => 'Reembolso da encomenda 2026-0042',
        ];

        foreach ($expected as $key => $subject) {
            $definition = TemplateCatalog::get($key);
            $this->assertSame(EmailFamily::TRANSACTIONAL, $definition->family);
            $this->assertSame(['nome', 'encomenda', 'total', 'marca'], array_keys($definition->variables));
            $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
            $this->assertSame(['default' => 'Normal'], TemplatePreview::variants($key));
            $this->assertSame([$key], $this->automations()->get($key)->templateKeys());

            $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => $key]))
                ->assertOk()
                ->assertHeader('X-Template-Sample', '1')
                ->assertHeader('X-Template-Subject', rawurlencode($subject))
                ->getContent();

            $this->assertStringContainsString('Olá Ana Silva', $html);
        }

        $this->assertDatabaseCount('orders', 0);
    }
}
