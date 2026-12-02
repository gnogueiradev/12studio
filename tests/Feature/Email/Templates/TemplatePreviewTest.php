<?php

namespace Tests\Feature\Email\Templates;

use App\Customers\RepeatOffers;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplatePreview;
use App\Marketing\ContactKey;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PromoCode;
use App\Models\RepeatOffer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SentMessage;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * A pre-visualizacao dos templates: com dados de exemplo (feitos em memoria),
 * com os dados de um contacto ("ver como"), em texto simples, e sempre com os
 * links de sair e de confirmar trocados pelo endereco da loja.
 */
class TemplatePreviewTest extends TestCase
{
    use ComparesMailFixtures;
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeStripe();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->fixMailEnvironment();
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['email' => 'rita@12studio.pt']);
    }

    /** @param  array<string, mixed>  $query */
    private function preview(string $key, array $query = []): string
    {
        return route('admin.marketing.templates.preview', ['key' => $key, ...$query]);
    }

    /** @return Collection<int, SentMessage> */
    private function sentMessages(): Collection
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        assert($transport instanceof ArrayTransport);

        return $transport->messages();
    }

    /** Um cliente com uma oferta para voltar a comprar, como o RepeatOffers a deixa. */
    private function customerWithOffer(): User
    {
        $customer = User::factory()->create(['name' => 'Ana Silva', 'email' => 'ana@exemplo.pt']);
        $order = Order::factory()->paid()->create([
            'email' => 'ana@exemplo.pt',
            'user_id' => $customer->id,
            'order_number' => '2026-0077',
        ]);
        $promoCode = PromoCode::factory()->percent(15)->create([
            'code' => 'VOLTA-REAL7777',
            'expires_at' => Carbon::parse('2026-12-20 10:00:00'),
            'channel' => PromoCode::CHANNEL_REPEAT,
            'email' => 'ana@exemplo.pt',
        ]);
        RepeatOffer::query()->create([
            'order_id' => $order->id,
            'promo_code_id' => $promoCode->id,
            'email' => 'ana@exemplo.pt',
            'sent_at' => now(),
        ]);

        return $customer;
    }

    public function test_preview_with_sample_data_and_the_multibanco_variant(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->get($this->preview('order_confirmation'))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Encomenda 2026-0042 confirmada'));

        $html = (string) $response->getContent();
        $this->assertStringContainsString('Vaso Geométrico — Grande', $html);
        $this->assertStringContainsString('Total: 42,50 €', $html);
        $this->assertStringNotContainsString('Falta o pagamento por Multibanco', $html);

        $html = (string) $this->actingAs($admin)->get($this->preview('order_confirmation', ['variante' => 'multibanco']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Encomenda 2026-0042: falta o pagamento'))
            ->getContent();

        $this->assertStringContainsString('Falta o pagamento por Multibanco', $html);
        $this->assertStringContainsString('123 456 789', $html);
        // A 3 dias de expirar, na hora de Lisboa.
        $this->assertStringContainsString('28 de novembro de 2026, 10:00', $html);

        // Todos os templates abrem com os dados de exemplo.
        foreach (['order_payment_received', 'order_shipped', 'repeat_offer', 'repeat_offer_reminder', 'welcome_promo_code', 'newsletter_confirmation', 'newsletter_invite'] as $key) {
            $this->actingAs($admin)->get($this->preview($key))->assertOk()->assertHeader('X-Template-Sample', '1');
        }

        // Nada foi gravado e o Stripe nunca foi chamado.
        $this->assertSame([], $this->stripeCalls);
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
        $this->assertDatabaseCount('promo_codes', 0);
        $this->assertSame(['default' => 'Paga', 'multibanco' => 'Por pagar no Multibanco'], TemplatePreview::variants('order_confirmation'));
    }

    public function test_preview_as_a_contact_uses_their_latest_paid_order(): void
    {
        $admin = $this->admin();

        $older = Order::factory()->paid()->create([
            'email' => 'ana@exemplo.pt',
            'order_number' => '2026-0001',
            'created_at' => '2026-10-01 10:00:00',
        ]);
        $latest = Order::factory()->paid()->create([
            // O email da encomenda como foi escrito: compara-se normalizado.
            'email' => ' Ana@Exemplo.pt',
            'customer_name' => 'Ana Real',
            'order_number' => '2026-0002',
            'total_cents' => 1999,
            'created_at' => '2026-11-01 10:00:00',
        ]);
        OrderItem::factory()->for($latest)->create(['product_name' => 'Candeeiro Lua', 'variant_label' => null, 'qty' => 1, 'line_total_cents' => 1999]);
        // Mais recentes, mas por pagar e cancelada: nao contam.
        Order::factory()->create(['email' => 'ana@exemplo.pt', 'order_number' => '2026-0003', 'payment_status' => 'pending', 'created_at' => '2026-11-10 10:00:00']);
        Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'order_number' => '2026-0004', 'status' => 'cancelled', 'created_at' => '2026-11-11 10:00:00']);

        $key = ContactKey::encode('ana@exemplo.pt');

        $html = (string) $this->actingAs($admin)->get($this->preview('order_shipped', ['contacto' => $key]))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '0')
            ->assertHeader('X-Template-Subject', rawurlencode('A tua encomenda 2026-0002 seguiu viagem'))
            ->getContent();

        $this->assertStringContainsString('Ana Real', $html);
        $this->assertStringContainsString('2026-0002', $html);
        $this->assertStringNotContainsString($older->order_number, $html);
        $this->assertStringNotContainsString('2026-0003', $html);
        $this->assertStringNotContainsString('2026-0004', $html);

        $html = (string) $this->actingAs($admin)->get($this->preview('order_confirmation', ['contacto' => $key]))
            ->assertHeader('X-Template-Sample', '0')
            ->getContent();
        $this->assertStringContainsString('Candeeiro Lua', $html);
        $this->assertStringNotContainsString('Vaso Geométrico', $html);

        // Na variante Multibanco, a encomenda paga nao serve: dados de exemplo.
        $this->actingAs($admin)->get($this->preview('order_confirmation', ['contacto' => $key, 'variante' => 'multibanco']))
            ->assertHeader('X-Template-Sample', '1');

        // As ofertas usam o ultimo codigo pessoal; as boas-vindas tambem.
        $this->customerWithOffer();
        $html = (string) $this->actingAs($admin)->get($this->preview('repeat_offer_reminder', ['contacto' => $key]))
            ->assertHeader('X-Template-Sample', '0')
            ->getContent();
        $this->assertStringContainsString('VOLTA-REAL7777', $html);
        $this->assertStringContainsString('2026-0077', $html);

        PromoCode::factory()->create([
            'code' => 'BEMVINDO-REAL',
            'value' => 500,
            'expires_at' => Carbon::parse('2027-01-20 10:00:00'),
            'channel' => PromoCode::CHANNEL_WELCOME,
            'email' => 'ana@exemplo.pt',
        ]);
        $html = (string) $this->actingAs($admin)->get($this->preview('welcome_promo_code', ['contacto' => $key]))
            ->assertHeader('X-Template-Sample', '0')
            ->getContent();
        $this->assertStringContainsString('BEMVINDO-REAL', $html);

        // Nada mudou na BD da pessoa.
        $this->assertSame([], $this->stripeCalls);
        $this->assertDatabaseCount('orders', 5);
    }

    public function test_preview_as_a_contact_without_orders_falls_back_to_sample(): void
    {
        $admin = $this->admin();
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $key = ContactKey::encode('rui@exemplo.pt');

        foreach (['order_confirmation', 'order_payment_received', 'order_shipped'] as $template) {
            $html = (string) $this->actingAs($admin)->get($this->preview($template, ['contacto' => $key]))
                ->assertOk()
                ->assertHeader('X-Template-Sample', '1')
                ->getContent();

            $this->assertStringContainsString('2026-0042', $html);
        }

        foreach (['repeat_offer', 'repeat_offer_reminder', 'welcome_promo_code', 'newsletter_confirmation', 'newsletter_invite'] as $template) {
            $this->actingAs($admin)->get($this->preview($template, ['contacto' => $key]))
                ->assertOk()
                ->assertHeader('X-Template-Sample', '1');
        }

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('promo_codes', 0);
    }

    public function test_preview_and_test_never_carry_a_real_unsubscribe_link(): void
    {
        $admin = $this->admin();
        $customer = $this->customerWithOffer();
        $key = ContactKey::encode('ana@exemplo.pt');
        $realUnsubscribe = app(RepeatOffers::class)->unsubscribeUrl($customer);

        foreach (['repeat_offer', 'repeat_offer_reminder'] as $template) {
            $html = (string) $this->actingAs($admin)->get($this->preview($template, ['contacto' => $key]))
                ->assertOk()
                ->assertHeader('X-Template-Sample', '0')
                ->getContent();

            $this->assertStringContainsString('VOLTA-REAL7777', $html);
            $this->assertStringNotContainsString('ofertas/sair', $html);
            $this->assertStringNotContainsString('signature=', $html);
        }

        foreach (['newsletter_confirmation', 'newsletter_invite'] as $template) {
            $html = (string) $this->actingAs($admin)->get($this->preview($template, ['contacto' => $key]))->getContent();
            $this->assertStringNotContainsString('newsletter/confirmar', $html);
        }

        // O teste, "como" a Ana: leva o codigo dela, mas o link de sair (e o
        // List-Unsubscribe) e so o da loja.
        $this->actingAs($admin)
            ->post(route('admin.marketing.templates.test', 'repeat_offer'), ['contacto' => $key])
            ->assertRedirect();

        $email = $this->sentMessages()->sole()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame(['rita@12studio.pt'], array_map(fn ($address) => $address->getAddress(), $email->getTo()));
        $this->assertSame('<https://loja.test>', $email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
        $this->assertStringContainsString('VOLTA-REAL7777', (string) $email->getHtmlBody());

        foreach ([(string) $email->getHtmlBody(), (string) $email->getTextBody(), $email->getHeaders()->toString()] as $part) {
            $this->assertStringNotContainsString('ofertas/sair', $part);
            $this->assertStringNotContainsString($realUnsubscribe, $part);
            $this->assertStringNotContainsString('ana@exemplo.pt', $part);
        }
    }

    public function test_plain_text_preview(): void
    {
        $admin = $this->admin();
        app(EmailTemplates::class)->saveLayered('order_payment_received', [
            'intro' => "Olá {{nome}},\nchegou o pagamento da **{{encomenda}}**.\n\nAté já, <b>sem HTML</b>.",
        ], 0, null);

        $response = $this->actingAs($admin)->get($this->preview('order_payment_received', ['formato' => 'texto']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->assertHeader('X-Template-Sample', '1');

        $text = (string) $response->getContent();
        $this->assertStringContainsString("Olá Ana Silva,\nchegou o pagamento da **2026-0042**.\n\nAté já, <b>sem HTML</b>.", $text);
        $this->assertStringNotContainsString('<p', $text);
        $this->assertStringNotContainsString('<strong', $text);

        // O texto da variante Multibanco tambem.
        $text = (string) $this->actingAs($admin)->get($this->preview('order_confirmation', ['formato' => 'texto', 'variante' => 'multibanco']))
            ->assertHeader('Content-Type', 'text/plain; charset=UTF-8')
            ->getContent();
        $this->assertStringContainsString('123 456 789', $text);
        $this->assertSame([], $this->stripeCalls);
    }

    public function test_an_english_preview_builds_its_sample_data_in_english(): void
    {
        $admin = $this->admin();

        // O link da loja leva o prefixo da lingua, como nos emails verdadeiros.
        $shipped = $this->actingAs($admin)->get($this->preview('order_shipped', ['locale' => 'en']))->assertOk()->getContent();
        $this->assertStringContainsString(rtrim((string) config('app.url'), '/').'/en', $shipped);

        // O dinheiro no formato ingles: simbolo antes, ponto decimal.
        $confirmation = $this->actingAs($admin)->get($this->preview('order_confirmation', ['locale' => 'en']))->assertOk()->getContent();
        $this->assertStringContainsString('€42.50', $confirmation);

        // Em portugues fica como sempre: sem prefixo.
        $portuguese = $this->actingAs($admin)->get($this->preview('order_shipped'))->assertOk()->getContent();
        $this->assertStringNotContainsString(rtrim((string) config('app.url'), '/').'/en', $portuguese);
    }
}
