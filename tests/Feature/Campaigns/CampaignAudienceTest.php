<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Email\Suppressions;
use App\Models\Category;
use App\Models\Checkout;
use App\Models\EmailSuppression;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterTopics;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Os destinatarios de uma campanha: o tipo escolhe a populacao (inscricoes
 * confirmadas com o tema, a base de clientes ou as encomendas abertas) e o
 * segmento filtra-a pelas compras, sempre pelo email normalizado.
 */
class CampaignAudienceTest extends TestCase
{
    use RefreshDatabase;

    private function audience(): CampaignAudience
    {
        return app(CampaignAudience::class);
    }

    /**
     * @param  array<string, mixed>|null  $segment
     */
    private function campaign(?string $type, ?array $segment = null): Newsletter
    {
        return Newsletter::factory()->create(['type' => $type, 'segment' => $segment]);
    }

    /**
     * Os emails que saem, por ordem alfabetica.
     *
     * @return list<string>
     */
    private function emails(Newsletter $campaign): array
    {
        $emails = $this->audience()->recipients($campaign)
            ->map(fn (array $recipient): string => $recipient['email'])
            ->all();
        sort($emails);

        return $emails;
    }

    /**
     * @param  list<string>|null  $topics  null: inscricao v1
     */
    private function subscription(string $email, ?array $topics = NewsletterTopics::ALL): NewsletterSubscription
    {
        $factory = NewsletterSubscription::factory();

        return ($topics === null ? $factory->legacy() : $factory->withTopics($topics))->create(['email' => $email]);
    }

