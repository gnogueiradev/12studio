<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\MultibancoExpiringAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\MultibancoExpiringMail;
use App\Mail\OrderConfirmationMail;
use App\Models\AutomationRun;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O aviso da referencia Multibanco a expirar: as encomendas da loja ainda por
 * pagar cuja referencia expira entre 6 e 48 horas depois. Transacional, sem
 * promocao, com o painel da referencia lido na hora de sair.
 */
class MultibancoExpiringTest extends TestCase
{
    use ComparesMailFixtures;
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Lisboa = UTC em novembro.
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00'));
        $this->fakeStripe();
        $this->fixMailEnvironment();
        Mail::fake();
        $this->automations()->enable(MultibancoExpiringAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function automation(): MultibancoExpiringAutomation
    {
        $automation = $this->automations()->get(MultibancoExpiringAutomation::KEY);
        $this->assertInstanceOf(MultibancoExpiringAutomation::class, $automation);

        return $automation;
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    /**
     * Uma encomenda da loja (nasceu de um checkout) por pagar no Multibanco,
     * com a referencia guardada a `$hours` horas de expirar.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function shopOrder(float $hours = 24, array $attributes = [], bool $withCheckout = true): Order
    {
        $order = Order::factory()->channel('website')->create([
            'email' => 'Ana@Exemplo.pt ',
            'status' => 'pending_payment',
            'payment_status' => 'pending',
            'payment_method' => 'stripe',
            'stripe_payment_intent_id' => 'pi_mb',
            'total_cents' => 4400,
            'multibanco_reference' => [
                'entity' => '12345',
                'reference' => '123456789',
                'expires_at' => now()->addMinutes((int) round($hours * 60))->getTimestamp(),
                'voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
            ],
            ...$attributes,
        ]);

        if ($withCheckout) {
            Checkout::factory()->create(['order_id' => $order->id, 'status' => 'completed']);
        }

        return $order;
    }

    public function test_due_only_inside_the_window_and_only_shop_orders(): void
    {
        $inside = $this->shopOrder(24);
        $nearStart = $this->shopOrder(6.5);
        $nearEnd = $this->shopOrder(47.5);

        $this->shopOrder(72);
        $this->shopOrder(3);
        $this->shopOrder(-1);
        $this->shopOrder(24, withCheckout: false);
        $this->shopOrder(24, ['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now()]);
        $this->shopOrder(24, ['status' => 'cancelled']);
        $this->shopOrder(24, ['multibanco_reference' => null]);
        $this->shopOrder(24, ['email' => '']);
        $this->shopOrder(24, ['sales_channel' => 'etsy']);

        $candidates = collect($this->automation()->due(CarbonImmutable::now()));

        $this->assertEqualsCanonicalizing([$inside->id, $nearStart->id, $nearEnd->id], $candidates->map(fn (AutomationCandidate $candidate): int => $candidate->subjectId)->all());

        foreach ($candidates as $candidate) {
            $this->assertSame('order', $candidate->subjectType);
            $this->assertSame(1, $candidate->step);
            $this->assertSame('ana@exemplo.pt', $candidate->email);
            $this->assertSame(EmailFamily::TRANSACTIONAL, $candidate->family);
            $this->assertSame(now()->toDateTimeString(), $candidate->runAt->toDateTimeString());
        }

        $this->assertSame(3, $this->automations()->dueCount(MultibancoExpiringAutomation::KEY, CarbonImmutable::now()));

        // O varrimento agenda uma vez, corra as vezes que correr.
        $this->assertSame(3, $this->automations()->scanOne(MultibancoExpiringAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->scanOne(MultibancoExpiringAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(3, OutboundEmail::query()->where('kind', 'multibanco_expiring')->where('family', EmailFamily::TRANSACTIONAL)->count());
        Mail::assertNothingOutgoing();

        $this->deliver();

        Mail::assertSent(MultibancoExpiringMail::class, 3);
        $this->assertSame(3, OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->count());

        // Uma hora depois, a primeira ja tem a sua corrida: nada de novo.
        $this->travel(1)->hours();
        $this->assertSame(0, $this->automations()->scanOne(MultibancoExpiringAutomation::KEY, CarbonImmutable::now()));
    }

    /**
     * O que muda entre o agendamento e a saida.
     *
     * @return array<string, array{0: Closure(Order, self): void}>
     */
    public static function reasonsToSkip(): array
    {
        return [
            'paid' => [fn (Order $order) => $order->update(['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now()])],
            'cancelled' => [fn (Order $order) => $order->update(['status' => 'cancelled'])],
            'the reference expired' => [fn (Order $order, self $test) => $test->travel(25)->hours()],
            'the order was deleted' => [fn (Order $order) => $order->delete()],
        ];
    }

    /**
     * @param  Closure(Order, self): void  $change
     */
    #[DataProvider('reasonsToSkip')]
    public function test_paid_before_leaving_skips(Closure $change): void
    {
        $order = $this->shopOrder(24);
        $this->automations()->scanOne(MultibancoExpiringAutomation::KEY, CarbonImmutable::now());
        $this->assertTrue($this->automation()->stillApplies(AutomationRun::query()->sole()));

        $change($order, $this);
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_the_mail_has_the_reference_panel(): void
    {
        $order = $this->shopOrder(24);
        $this->automations()->scanOne(MultibancoExpiringAutomation::KEY, CarbonImmutable::now());
        $this->deliver();

        $sent = null;
        Mail::assertSent(MultibancoExpiringMail::class, function (MultibancoExpiringMail $mail) use (&$sent): bool {
            $sent = $mail;

            return $mail->hasTo('ana@exemplo.pt');
        });
        $this->assertInstanceOf(MultibancoExpiringMail::class, $sent);
        $this->assertTrue($sent->order->is($order));

        ['html' => $html, 'text' => $text] = $this->renderMail($sent);
        $sent->assertHasSubject("Encomenda {$order->order_number}: a referência Multibanco expira em breve");

        foreach ([$html, $text] as $part) {
            // A introducao do template, com o prazo na hora de Lisboa.
            $this->assertStringContainsString('expira a 26 de novembro de 2026, 10:00', $part);
            $this->assertStringContainsString('12345', $part);
            $this->assertStringContainsString('123 456 789', $part);
            $this->assertStringContainsString('44,00 €', $part);
            $this->assertStringContainsString('Pagar até', $part);
            $this->assertStringContainsString('https://payments.stripe.com/multibanco/voucher/test_abc', $part);
            $this->assertStringContainsString('Ver a referência', $part);
            // Transacional: sem saida de marketing nem promocao.
            $this->assertStringNotContainsString('ofertas/sair', $part);
            $this->assertStringNotContainsString('newsletter', $part);
        }

        $this->assertSame(EmailFamily::TRANSACTIONAL, $sent->familyHeaders()[EmailFamily::HEADER]);
        $this->assertSame('multibanco_expiring', $sent->familyHeaders()[EmailFamily::KIND_HEADER]);
        // A referencia guardada: o Stripe nunca foi chamado.
        $this->assertSame([], $this->stripeCalls);
    }

    public function test_confirmation_html_is_unchanged(): void
    {
        // Os dados do OrderMailTemplatesTest, os dos instantaneos.
        $make = function (array $overrides): Order {
            $order = Order::factory()->create([
                'order_number' => '2026-0042',
                'customer_name' => 'Ana Silva',
                'email' => 'ana@example.com',
                'status' => 'pending_payment',
                'payment_status' => 'pending',
                'payment_method' => 'bank_transfer',
                'subtotal_cents' => 4500,
                'promo_code' => 'VERAO10',
                'discount_cents' => 450,
                'shipping_cents' => 350,
                'total_cents' => 4400,
                'shipping_method_name' => 'CTT Expresso',
                'stripe_payment_intent_id' => null,
                ...$overrides,
            ]);
            OrderItem::factory()->for($order)->create(['product_name' => 'Vaso Geométrico', 'variant_label' => 'Grande', 'unit_price_cents' => 1500, 'qty' => 2, 'line_total_cents' => 3000]);
            OrderItem::factory()->for($order)->create(['product_name' => 'Marcador de livro', 'variant_label' => null, 'unit_price_cents' => 1500, 'qty' => 1, 'line_total_cents' => 1500]);

            return $order;
        };

        $this->assertMatchesMailFixture(new OrderConfirmationMail($make([])), 'orders/confirmation');
        OrderItem::query()->delete();
        Order::query()->delete();

        $this->assertMatchesMailFixture(new OrderConfirmationMail($make([
            'payment_method' => 'stripe',
            'stripe_payment_intent_id' => 'pi_mb',
            'shipping_address' => ['name' => 'Ana Silva', 'line1' => 'Rua das Flores 1', 'postalCode' => '4000-123', 'city' => 'Porto', 'country' => 'PT'],
            'multibanco_reference' => [
                'entity' => '12345',
                'reference' => '123456789',
                'expires_at' => Carbon::parse('2026-12-02 10:49:00')->getTimestamp(),
                'voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
            ],
        ])), 'orders/confirmation-multibanco');

        $this->assertSame([], $this->stripeCalls);
    }

    public function test_preview_with_sample_data(): void
    {
        $definition = TemplateCatalog::get('multibanco_expiring');
        $this->assertSame(EmailFamily::TRANSACTIONAL, $definition->family);
        $this->assertSame(['encomenda', 'total', 'validade', 'marca'], array_keys($definition->variables));
        $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
        $this->assertSame(['default' => 'Normal'], TemplatePreview::variants('multibanco_expiring'));
        $this->assertSame(['multibanco_expiring'], $this->automation()->templateKeys());

        $admin = User::factory()->admin()->create();
        $url = route('admin.marketing.templates.preview', ['key' => 'multibanco_expiring']);

        $html = (string) $this->actingAs($admin)->get($url)
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Encomenda 2026-0042: a referência Multibanco expira em breve'))
            ->getContent();

        // A 1 dia de expirar, na hora de Lisboa.
        $this->assertStringContainsString('expira a 26 de novembro de 2026, 10:00', $html);
        $this->assertStringContainsString('123 456 789', $html);
        $this->assertStringContainsString('42,50 €', $html);

        $text = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'multibanco_expiring', 'formato' => 'texto']))
            ->assertOk()
            ->getContent();
        $this->assertStringContainsString('123 456 789', $text);

        // Nada gravado, o Stripe nunca chamado.
        $this->assertSame([], $this->stripeCalls);
        $this->assertDatabaseCount('orders', 0);
    }
}
