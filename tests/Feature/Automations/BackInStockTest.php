<?php

namespace Tests\Feature\Automations;

use App\Alerts\StockAlerts;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\BackInStockAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Etsy\EtsyHooks;
use App\Events\VariantRestocked;
use App\Mail\BackInStockMail;
use App\Models\AutomationRun;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\StockAlert;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Variant;
use App\Services\OrderService;
use App\Services\StockService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * "Avisa-me quando voltar": quando o disponivel de uma variante passa de 0
 * para mais de 0, cada aviso por avisar da um email (familia `request`), uma
 * so vez. Se a variante voltar a esgotar antes de o email sair, salta.
 */
class BackInStockTest extends TestCase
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

        $this->automations()->enable(BackInStockAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function stock(): StockService
    {
        return app(StockService::class);
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    private int $products = 0;

    /** Uma variante esgotada de um produto de stock, sem encomenda (o primeiro e o vaso). */
    private function soldOut(int $reserved = 0): Variant
    {
        $slug = ++$this->products === 1 ? 'vaso-geometrico' : "vaso-{$this->products}";
        $product = Product::factory()->create(['name' => 'Vaso Geométrico', 'slug' => $slug]);

        return Variant::factory()->for($product)->create([
            'stock' => $reserved,
            'reserved_stock' => $reserved,
            'size_label' => 'Grande',
            'color_id' => null,
            'material_id' => null,
        ]);
    }

    private function alert(Variant $variant, string $email, array $attributes = []): StockAlert
    {
        return StockAlert::query()->create(['variant_id' => $variant->id, 'email' => $email, ...$attributes]);
    }

    /** @return list<AutomationRun> */
    private function runs(): array
    {
        return AutomationRun::query()->where('automation', BackInStockAutomation::KEY)->orderBy('id')->get()->all();
    }

    public function test_restock_from_zero_schedules_one_email_per_alert(): void
    {
        $variant = $this->soldOut();
        $ana = $this->alert($variant, 'ana@exemplo.pt');
        $rui = $this->alert($variant, 'rui@exemplo.pt');
        $old = $this->alert($variant, 'old@exemplo.pt', ['notified_at' => now()->subDays(3)]);
        $other = $this->alert($this->soldOut(), 'ana@exemplo.pt');

        // Desfeita a transacao de quem chama: nada.
        try {
            DB::transaction(function () use ($variant): void {
                $this->stock()->increment($variant, 2, 'restock');

                throw new RuntimeException('Desfaz.');
            });
        } catch (RuntimeException) {
            // De proposito.
        }

        $this->assertSame([], $this->runs());

        // Dentro de uma transacao, so depois do commit.
        DB::transaction(function () use ($variant): void {
            $this->stock()->increment($variant->refresh(), 3, 'restock');

            $this->assertSame([], $this->runs());
        });

        $runs = $this->runs();
        $this->assertSame([$ana->id, $rui->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $runs));
        $this->assertSame('stock_alert', $runs[0]->subject_type);
        $this->assertSame(1, $runs[0]->step);
        $this->assertSame(EmailFamily::REQUEST, $runs[0]->family);
        $this->assertNotNull($ana->refresh()->notified_at);
        $this->assertNotNull($rui->refresh()->notified_at);
        $this->assertNull($other->refresh()->notified_at);
        $this->assertSame(now()->subDays(3)->toDateTimeString(), $old->refresh()->notified_at?->toDateTimeString());

        $rows = OutboundEmail::query()->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame(['back_in_stock'], $rows->pluck('kind')->unique()->values()->all());
        $this->assertSame([EmailFamily::REQUEST], $rows->pluck('family')->unique()->values()->all());

        $this->deliver();

        Mail::assertSent(BackInStockMail::class, 2);
        $sent = null;
        Mail::assertSent(BackInStockMail::class, function (BackInStockMail $mail) use (&$sent): bool {
            if ($mail->hasTo('ana@exemplo.pt')) {
                $sent = $mail;
            }

            return true;
        });
        $this->assertInstanceOf(BackInStockMail::class, $sent);
        $sent->assertHasSubject('Voltou: Vaso Geométrico (Grande)');
        $this->assertSame('https://loja.test/produtos/vaso-geometrico', $sent->productUrl);

        ['html' => $html, 'text' => $text] = $this->renderMail($sent);

        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('já está disponível na 12studio', $part);
            $this->assertStringContainsString('Ver a peça', $part);
            $this->assertStringContainsString('https://loja.test/produtos/vaso-geometrico', $part);
            $this->assertStringContainsString('Recebes este email porque pediste o aviso. Não voltamos a escrever sobre esta peça.', $part);
            $this->assertStringNotContainsString('ofertas/sair', $part);
            $this->assertStringNotContainsString('newsletter', $part);
        }

        $headers = $sent->headers()->text;
        $this->assertSame(EmailFamily::REQUEST, $headers[EmailFamily::HEADER]);
        $this->assertSame('back_in_stock', $headers[EmailFamily::KIND_HEADER]);
        $this->assertArrayNotHasKey('List-Unsubscribe', $headers);

        // Esgota e volta: os avisos ja servidos nao repetem; um novo sim.
        $this->stock()->decrement($variant->refresh(), 3, 'sale');
        $new = $this->alert($variant, 'bia@exemplo.pt');
        $this->stock()->increment($variant->refresh(), 1, 'restock');

        $this->assertSame([$ana->id, $rui->id, $new->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
    }

    public function test_restock_while_still_in_stock_does_nothing(): void
    {
        $variant = $this->soldOut();
        $alert = $this->alert($variant, 'ana@exemplo.pt');
        $variant->update(['stock' => 2]);

        $seen = 0;
        Event::listen(VariantRestocked::class, function () use (&$seen): void {
            $seen++;
        });

        $this->stock()->increment($variant->refresh(), 3, 'restock');
        $this->stock()->setAbsolute($variant->refresh(), 9);

        $this->assertSame(0, $seen);
        $this->assertSame([], $this->runs());
        $this->assertNull($alert->refresh()->notified_at);

        // O disponivel e o stock menos o reservado: 2 de 2 reservados e 0.
        $reserved = $this->soldOut(2);
        $this->alert($reserved, 'rui@exemplo.pt');
        $this->stock()->increment($reserved, 1, 'restock');

        $this->assertSame(1, $seen);
        $this->assertCount(1, $this->runs());
    }

    public function test_sold_out_again_before_leaving_skips(): void
    {
        $variant = $this->soldOut();
        $this->alert($variant, 'ana@exemplo.pt');
        $this->stock()->increment($variant, 1, 'restock');
        $this->stock()->decrement($variant->refresh(), 1, 'sale');

        $hidden = $this->soldOut();
        $this->alert($hidden, 'rui@exemplo.pt');
        $this->stock()->increment($hidden, 1, 'restock');
        $hidden->update(['active' => false]);

        $this->deliver();

        Mail::assertNothingSent();
        $skipped = OutboundEmail::query()->where('status', OutboundEmail::STATUS_SKIPPED)->pluck('skip_reason')->all();
        $this->assertSame([GateDecision::REASON_NO_LONGER_APPLIES, GateDecision::REASON_NO_LONGER_APPLIES], $skipped);
    }

    public function test_a_restock_while_off_is_caught_up_when_turned_on(): void
    {
        $this->automations()->disable(BackInStockAutomation::KEY, null);

        $variant = $this->soldOut();
        $alert = $this->alert($variant, 'ana@exemplo.pt');
        $this->stock()->increment($variant, 1, 'restock');

        // Ainda esgotada, ou fora da montra: nao conta.
        $this->alert($this->soldOut(), 'rui@exemplo.pt');
        $hidden = $this->soldOut();
        $this->alert($hidden, 'bia@exemplo.pt');
        $hidden->update(['stock' => 2]);
        $hidden->product->update(['status' => 'archived']);

        $this->assertSame([], $this->runs());
        $this->assertNull($alert->refresh()->notified_at);

        // Desligada, o varrimento nao agenda; o "se ligares agora" ja conta.
        $this->assertSame([], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(1, $this->automations()->dueCount(BackInStockAutomation::KEY, CarbonImmutable::now()));

        $this->automations()->enable(BackInStockAutomation::KEY, null);

        $this->assertSame(1, $this->automations()->dueCount(BackInStockAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame([BackInStockAutomation::KEY => 1], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame([BackInStockAutomation::KEY => 0], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->dueCount(BackInStockAutomation::KEY, CarbonImmutable::now()));

        $this->assertSame([$alert->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
        $this->assertNotNull($alert->refresh()->notified_at);

        $this->deliver();

        Mail::assertSent(BackInStockMail::class, 1);
        Mail::assertSent(BackInStockMail::class, fn (BackInStockMail $mail): bool => $mail->hasTo('ana@exemplo.pt'));

        // Ligada, o listener continua a ser o caminho normal.
        $this->stock()->decrement($variant->refresh(), 1, 'sale');
        $new = $this->alert($variant, 'gil@exemplo.pt');
        $this->stock()->increment($variant->refresh(), 1, 'restock');

        $this->assertSame([$alert->id, $new->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
        $this->assertSame(0, $this->automations()->dueCount(BackInStockAutomation::KEY, CarbonImmutable::now()));
    }

    public function test_each_scan_takes_at_most_the_limit_oldest_first(): void
    {
        $limited = new class extends BackInStockAutomation
        {
            public const SCAN_LIMIT = 2;
        };
        $this->automations()->register($limited);

        $this->automations()->disable(BackInStockAutomation::KEY, null);
        // Os mais antigos, fora da montra ou sem preco, nem entram na conta:
        // nao gastam o limite.
        $hidden = $this->soldOut();
        $this->alert($hidden, 'gil@exemplo.pt');
        $hidden->product->update(['status' => 'archived']);
        $free = $this->soldOut();
        $this->alert($free, 'eva@exemplo.pt');
        $hidden->update(['stock' => 3]);
        $free->update(['stock' => 3, 'price_cents' => 0]);

        $variant = $this->soldOut();
        $alerts = [];
        foreach (['ana', 'rui', 'bia'] as $name) {
            $alerts[] = $this->alert($variant, "{$name}@exemplo.pt");
        }

        $this->stock()->increment($variant, 5, 'restock');
        $this->automations()->enable(BackInStockAutomation::KEY, null);

        // O "se ligares agora" tambem fica no limite.
        $this->assertSame(2, $this->automations()->dueCount(BackInStockAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame([BackInStockAutomation::KEY => 2], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame([$alerts[0]->id, $alerts[1]->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));

        // O resto fica para o varrimento seguinte.
        $this->assertSame([BackInStockAutomation::KEY => 1], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame([BackInStockAutomation::KEY => 0], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(array_map(fn (StockAlert $alert): int => $alert->id, $alerts), array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
    }

    public function test_the_restock_schedules_at_most_the_limit_and_the_scan_takes_the_rest(): void
    {
        $limited = new class extends BackInStockAutomation
        {
            public const SCAN_LIMIT = 2;
        };
        $this->automations()->register($limited);

        $variant = $this->soldOut();
        $alerts = [];
        foreach (['ana', 'rui', 'bia'] as $name) {
            $alerts[] = $this->alert($variant, "{$name}@exemplo.pt");
        }

        // O pedido da reposicao so agenda os mais antigos, ate ao limite.
        $this->stock()->increment($variant, 5, 'restock');

        $this->assertSame([$alerts[0]->id, $alerts[1]->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
        $this->assertNull($alerts[2]->refresh()->notified_at);

        // O resto fica para o varrimento.
        $this->assertSame([BackInStockAutomation::KEY => 1], $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(array_map(fn (StockAlert $alert): int => $alert->id, $alerts), array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
    }

    public function test_the_listener_and_the_scan_never_send_twice(): void
    {
        $this->automations()->disable(BackInStockAutomation::KEY, null);

        $variant = $this->soldOut();
        $alert = $this->alert($variant, 'ana@exemplo.pt');
        $this->stock()->increment($variant, 1, 'restock');
        $this->automations()->enable(BackInStockAutomation::KEY, null);

        // O varrimento leu o aviso; antes de o agendar, a reposicao seguinte
        // (pelo listener) agenda-o primeiro.
        $automation = $this->automations()->get(BackInStockAutomation::KEY);
        $stale = $automation->due(CarbonImmutable::now());
        $this->assertIsArray($stale);
        $this->assertCount(1, $stale);

        VariantRestocked::dispatch($variant->refresh());
        $this->assertCount(1, $this->runs());

        $this->assertNull($this->automations()->schedule($automation, $stale[0]));
        $this->assertSame([BackInStockAutomation::KEY => 0], $this->automations()->scan(CarbonImmutable::now()));

        $this->assertSame([$alert->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
        $this->assertSame(1, OutboundEmail::query()->count());

        $this->deliver();

        Mail::assertSent(BackInStockMail::class, 1);
    }

    public function test_a_variant_no_longer_for_sale_keeps_its_alerts(): void
    {
        $variant = $this->soldOut();
        $alert = $this->alert($variant, 'ana@exemplo.pt');
        $variant->product->update(['status' => 'archived']);

        $this->stock()->increment($variant->refresh(), 1, 'restock');

        $this->assertSame([], $this->runs());
        $this->assertNull($alert->refresh()->notified_at);
    }

    public function test_a_failing_listener_does_not_break_the_stock_write(): void
    {
        Exceptions::fake();
        $variant = $this->soldOut();
        $alert = $this->alert($variant, 'ana@exemplo.pt');

        // A falha pode trazer um email (uma excecao da BD): nao sai no relatorio.
        $this->mock(Automations::class)
            ->shouldReceive('enabled')
            ->andThrow(new RuntimeException('Falhou para ana@exemplo.pt'));
        $etsy = $this->spy(EtsyHooks::class);
        $alerts = $this->spy(StockAlerts::class);

        $this->stock()->increment($variant, 2, 'restock');

        $this->assertSame(2, $variant->refresh()->stock);
        $this->assertDatabaseHas('stock_movements', ['variant_id' => $variant->id, 'delta' => 2, 'reason' => 'restock']);
        $alerts->shouldHaveReceived('moved')->once();
        $etsy->shouldHaveReceived('stockMoved')->once();
        $this->assertNull($alert->refresh()->notified_at);

        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), (string) $variant->id)
            && str_contains($exception->getMessage(), 'RuntimeException')
            && ! str_contains($exception->getMessage(), '@'));
        Exceptions::assertNotReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), '@'));
    }

    public function test_cancelling_an_order_restock_dispatches_the_event(): void
    {
        $variant = $this->soldOut();
        $alert = $this->alert($variant, 'ana@exemplo.pt');

        // A encomenda levou as duas ultimas: cancelada, voltam a prateleira.
        $order = Order::factory()->create();
        OrderItem::factory()->create(['order_id' => $order->id, 'variant_id' => $variant->id, 'qty' => 2, 'fulfillment_mode' => 'in_stock']);
        StockMovement::query()->create(['variant_id' => $variant->id, 'delta' => -2, 'reason' => 'sale', 'order_id' => $order->id]);

        app(OrderService::class)->transitionOrder($order, 'cancelled', User::factory()->admin()->create(), 'Cliente desistiu.');

        $this->assertSame(2, $variant->refresh()->stock);
        $this->assertDatabaseHas('stock_movements', ['variant_id' => $variant->id, 'delta' => 2, 'reason' => 'restock_cancel']);
        $this->assertSame([$alert->id], array_map(fn (AutomationRun $run): int => $run->subject_id, $this->runs()));
        $this->assertNotNull($alert->refresh()->notified_at);
    }

    public function test_template_and_preview(): void
    {
        $definition = TemplateCatalog::get('back_in_stock');
        $this->assertSame(EmailFamily::REQUEST, $definition->family);
        $this->assertSame(['produto', 'marca'], array_keys($definition->variables));
        $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
        $this->assertSame(['default' => 'Normal'], TemplatePreview::variants('back_in_stock'));
        $this->assertSame(['back_in_stock'], $this->automations()->get(BackInStockAutomation::KEY)->templateKeys());

        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'back_in_stock']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Voltou: Vaso Geométrico (Grande)'))
            ->getContent();

        $this->assertStringContainsString('Ver a peça', $html);
        $this->assertStringContainsString('Não voltamos a escrever sobre esta peça.', $html);
        $this->assertDatabaseCount('products', 0);
    }
}
