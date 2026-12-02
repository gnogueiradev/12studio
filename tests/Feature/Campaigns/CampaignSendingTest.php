<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Customers\RepeatOffers;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxGate;
use App\Models\Checkout;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\NewsletterSections;
use App\Newsletter\NewsletterSender;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Mockery;
use Symfony\Component\Mime\Email;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\TestCase;

/**
 * O envio pelo tipo: cada tipo escreve as linhas com a familia, o `kind` e o
 * tema dele, e na hora de sair cada familia pergunta o que lhe toca (a
 * inscricao, a conta de cliente, uma encomenda ainda aberta). O aviso de
 * servico e transacional: sem saida nem promocao.
 */
class CampaignSendingTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private ScriptedTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro): dentro das horas.
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $this->transport);
        config([
            'mail.mailers.scripted' => ['transport' => 'scripted'],
            'mail.default' => 'scripted',
        ]);

        $this->fakeDiscord();
    }

    private function sender(): NewsletterSender
    {
        return app(NewsletterSender::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function started(string $type, array $attributes = []): Newsletter
    {
        $campaign = Newsletter::factory()->create(['subject' => 'Campanha', 'type' => $type, ...$attributes]);
        $this->sender()->start($campaign);

        return $campaign->refresh();
    }

    private function row(Newsletter $campaign, string $email): OutboundEmail
    {
        return $campaign->deliveries()->where('email', $email)->sole();
    }

    private function sentTo(string $email): Email
    {
        return collect($this->transport->sent)->sole(fn (Email $sent): bool => $sent->getTo()[0]->getAddress() === $email);
    }

    private function header(Email $email, string $name): ?string
    {
        return $email->getHeaders()->get($name)?->getBodyAsString();
    }

    /** Um cliente da base: conta, compra paga no checkout da loja, sem recusar ofertas. */
    private function customer(string $email): User
    {
        $user = User::factory()->create(['email' => $email]);
        $order = Order::factory()->paid()->create([
            'email' => $email,
            'user_id' => $user->id,
            'status' => 'shipped',
            'sales_channel' => 'website',
        ]);
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'status' => 'completed',
            'marketing_opt_out' => false,
        ]);

        return $user;
    }

    /** Uma encomenda paga, por enviar, vendida por nos. */
    private function openOrder(string $email): Order
    {
        return Order::factory()->paid()->create(['email' => $email, 'sales_channel' => 'website']);
    }

    public function test_a_plain_newsletter_writes_the_same_rows_with_the_monthly_topic(): void
    {
        // Uma newsletter de antes dos tipos (sem tipo nem segmento): todas as
        // inscricoes confirmadas, v1 ou v2, como sempre.
        $legacy = NewsletterSubscription::factory()->legacy()->create(['email' => 'v1@exemplo.pt']);
        $v2 = NewsletterSubscription::factory()->withTopics([NewsletterTopics::MONTHLY])->create(['email' => 'v2@exemplo.pt']);
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::PROMOS])->create(['email' => 'so-promos@exemplo.pt']);
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@exemplo.pt']);
        $campaign = Newsletter::factory()->create(['type' => null, 'segment' => null]);

        $this->sender()->start($campaign);

        $campaign->refresh();
        $this->assertNull($campaign->type);
        $this->assertSame(['key' => CampaignSegment::ALL], $campaign->segment);
        $this->assertSame(2, $campaign->recipients_count);
        $rows = $campaign->deliveries()->orderBy('email')->get();
        $this->assertSame([$legacy->id, $v2->id], $rows->pluck('newsletter_subscription_id')->all());
        foreach ($rows as $row) {
            $this->assertSame(EmailFamily::MARKETING, $row->family);
            $this->assertSame(OutboundEmail::KIND_NEWSLETTER, $row->kind);
            $this->assertSame(NewsletterTopics::MONTHLY, $row->topic);
            $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
            $this->assertSame(0, $row->attempts);
        }
    }

    public function test_launch_rows_carry_the_news_topic_and_campaign_kind(): void
    {
        $ana = NewsletterSubscription::factory()->withTopics([NewsletterTopics::NEWS])->create(['email' => 'ana@exemplo.pt']);
        // Um inscrito v1 so aceitou o resumo mensal: nem chega a ser destinatario.
        NewsletterSubscription::factory()->legacy()->create(['email' => 'v1@exemplo.pt']);

        $campaign = $this->started(CampaignType::LAUNCH);

        $this->assertSame(Newsletter::STATUS_SENDING, $campaign->status);
        $this->assertSame(1, $campaign->recipients_count);
        $this->assertSame(['key' => CampaignSegment::ALL], $campaign->segment);
        $row = $campaign->deliveries()->sole();
        $this->assertSame('ana@exemplo.pt', $row->email);
        $this->assertSame(EmailFamily::MARKETING, $row->family);
        $this->assertSame('campaign_launch', $row->kind);
        $this->assertSame(NewsletterTopics::NEWS, $row->topic);
        $this->assertSame($ana->id, $row->newsletter_subscription_id);
        $this->assertSame(OutboundEmail::SOURCE_NEWSLETTER, $row->source_type);

        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $email = $this->sentTo('ana@exemplo.pt');
        $unsubscribe = app(Subscriptions::class)->unsubscribeUrl($ana);
        $this->assertSame(EmailFamily::MARKETING, $this->header($email, EmailFamily::HEADER));
        $this->assertSame('campaign_launch', $this->header($email, EmailFamily::KIND_HEADER));
        $this->assertSame("<{$unsubscribe}>", $this->header($email, 'List-Unsubscribe'));
        $this->assertStringContainsString(e(app(Subscriptions::class)->preferencesUrl($ana)), (string) $email->getHtmlBody());
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->row($campaign, 'ana@exemplo.pt')->status);
    }

    public function test_customers_campaign_goes_as_customer_family_with_the_offers_opt_out_link(): void
    {
        $ana = $this->customer('ana@exemplo.pt');
        $rui = $this->customer('rui@exemplo.pt');
        // Inscrito na newsletter, mas sem compras: nao e da base de clientes.
        NewsletterSubscription::factory()->create(['email' => 'leitor@exemplo.pt']);

        $campaign = $this->started(CampaignType::CUSTOMERS);

        $this->assertSame(2, $campaign->recipients_count);
        $row = $this->row($campaign, 'ana@exemplo.pt');
        $this->assertSame(EmailFamily::CUSTOMER, $row->family);
        $this->assertSame('campaign_customers', $row->kind);
        $this->assertNull($row->topic);
        $this->assertNull($row->newsletter_subscription_id);

        // O Rui fica sem conta de cliente com este email antes de sair.
        $rui->forceFill(['email' => 'rui-novo@exemplo.pt'])->save();

        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $email = $this->sentTo('ana@exemplo.pt');
        $optOut = app(RepeatOffers::class)->unsubscribeUrl($ana);
        $this->assertSame(EmailFamily::CUSTOMER, $this->header($email, EmailFamily::HEADER));
        $this->assertSame('campaign_customers', $this->header($email, EmailFamily::KIND_HEADER));
        $this->assertSame("<{$optOut}>", $this->header($email, 'List-Unsubscribe'));
        $this->assertSame('List-Unsubscribe=One-Click', $this->header($email, 'List-Unsubscribe-Post'));
        $this->assertStringContainsString(e($optOut), (string) $email->getHtmlBody());
        $this->assertStringContainsString($optOut, (string) $email->getTextBody());
        // Sem temas: o cliente nao tem centro de preferencias.
        $this->assertStringNotContainsString('Escolher os temas', (string) $email->getHtmlBody());
        $this->assertStringNotContainsString('Escolher os temas', (string) $email->getTextBody());
        $this->assertStringNotContainsString(NewsletterRenderer::PREFERENCES_MARKER, (string) $email->getHtmlBody());
        // O gate ja nao o ve na base: salta, e nao sai.
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->row($campaign, 'rui@exemplo.pt')->status);
        $this->assertSame(GateDecision::REASON_NO_CUSTOMER_BASE, $this->row($campaign, 'rui@exemplo.pt')->skip_reason);

        // Mesmo que o gate o deixasse passar, sem conta nao ha link para
        // sair das ofertas: salta como `no_base`.
        $carla = $this->customer('carla@exemplo.pt');
        $second = $this->started(CampaignType::CUSTOMERS);
        $carla->forceFill(['email' => 'carla-nova@exemplo.pt'])->save();
        $gate = Mockery::mock(OutboxGate::class);
        $gate->shouldReceive('check')->andReturn(GateDecision::send());
        $this->app->instance(OutboxGate::class, $gate);

        $this->sender()->sendBatch();

        $this->assertNotContains('carla@exemplo.pt', $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->row($second, 'carla@exemplo.pt')->status);
        $this->assertSame(GateDecision::REASON_NO_BASE, $this->row($second, 'carla@exemplo.pt')->skip_reason);
    }

    public function test_service_notice_is_transactional_without_unsubscribe_and_skips_when_no_order_is_open_anymore(): void
    {
        $this->openOrder('ana@exemplo.pt');
        $ruiOrder = $this->openOrder('rui@exemplo.pt');
        // Ja enviada: nao recebe o aviso.
        Order::factory()->paid()->create(['email' => 'enviada@exemplo.pt', 'status' => 'shipped', 'sales_channel' => 'website']);

        $campaign = $this->started(CampaignType::SERVICE, [
            'subject' => 'Férias: as encomendas saem a 6 de janeiro',
            'sections' => [['type' => 'text', 'html' => '<p>Estamos de férias.</p>']],
        ]);

        $this->assertSame(['key' => CampaignSegment::OPEN_ORDERS], $campaign->segment);
        $this->assertSame(2, $campaign->recipients_count);
        $row = $this->row($campaign, 'ana@exemplo.pt');
        $this->assertSame(EmailFamily::TRANSACTIONAL, $row->family);
        $this->assertSame('campaign_service', $row->kind);
        $this->assertNull($row->topic);
        $this->assertNull($row->newsletter_subscription_id);
        // O email congelado nao tem a linha de sair nem a das preferencias.
        foreach ([(string) $campaign->html, (string) $campaign->text] as $body) {
            $this->assertStringNotContainsString(NewsletterRenderer::UNSUBSCRIBE_MARKER, $body);
            $this->assertStringNotContainsString(NewsletterRenderer::PREFERENCES_MARKER, $body);
        }

        // A encomenda do Rui saiu entretanto: o aviso ja nao e para ele.
        $ruiOrder->update(['status' => 'shipped']);

        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $email = $this->sentTo('ana@exemplo.pt');
        $this->assertSame(EmailFamily::TRANSACTIONAL, $this->header($email, EmailFamily::HEADER));
        $this->assertSame('campaign_service', $this->header($email, EmailFamily::KIND_HEADER));
        $this->assertNull($email->getHeaders()->get('List-Unsubscribe'));
        $this->assertNull($email->getHeaders()->get('List-Unsubscribe-Post'));
        $this->assertStringContainsString('Estamos de férias.', (string) $email->getHtmlBody());
        foreach ([(string) $email->getHtmlBody(), (string) $email->getTextBody()] as $body) {
            $this->assertStringNotContainsStringIgnoringCase('sai aqui', $body);
            $this->assertStringNotContainsString('Escolher os temas', $body);
        }
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->row($campaign, 'rui@exemplo.pt')->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $this->row($campaign, 'rui@exemplo.pt')->skip_reason);
        $this->assertSame(Newsletter::STATUS_SENT, $campaign->fresh()->status);
    }

    public function test_service_notice_rejects_coupon_and_products_blocks(): void
    {
        PromoCode::factory()->create(['code' => 'NATAL10']);
        $product = Product::factory()->create(['name' => 'Porta-chaves Lua']);
        Variant::factory()->for($product)->isDefault()->create();
        $sections = [
            ['type' => 'heading', 'text' => 'Férias'],
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => ''],
            ['type' => 'products', 'product_ids' => [$product->id]],
        ];

        try {
            NewsletterSections::clean($sections, CampaignType::SERVICE);
            $this->fail('O aviso de servico aceitou um cupao e produtos.');
        } catch (ValidationException $exception) {
            $this->assertSame(['sections.1.type', 'sections.2.type'], array_keys($exception->errors()));
        }

        // Os outros tipos aceitam-nos (e a newsletter e o tipo por omissao).
        $this->assertCount(3, NewsletterSections::clean($sections));
        $this->assertCount(3, NewsletterSections::clean($sections, CampaignType::PROMO));

        // Gravado por outro caminho, o renderer tambem os deixa de fora.
        $campaign = Newsletter::factory()->create(['type' => CampaignType::SERVICE, 'sections' => $sections]);
        $rendered = app(NewsletterRenderer::class)->render($campaign);

        $this->assertStringContainsString('Férias', $rendered['html']);
        $this->assertStringNotContainsString('NATAL10', $rendered['html']);
        $this->assertStringNotContainsString('Porta-chaves Lua', $rendered['html']);
        $this->assertStringNotContainsString('NATAL10', $rendered['text']);
        $this->assertStringNotContainsString('Porta-chaves Lua', $rendered['text']);
    }

    public function test_a_v1_subscriber_does_not_get_a_promo(): void
    {
        // Ja nao aceitava antes do arranque: nem e destinatario.
        NewsletterSubscription::factory()->legacy()->create(['email' => 'v1@exemplo.pt']);
        $ana = NewsletterSubscription::factory()->withTopics([NewsletterTopics::PROMOS])->create(['email' => 'ana@exemplo.pt']);
        $rui = NewsletterSubscription::factory()->withTopics([NewsletterTopics::PROMOS, NewsletterTopics::NEWS])->create(['email' => 'rui@exemplo.pt']);

        $campaign = $this->started(CampaignType::PROMO);

        $this->assertSame(['ana@exemplo.pt', 'rui@exemplo.pt'], $campaign->deliveries()->orderBy('email')->pluck('email')->all());
        $this->assertSame([NewsletterTopics::PROMOS], $campaign->deliveries()->distinct()->pluck('topic')->all());

        // O Rui deixa as promocoes depois do arranque: a linha salta.
        app(Subscriptions::class)->updateTopics($rui, [NewsletterTopics::NEWS]);

        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->row($campaign, 'ana@exemplo.pt')->status);
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->row($campaign, 'rui@exemplo.pt')->status);
        $this->assertSame(GateDecision::REASON_NO_TOPIC, $this->row($campaign, 'rui@exemplo.pt')->skip_reason);
        $this->assertSame($ana->id, $this->row($campaign, 'ana@exemplo.pt')->newsletter_subscription_id);
    }
}
