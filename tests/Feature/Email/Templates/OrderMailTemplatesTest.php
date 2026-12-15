<?php

namespace Tests\Feature\Email\Templates;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderInProductionMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Mail\OrderShippedMail;
use App\Models\Order;
use App\Models\OrderItem;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mime\Email;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Os tres emails das encomendas leem o assunto, a introducao e o fecho do
 * template. Sem gravacoes, saem como hoje (os instantaneos em
 * tests/Fixtures/mail/orders).
 */
class OrderMailTemplatesTest extends TestCase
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

    /**
     * Dados fixos, sem aspas nem apostrofos (o `e()` do template codifica o `'`
     * de outra maneira que o Blade com o CommonMark).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function order(array $overrides = []): Order
    {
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

        OrderItem::factory()->for($order)->create([
            'product_name' => 'Vaso Geométrico',
            'variant_label' => 'Grande',
            'unit_price_cents' => 1500,
            'qty' => 2,
            'line_total_cents' => 3000,
        ]);
        OrderItem::factory()->for($order)->create([
            'product_name' => 'Marcador de livro',
            'variant_label' => null,
            'unit_price_cents' => 1500,
            'qty' => 1,
            'line_total_cents' => 1500,
        ]);

        return $order;
    }

    /** Os instantaneos usam todos o mesmo numero de encomenda. */
    private function clearOrders(): void
    {
        OrderItem::query()->delete();
        Order::query()->delete();
    }

    private function multibancoOrder(): Order
    {
        return $this->order([
            'payment_method' => 'stripe',
            'stripe_payment_intent_id' => 'pi_mb',
            'shipping_address' => ['name' => 'Ana Silva', 'line1' => 'Rua das Flores 1', 'postalCode' => '4000-123', 'city' => 'Porto', 'country' => 'PT'],
            'multibanco_reference' => [
                'entity' => '12345',
                'reference' => '123456789',
                // 2 de dezembro, 10:49 em Lisboa.
                'expires_at' => Carbon::parse('2026-12-02 10:49:00')->getTimestamp(),
                'voucher_url' => 'https://payments.stripe.com/multibanco/voucher/test_abc',
            ],
        ]);
    }

    private function paidOrder(): Order
    {
        return $this->order(['status' => 'paid', 'payment_status' => 'paid', 'paid_at' => now()]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function shippedOrder(array $overrides = []): Order
    {
        return $this->order([
            'status' => 'shipped',
            'payment_status' => 'paid',
            'paid_at' => now(),
            'tracking_number' => 'RR123456789PT',
            'tracking_url' => 'https://tracking.example/RR123456789PT',
            ...$overrides,
        ]);
    }

    public function test_without_saves_html_prose_and_text_are_unchanged(): void
    {
        $this->assertMatchesMailFixture(new OrderConfirmationMail($this->order()), 'orders/confirmation');
        $this->clearOrders();
        $this->assertMatchesMailFixture(new OrderConfirmationMail($this->multibancoOrder()), 'orders/confirmation-multibanco');
        $this->clearOrders();
        $this->assertMatchesMailFixture(new OrderPaymentReceivedMail($this->paidOrder()), 'orders/payment-received');
        $this->clearOrders();
        $this->assertMatchesMailFixture(new OrderShippedMail($this->shippedOrder()), 'orders/shipped');

        // O ramo Multibanco nunca chamou o Stripe: a referencia ja estava guardada.
        $this->assertSame([], $this->stripeCalls);
    }

    public function test_the_catalog_has_the_three_order_mails_and_the_confirmation_has_no_name(): void
    {
        $confirmation = TemplateCatalog::get('order_confirmation');

        $this->assertSame(['subject', 'subject_multibanco', 'intro', 'outro'], $confirmation->fieldNames());
        $this->assertSame(['encomenda', 'total', 'marca'], array_keys($confirmation->variables));
        $this->assertSame(['nome', 'encomenda', 'total', 'marca'], array_keys(TemplateCatalog::get('order_payment_received')->variables));
        $this->assertSame(['nome', 'encomenda', 'total', 'marca'], array_keys(TemplateCatalog::get('order_shipped')->variables));

        // Sem nome: numa compra sem conta e o que quem comprou escreveu (reverificacao de 2026-11-28).
        $this->expectException(ValidationException::class);
        $this->templates()->saveLayered('order_confirmation', ['intro' => 'Olá {{nome}}'], 0, null);
    }

    public function test_the_confirmation_of_a_hand_delivery_says_it_is_arranged(): void
    {
        $order = $this->order([
            'delivery_method' => Order::DELIVERY_HAND,
            'contact_preference' => 'whatsapp',
            'shipping_cents' => 0,
            'shipping_method_name' => Order::HAND_DELIVERY_METHOD_NAME,
        ]);

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderConfirmationMail($order));

        $this->assertStringContainsString('combinamos contigo o dia e a hora por WhatsApp', $html);
        $this->assertStringContainsString('combinamos contigo o dia e a hora por WhatsApp', $text);
        $this->assertStringNotContainsString('Portes', $html);
        $this->assertStringNotContainsString('Portes', $text);
    }

    public function test_the_multibanco_confirmation_of_a_hand_delivery_says_hand_to(): void
    {
        $order = $this->multibancoOrder();
        $order->update(['delivery_method' => Order::DELIVERY_HAND, 'contact_preference' => 'phone', 'shipping_cents' => 0]);

        ['text' => $text] = $this->renderMail(new OrderConfirmationMail($order->refresh()));

        $this->assertStringContainsString('Entrega em mão em: 4000-123 Porto', $text);
        $this->assertStringNotContainsString('Envio para', $text);
    }

    public function test_payment_received_and_in_production_tell_a_hand_delivery_it_is_arranged(): void
    {
        $line = 'Como escolheste a entrega em mão, combinamos contigo o dia e a hora quando estiver pronta.';
        $order = $this->order([
            'status' => 'paid',
            'payment_status' => 'paid',
            'paid_at' => now(),
            'delivery_method' => Order::DELIVERY_HAND,
            'contact_preference' => 'phone',
            'shipping_cents' => 0,
            'shipping_method_name' => Order::HAND_DELIVERY_METHOD_NAME,
        ]);

        foreach ([new OrderPaymentReceivedMail($order), new OrderInProductionMail($order)] as $mail) {
            ['html' => $html, 'text' => $text] = $this->renderMail($mail);

            $this->assertStringContainsString($line, $html);
            $this->assertStringContainsString($line, $text);
        }

        $order->update(['delivery_method' => Order::DELIVERY_POST]);

        foreach ([new OrderPaymentReceivedMail($order->refresh()), new OrderInProductionMail($order)] as $mail) {
            $this->assertStringNotContainsString('entrega em mão', $this->renderMail($mail)['html']);
        }
    }

    public function test_an_edited_intro_and_subject_are_used_with_variables(): void
    {
        $this->templates()->saveLayered('order_shipped', [
            'subject' => 'Já vai a caminho: {{encomenda}}',
            'intro' => "Olá {{nome}}!\n\nA **{{encomenda}}** ({{total}}) saiu hoje.",
            'outro' => "Até breve,\n{{marca}}",
        ], 0, null);

        $mail = new OrderShippedMail($this->shippedOrder());
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        $mail->assertHasSubject('Já vai a caminho: 2026-0042');
        $this->assertStringContainsString('>Olá Ana Silva!</p>', $html);
        $this->assertMatchesRegularExpression('~A <strong[^>]*>2026-0042</strong> \(44,00 €\) saiu hoje\.</p>~', $html);
        $this->assertStringContainsString("Olá Ana Silva!\n\nA **2026-0042** (44,00 €) saiu hoje.", $text);
        $this->assertStringContainsString("Até breve,\n12studio", $text);
        $this->assertStringNotContainsString('já saiu daqui', $html);
        // As partes fixas continuam.
        $this->assertStringContainsString('RR123456789PT', $html);

        // Os dois assuntos da confirmacao: por pagar no Multibanco e o outro.
        $this->clearOrders();
        $this->templates()->saveLayered('order_confirmation', ['subject_multibanco' => 'Falta pagar {{total}} da {{encomenda}}'], 0, null);

        $multibanco = new OrderConfirmationMail($this->multibancoOrder());
        $multibanco->render();
        $multibanco->assertHasSubject('Falta pagar 44,00 € da 2026-0042');

        $this->clearOrders();
        $plain = new OrderConfirmationMail($this->order());
        $plain->render();
        $plain->assertHasSubject('Encomenda 2026-0042 confirmada');
    }

    public function test_an_empty_intro_still_leaves_the_fixed_parts(): void
    {
        $this->templates()->saveLayered('order_confirmation', ['intro' => '', 'outro' => null], 0, null);

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderConfirmationMail($this->multibancoOrder()));

        $this->assertStringNotContainsString('registámos', $html);
        $this->assertStringNotContainsString('Obrigado,', $html);
        foreach (['Obrigado pela tua encomenda', 'Vaso Geométrico — Grande', 'Total: 44,00 €', '123 456 789', '4000-123 Porto', 'Se não fizeste esta encomenda', 'Ver a referência', 'https://payments.stripe.com/multibanco/voucher/test_abc'] as $fixed) {
            $this->assertStringContainsString($fixed, $html);
            $this->assertStringContainsString($fixed, $text);
        }
        $this->assertKeepsOrderNumber($html, $text);

        $this->clearOrders();
        $this->templates()->saveLayered('order_shipped', ['intro' => ''], 0, null);

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderShippedMail($this->shippedOrder()));

        $this->assertStringNotContainsString('já saiu daqui', $html);
        foreach (['CTT Expresso', 'RR123456789PT', 'Seguir a encomenda', 'https://tracking.example/RR123456789PT'] as $fixed) {
            $this->assertStringContainsString($fixed, $html);
        }
        $this->assertKeepsOrderNumber($html, $text);

        $this->clearOrders();
        $this->templates()->saveLayered('order_payment_received', ['intro' => ''], 0, null);

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderPaymentReceivedMail($this->paidOrder()));

        $this->assertStringNotContainsString('chegou', $html);
        $this->assertKeepsOrderNumber($html, $text);
    }

    public function test_an_intro_without_the_order_number_gets_it_from_the_fixed_part(): void
    {
        $this->templates()->saveLayered('order_payment_received', ['intro' => 'Olá {{nome}}, já está pago.'], 0, null);

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderPaymentReceivedMail($this->paidOrder()));

        $this->assertStringContainsString("Olá Ana Silva, já está pago.\n\nEncomenda: **2026-0042**", $text);
        $this->assertKeepsOrderNumber($html, $text);

        // Com o numero na introducao, nao se repete (e o que sai sem gravacoes).
        $this->clearOrders();
        $this->templates()->saveLayered('order_shipped', ['intro' => 'Lá vai a {{encomenda}}.'], 0, null);

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderShippedMail($this->shippedOrder()));

        $this->assertStringContainsString('Lá vai a 2026-0042.', $text);
        $this->assertStringNotContainsString('Encomenda: ', $text);
        $this->assertStringNotContainsString('Encomenda: ', $html);
    }

    /** O numero da encomenda nunca sai do corpo do email. */
    private function assertKeepsOrderNumber(string $html, string $text): void
    {
        $this->assertMatchesRegularExpression('~>Encomenda: <strong[^>]*>2026-0042</strong></p>~', $html);
        $this->assertStringContainsString('Encomenda: **2026-0042**', $text);
    }

    public function test_hostile_text_is_escaped(): void
    {
        $this->templates()->saveLayered('order_shipped', [
            'subject' => '<b>{{nome}}</b>',
            'intro' => '<script>alert(1)</script> **{{nome}}** [x](https://evil.example)',
        ], 0, null);

        $mail = new OrderShippedMail($this->shippedOrder(['customer_name' => '<b>**Zé**</b>']));
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringNotContainsString('href="https://evil.example"', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        // So o ** do template vira negrito; o do nome fica como esta.
        $this->assertMatchesRegularExpression('~<strong[^>]*>&lt;b&gt;\*\*Zé\*\*&lt;/b&gt;</strong>~', $html);
        $this->assertStringContainsString('[x](https://evil.example)', $html);
        // O texto simples mostra-o tal como esta, sem o perder no strip_tags.
        $this->assertStringContainsString('<script>alert(1)</script> **<b>**Zé**</b>** [x](https://evil.example)', $text);
        // O assunto e um cabecalho de texto, nunca HTML.
        $mail->assertHasSubject('<b><b>**Zé**</b></b>');
    }

    public function test_a_hostile_city_does_not_become_a_link_or_an_image(): void
    {
        // A compra sem conta deixa escrever a cidade e um email que pode nao
        // ser o de quem compra: a confirmacao nao pode levar um link dele.
        // A cidade vai com `e()` dentro de `{!! __() !!}`, que trava o HTML
        // mas nao o Markdown; quem a trava e o Markdown::withSecuredEncoding()
        // (AppServiceProvider), que escapa os `[` do corpo todo. Revisao de
        // seguranca de 2026-12: se isto falhar, alguem o desligou.
        $order = $this->multibancoOrder();
        $order->forceFill(['shipping_address' => [
            ...$order->shipping_address,
            'city' => '[Cancelar](https://evil.example/x) ![](https://evil.example/p.png) \\[y](https://evil.example/z)',
        ]])->save();

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderConfirmationMail($order->refresh()));

        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringNotContainsString('<img src="https://evil.example', $html);
        $this->assertStringContainsString('[Cancelar](https://evil.example/x)', html_entity_decode($html));
        $this->assertStringContainsString('[Cancelar](https://evil.example/x)', $text);
    }

    public function test_a_hostile_value_in_a_markdown_paragraph_does_not_become_a_link(): void
    {
        // O numero de seguimento fica num paragrafo Markdown a serio (a cidade
        // da confirmacao calha dentro do bloco HTML do painel Multibanco):
        // aqui so o withSecuredEncoding trava o link.
        $hostile = '[Seguir](https://evil.example/x) \\[a\\](https://evil.example/w) ![](https://evil.example/p.png)';
        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderShippedMail($this->shippedOrder(['tracking_number' => $hostile])));

        $this->assertStringNotContainsString('href="https://evil.example', $html);
        $this->assertStringNotContainsString('src="https://evil.example', $html);
        $this->assertStringContainsString('[Seguir](https://evil.example/x)', html_entity_decode($html));
        // O texto simples mostra o valor tal como foi escrito, sem barras.
        $this->assertStringContainsString($hostile, $text);
    }

    public function test_a_queued_mail_uses_the_template_at_send_time(): void
    {
        Queue::fake();

        Mail::to('ana@example.com')->queue(new OrderShippedMail($this->shippedOrder()));

        // O dono muda o template com o email ja na fila.
        $this->templates()->saveLayered('order_shipped', [
            'subject' => 'Saiu hoje: {{encomenda}}',
            'intro' => 'Já vai a caminho, {{nome}}: **{{encomenda}}**.',
        ], 0, null);

        $job = null;
        Queue::assertPushed(SendQueuedMailable::class, function (SendQueuedMailable $pushed) use (&$job): bool {
            $job = $pushed;

            return true;
        });

        // O worker recebe-o serializado, como da fila.
        $job = unserialize(serialize($job));
        $this->assertInstanceOf(SendQueuedMailable::class, $job);
        $job->handle(app(MailFactory::class));

        $messages = Mail::mailer()->getSymfonyTransport()->messages();
        $this->assertCount(1, $messages);
        $email = $messages->first()->getOriginalMessage();
        $this->assertInstanceOf(Email::class, $email);
        $this->assertSame('Saiu hoje: 2026-0042', $email->getSubject());
        $this->assertMatchesRegularExpression('~Já vai a caminho, Ana Silva: <strong[^>]*>2026-0042</strong>\.~', (string) $email->getHtmlBody());
        // A parte de texto do envio a serio tambem leva o texto simples (e nao o HTML sem tags).
        $this->assertStringContainsString('Já vai a caminho, Ana Silva: **2026-0042**.', (string) $email->getTextBody());
    }

    public function test_the_text_part_keeps_line_breaks(): void
    {
        $this->templates()->saveLayered('order_payment_received', [
            'intro' => "Olá {{nome}},\nchegou o pagamento da **{{encomenda}}**.\n\n\n   \nAté já.",
            'outro' => "Obrigado,\n{{marca}}",
        ], 0, null);

        ['html' => $html, 'text' => $text] = $this->renderMail(new OrderPaymentReceivedMail($this->paidOrder()));

        $this->assertStringContainsString("Olá Ana Silva,\nchegou o pagamento da **2026-0042**.\n\nAté já.\n\nObrigado,\n12studio\n", $text);
        $this->assertMatchesRegularExpression("~>Olá Ana Silva,<br>\nchegou o pagamento da <strong[^>]*>2026-0042</strong>\\.</p>\n<p[^>]*>Até já\\.</p>~", $html);
        $this->assertMatchesRegularExpression("~>Obrigado,<br>\n12studio</p>~", $html);
    }

    public function test_the_subject_prefix_comes_before_the_template(): void
    {
        $mail = new OrderShippedMail($this->shippedOrder());
        $mail->subjectPrefix = '[Teste] ';
        $mail->render();

        $mail->assertHasSubject('[Teste] A tua encomenda 2026-0042 seguiu viagem');
    }

    public function test_inert_links_leave_only_the_shop_address(): void
    {
        $this->assertOnlyShopLinks(new OrderConfirmationMail($this->multibancoOrder()));
        $this->clearOrders();
        $this->assertOnlyShopLinks(new OrderConfirmationMail($this->order()));
        $this->clearOrders();
        $this->assertOnlyShopLinks(new OrderPaymentReceivedMail($this->paidOrder()));
        $this->clearOrders();
        $this->assertOnlyShopLinks(new OrderShippedMail($this->shippedOrder()));
    }

    private function assertOnlyShopLinks(OrderConfirmationMail|OrderPaymentReceivedMail|OrderShippedMail $mail): void
    {
        $mail->inertLinks = true;
        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        // O botao continua, mas leva a loja.
        preg_match_all('/\bhref="([^"]*)"/', $html, $hrefs);
        $this->assertNotEmpty($hrefs[1]);
        $this->assertSame(['https://loja.test'], array_values(array_unique($hrefs[1])), $mail::class);

        preg_match_all('~https?://[^\s)<>"]+~', $text, $urls);
        $this->assertSame(['https://loja.test'], array_values(array_unique($urls[0])), $mail::class);

        $this->assertStringNotContainsString('stripe.com', $html);
        $this->assertStringNotContainsString('tracking.example', $html);
    }

    private function templates(): EmailTemplates
    {
        return app(EmailTemplates::class);
    }
}