    /**
     * Uma encomenda paga e ja enviada, salvo o que se passar.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function order(string $email, array $attributes = []): Order
    {
        return Order::factory()->paid()->create([
            'email' => $email,
            'status' => 'shipped',
            ...$attributes,
        ]);
    }

    private function itemIn(Order $order, Category $category): void
    {
        $product = Product::factory()->create(['category_id' => $category->id]);
        $variant = Variant::factory()->create(['product_id' => $product->id]);

        OrderItem::factory()->create(['order_id' => $order->id, 'variant_id' => $variant->id]);
    }

    /** Uma compra no checkout da loja, sem a caixa marcada: entra na base. */
    private function basePurchase(User $user): Order
    {
        $order = $this->order((string) $user->email, ['user_id' => $user->id, 'sales_channel' => 'website']);

        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'status' => 'completed',
            'marketing_opt_out' => false,
        ]);

        return $order;
    }

    /**
     * @param  Closure(): mixed  $call
     */
    private function assertValidationError(string $key, Closure $call): void
    {
        try {
            $call();
        } catch (ValidationException $e) {
            $this->assertArrayHasKey($key, $e->errors());

            return;
        }

        $this->fail("Esperava um erro de validacao em {$key}.");
    }

    public function test_newsletter_all_reaches_every_confirmed_subscription(): void
    {
        $v2 = $this->subscription('ana@x.pt');
        $legacy = $this->subscription('bruno@x.pt', null);
        $mixed = $this->subscription(' Carla@X.pt ');
        $this->subscription('so-promos@x.pt', [NewsletterTopics::PROMOS]);
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@x.pt']);
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'saiu@x.pt']);

        // Uma newsletter de antes dos tipos (sem tipo nem segmento) e uma nova.
        foreach ([$this->campaign(null), $this->campaign(CampaignType::NEWSLETTER, ['key' => 'all'])] as $campaign) {
            $recipients = $this->audience()->recipients($campaign)->sortBy('email')->values()->all();

            $this->assertSame([
                ['email' => 'ana@x.pt', 'subscription_id' => $v2->id],
                ['email' => 'bruno@x.pt', 'subscription_id' => $legacy->id],
                ['email' => 'carla@x.pt', 'subscription_id' => $mixed->id],
            ], $recipients);
        }
    }

    public function test_promo_reaches_only_subscriptions_with_the_promos_topic(): void
    {
        $this->subscription('promos@x.pt', [NewsletterTopics::PROMOS, NewsletterTopics::NEWS]);
        $this->subscription('mensal@x.pt', [NewsletterTopics::MONTHLY]);
        $this->subscription('v1@x.pt', null);
        $this->subscription('nenhum@x.pt', []);

        $promo = $this->campaign(CampaignType::PROMO);

        $this->assertSame(['promos@x.pt'], $this->emails($promo));
        $this->assertSame(
            ['recipients' => 1, 'skipped' => ['suppressed' => 0, 'no_base' => 3]],
            $this->audience()->estimate($promo),
        );

        $this->assertSame(['promos@x.pt'], $this->emails($this->campaign(CampaignType::LAUNCH)));
    }

    public function test_never_bought_excludes_anyone_with_a_valid_order_by_email(): void
    {
        foreach (['comprou', 'cancelou', 'reembolsou', 'por-pagar', 'nunca'] as $name) {
            $this->subscription("{$name}@x.pt");
        }

        $this->order(' COMPROU@x.pt');
        $this->order('cancelou@x.pt', ['status' => 'cancelled']);
        $this->order('reembolsou@x.pt', ['status' => 'refunded', 'payment_status' => 'refunded']);
        $this->order('por-pagar@x.pt', ['status' => 'pending_payment', 'payment_status' => 'pending', 'paid_at' => null]);

        $this->assertSame(
            ['cancelou@x.pt', 'nunca@x.pt', 'por-pagar@x.pt', 'reembolsou@x.pt'],
            $this->emails($this->campaign(CampaignType::NEWSLETTER, ['key' => 'never_bought'])),
        );
    }

    public function test_category_segment_follows_order_items_to_the_product_category(): void
    {
        $vases = Category::factory()->create();
        $lamps = Category::factory()->create();

        foreach (['vaso', 'candeeiro', 'vaso-cancelado', 'nada'] as $name) {
            $this->subscription("{$name}@x.pt");
        }

        $this->itemIn($this->order('Vaso@x.pt'), $vases);
        $this->itemIn($this->order('candeeiro@x.pt'), $lamps);
        $this->itemIn($this->order('vaso-cancelado@x.pt', ['status' => 'cancelled']), $vases);
        // Um item sem variante (produto apagado ou personalizado) nao e de categoria nenhuma.
        OrderItem::factory()->create(['order_id' => $this->order('nada@x.pt')->id]);

        $this->assertSame(
            ['vaso@x.pt'],
            $this->emails($this->campaign(CampaignType::PROMO, ['key' => 'category', 'category_id' => $vases->id])),
        );
        $this->assertSame(
            ['candeeiro@x.pt'],
            $this->emails($this->campaign(CampaignType::PROMO, ['key' => 'category', 'category_id' => $lamps->id])),
        );
    }

    public function test_inactive_90_takes_only_buyers_whose_last_paid_order_is_older(): void
    {
        foreach (['antigo', 'voltou', 'recente', 'cancelou-a-nova', 'nunca'] as $name) {
            $this->subscription("{$name}@x.pt");
        }

        $this->order('antigo@x.pt', ['paid_at' => now()->subDays(120)]);
        $this->order('voltou@x.pt', ['paid_at' => now()->subDays(120)]);
        $this->order('voltou@x.pt', ['paid_at' => now()->subDays(10)]);
        $this->order('recente@x.pt', ['paid_at' => now()->subDays(60)]);
        $this->order('cancelou-a-nova@x.pt', ['paid_at' => now()->subDays(200)]);
        $this->order('cancelou-a-nova@x.pt', ['paid_at' => now()->subDays(5), 'status' => 'cancelled']);

        $this->assertSame(
            ['antigo@x.pt', 'cancelou-a-nova@x.pt'],
            $this->emails($this->campaign(CampaignType::NEWSLETTER, ['key' => 'inactive_90'])),
        );
    }

    public function test_customers_type_reaches_the_customer_base_only(): void
    {
        $ana = User::factory()->create(['email' => 'Ana@X.pt']);
        $this->basePurchase($ana);

        $staff = User::factory()->admin()->create(['email' => 'equipa@x.pt']);
        $this->basePurchase($staff);

        $optedOut = User::factory()->create(['email' => 'recusou@x.pt', 'marketing_opt_out_at' => now()]);
        $this->basePurchase($optedOut);

        $this->order('convidado@x.pt');
        // Inscrito sem compras nem conta: nao e cliente, nem conta como saltado.
        $this->subscription('so-inscrito@x.pt');

        $customers = $this->campaign(CampaignType::CUSTOMERS);

        $this->assertSame(
            [['email' => 'ana@x.pt', 'subscription_id' => null]],
            $this->audience()->recipients($customers)->all(),
        );
        // Os outros tres compraram, mas estao fora da base.
        $this->assertSame(
            ['recipients' => 1, 'skipped' => ['suppressed' => 0, 'no_base' => 3]],
            $this->audience()->estimate($customers),
        );

        // Os filtros das compras aplicam-se a base; quem esta no segmento fora
        // da base conta como sem base.
        $this->assertSame([], $this->emails($this->campaign(CampaignType::CUSTOMERS, ['key' => 'inactive_90'])));

        $vases = Category::factory()->create();
        $this->itemIn($this->basePurchase($ana), $vases);
        $this->itemIn($this->order('convidado@x.pt'), $vases);
        $byCategory = $this->campaign(CampaignType::CUSTOMERS, ['key' => 'category', 'category_id' => $vases->id]);

        $this->assertSame(['ana@x.pt'], $this->emails($byCategory));
        $this->assertSame(
            ['recipients' => 1, 'skipped' => ['suppressed' => 0, 'no_base' => 1]],
            $this->audience()->estimate($byCategory),
        );
    }

    public function test_service_reaches_emails_with_paid_orders_not_yet_shipped(): void
    {
        $this->order('producao@x.pt', ['status' => 'in_production', 'sales_channel' => 'website']);
        $this->order('Duas@x.pt', ['status' => 'paid', 'sales_channel' => 'website']);
        $this->order('duas@x.pt ', ['status' => 'ready_to_ship', 'sales_channel' => 'manual']);
        $this->order('etsy@x.pt', ['status' => 'paid', 'sales_channel' => 'etsy']);
        $this->order('vinted@x.pt', ['status' => 'paid', 'sales_channel' => 'vinted']);
        $this->order('enviada@x.pt', ['status' => 'shipped', 'sales_channel' => 'website']);
        $this->order('por-pagar@x.pt', ['status' => 'pending_payment', 'payment_status' => 'pending', 'sales_channel' => 'website']);

        $service = $this->campaign(CampaignType::SERVICE);

        $this->assertSame(
            [
                ['email' => 'duas@x.pt', 'subscription_id' => null],
                ['email' => 'producao@x.pt', 'subscription_id' => null],
            ],
            $this->audience()->recipients($service)->sortBy('email')->values()->all(),
        );
    }

    public function test_estimate_counts_suppressed_and_no_base(): void
    {
        $suppressions = app(Suppressions::class);

        $this->subscription('fica@x.pt');
        $this->subscription('queixou@x.pt');
        $this->subscription('so-promos@x.pt', [NewsletterTopics::PROMOS]);
        $suppressions->suppress('Queixou@x.pt', EmailSuppression::REASON_COMPLAINT);

        $newsletter = $this->campaign(CampaignType::NEWSLETTER);

        $this->assertSame(['fica@x.pt'], $this->emails($newsletter));
        $this->assertSame(
            ['recipients' => 1, 'skipped' => ['suppressed' => 1, 'no_base' => 1]],
            $this->audience()->estimate($newsletter),
        );

        // No aviso de servico, so o hard_bounce bloqueia.
        $this->order('queixou@x.pt', ['status' => 'paid', 'sales_channel' => 'website']);
        $this->order('saltou@x.pt', ['status' => 'paid', 'sales_channel' => 'website']);
        $this->order('apagado@x.pt', ['status' => 'paid', 'sales_channel' => 'website']);
        $suppressions->suppress('saltou@x.pt', EmailSuppression::REASON_HARD_BOUNCE);
        // Um apagamento so guarda o hash, e nao bloqueia o transacional.
        $suppressions->suppress('apagado@x.pt', EmailSuppression::REASON_ERASURE);

        $service = $this->campaign(CampaignType::SERVICE);

        $this->assertSame(['apagado@x.pt', 'queixou@x.pt'], $this->emails($service));
        $this->assertSame(
            ['recipients' => 2, 'skipped' => ['suppressed' => 1, 'no_base' => 0]],
            $this->audience()->estimate($service),
        );

        // Um apagado (so o hash) sai de uma campanha de marketing.
        $this->subscription('apagado@x.pt');
        $this->assertSame(['fica@x.pt'], $this->emails($newsletter));
        $this->assertSame(2, $this->audience()->estimate($newsletter)['skipped']['suppressed']);
    }

    public function test_the_audience_and_blocks_agree_on_who_is_suppressed(): void
    {
        $suppressions = app(Suppressions::class);

        foreach (['rebentou', 'queixou', 'limpo'] as $name) {
            $this->subscription("{$name}@x.pt");
            $this->order("{$name}@x.pt", ['status' => 'paid', 'sales_channel' => 'website']);
        }

        $suppressions->suppress('rebentou@x.pt', EmailSuppression::REASON_HARD_BOUNCE);
        $suppressions->suppress('queixou@x.pt', EmailSuppression::REASON_COMPLAINT);

        foreach ([CampaignType::NEWSLETTER, CampaignType::SERVICE] as $type) {
            $campaign = $this->campaign($type);
            $family = CampaignType::family($type);
            $recipients = $this->emails($campaign);
            $blocked = 0;

            foreach (['rebentou@x.pt', 'queixou@x.pt', 'limpo@x.pt'] as $email) {
                $blocks = $suppressions->blocks($email, $family);
                $blocked += (int) $blocks;

                $this->assertSame(! $blocks, in_array($email, $recipients, true), "{$type} / {$email}");
            }

            $this->assertSame(
                ['recipients' => 3 - $blocked, 'skipped' => ['suppressed' => $blocked, 'no_base' => 0]],
                $this->audience()->estimate($campaign),
                $type,
            );
        }

        // E os numeros esperados: o marketing salta os dois; o servico so o hard_bounce.
        $this->assertSame(['limpo@x.pt'], $this->emails($this->campaign(CampaignType::NEWSLETTER)));
        $this->assertSame(['limpo@x.pt', 'queixou@x.pt'], $this->emails($this->campaign(CampaignType::SERVICE)));
    }

    public function test_unknown_segment_or_missing_category_is_a_validation_error(): void
    {
        $category = Category::factory()->create();

        $this->assertSame(['key' => 'all'], CampaignSegment::clean(CampaignType::PROMO, null));
        $this->assertSame(['key' => 'open_orders'], CampaignSegment::clean(CampaignType::SERVICE, null));
        $this->assertSame(['key' => 'all'], CampaignSegment::clean(CampaignType::PROMO, ['key' => 'all', 'category_id' => $category->id]));
        $this->assertSame(
            ['key' => 'category', 'category_id' => $category->id],
            CampaignSegment::clean(CampaignType::CUSTOMERS, ['key' => 'category', 'category_id' => (string) $category->id]),
        );

        $this->assertValidationError('segment.key', fn () => CampaignSegment::clean(CampaignType::NEWSLETTER, ['key' => 'open_orders']));
        $this->assertValidationError('segment.key', fn () => CampaignSegment::clean(CampaignType::CUSTOMERS, ['key' => 'never_bought']));
        $this->assertValidationError('segment.key', fn () => CampaignSegment::clean(CampaignType::PROMO, ['key' => 'vip']));
        $this->assertValidationError('segment.key', fn () => CampaignSegment::clean(CampaignType::PROMO, []));
        $this->assertValidationError('segment.category_id', fn () => CampaignSegment::clean(CampaignType::PROMO, ['key' => 'category']));
        $this->assertValidationError('segment.category_id', fn () => CampaignSegment::clean(CampaignType::PROMO, ['key' => 'category', 'category_id' => $category->id + 100]));
        $this->assertValidationError('segment.category_id', fn () => CampaignSegment::clean(CampaignType::PROMO, ['key' => 'category', 'category_id' => 'abc']));

        // Um segmento gravado que deixou de servir nao cai em silencio para "todos".
        $stale = $this->campaign(CampaignType::CUSTOMERS, ['key' => 'never_bought']);
        $this->assertValidationError('segment.key', fn () => $this->audience()->recipients($stale)->all());
    }

    public function test_a_campaign_without_type_is_a_newsletter_and_a_scheduled_one_is_editable(): void
    {
        $old = $this->campaign(null);
        $this->assertSame(CampaignType::NEWSLETTER, $old->campaignType());

        $scheduled = Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'status' => Newsletter::STATUS_SCHEDULED,
            'scheduled_at' => now()->addDay(),
        ]);

        $this->assertSame(CampaignType::PROMO, $scheduled->campaignType());
        $this->assertTrue($scheduled->isEditable());
        $this->assertNotNull($scheduled->fresh()?->scheduled_at);
        $this->assertFalse(Newsletter::factory()->make(['status' => Newsletter::STATUS_CANCELLED])->isEditable());
        $this->assertFalse(Newsletter::factory()->make(['status' => Newsletter::STATUS_SENT])->isEditable());
    }
}
