<?php

namespace Tests\Feature\Campaigns;

use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Models\Category;
use App\Models\Checkout;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterTopics;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * O segmento "A medida": condicoes combinadas com "todas" ou "qualquer uma",
 * sempre dentro da populacao base do tipo (nunca a alarga).
 */
class CustomSegmentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
    }

    private function audience(): CampaignAudience
    {
        return app(CampaignAudience::class);
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, mixed>
     */
    private function custom(array $rules, string $match = 'all'): array
    {
        return ['key' => 'custom', 'match' => $match, 'rules' => $rules];
    }

    /**
     * @param  array<string, mixed>  $segment
     */
    private function campaign(string $type, array $segment): Newsletter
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
     * Quem sai de uma campanha de promocoes com este segmento.
     *
     * @param  array<string, mixed>  $segment
     * @return list<string>
     */
    private function promo(array $segment): array
    {
        return $this->emails($this->campaign(CampaignType::PROMO, $segment));
    }

    private function subscription(string $email, ?CarbonImmutable $confirmedAt = null): NewsletterSubscription
    {
        return NewsletterSubscription::factory()->create([
            'email' => $email,
            'confirmed_at' => $confirmedAt ?? now(),
        ]);
    }

    /**
     * Uma compra da loja, paga e enviada, salvo o que se passar.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function order(string $email, array $attributes = []): Order
    {
        return Order::factory()->paid()->create([
            'email' => $email,
            'status' => 'shipped',
            'sales_channel' => 'website',
            ...$attributes,
        ]);
    }

    /** Um item de um produto novo (da categoria dada) na encomenda. */
    private function item(Order $order, ?Category $category = null, ?Product $product = null): Product
    {
        $product ??= Product::factory()->create(['category_id' => ($category ?? Category::factory()->create())->id]);
        $variant = Variant::factory()->create(['product_id' => $product->id]);

        OrderItem::factory()->create(['order_id' => $order->id, 'variant_id' => $variant->id]);

        return $product;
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

    public function test_bought_and_not_bought_category(): void
    {
        $lamps = Category::factory()->create(['name' => 'Candeeiros']);
        $vases = Category::factory()->create(['name' => 'Vasos']);

        foreach (['lampada@exemplo.pt', 'vaso@exemplo.pt', 'nada@exemplo.pt'] as $email) {
            $this->subscription($email);
        }

        $this->item($this->order('lampada@exemplo.pt'), $lamps);
        $this->item($this->order(' Vaso@Exemplo.pt '), $vases);

        $this->assertSame(['lampada@exemplo.pt'], $this->promo($this->custom([['field' => 'bought_category', 'value' => $lamps->id]])));
        $this->assertSame(['nada@exemplo.pt', 'vaso@exemplo.pt'], $this->promo($this->custom([['field' => 'not_bought_category', 'value' => $lamps->id]])));
    }

    public function test_bought_and_not_bought_product(): void
    {
        foreach (['ana@exemplo.pt', 'rui@exemplo.pt', 'zita@exemplo.pt'] as $email) {
            $this->subscription($email);
        }

        $product = $this->item($this->order('ana@exemplo.pt'));
        $this->item($this->order('rui@exemplo.pt'));

        $this->assertSame(['ana@exemplo.pt'], $this->promo($this->custom([['field' => 'bought_product', 'value' => $product->id]])));
        $this->assertSame(['rui@exemplo.pt', 'zita@exemplo.pt'], $this->promo($this->custom([['field' => 'not_bought_product', 'value' => $product->id]])));
    }

    public function test_orders_count_with_gte_and_lte(): void
    {
        foreach (['uma@exemplo.pt', 'duas@exemplo.pt', 'zero@exemplo.pt'] as $email) {
            $this->subscription($email);
        }

        $this->order('uma@exemplo.pt');
        $this->order('duas@exemplo.pt');
        $this->order('Duas@exemplo.pt');

        $this->assertSame(['duas@exemplo.pt'], $this->promo($this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 2]])));
        $this->assertSame(['duas@exemplo.pt', 'uma@exemplo.pt'], $this->promo($this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 1]])));
        $this->assertSame(['uma@exemplo.pt', 'zero@exemplo.pt'], $this->promo($this->custom([['field' => 'orders_count', 'op' => 'lte', 'value' => 1]])));
        $this->assertSame(['zero@exemplo.pt'], $this->promo($this->custom([['field' => 'orders_count', 'op' => 'lte', 'value' => 0]])));
    }

    public function test_total_spent_with_gte_and_lte_in_cents(): void
    {
        foreach (['gastou@exemplo.pt', 'pouco@exemplo.pt', 'nada@exemplo.pt'] as $email) {
            $this->subscription($email);
        }

        $this->order('gastou@exemplo.pt', ['total_cents' => 3000]);
        $this->order('gastou@exemplo.pt', ['total_cents' => 2500]);
        $this->order('pouco@exemplo.pt', ['total_cents' => 1000]);

        $this->assertSame(['gastou@exemplo.pt'], $this->promo($this->custom([['field' => 'total_spent', 'op' => 'gte', 'value' => 5000]])));
        $this->assertSame(['nada@exemplo.pt', 'pouco@exemplo.pt'], $this->promo($this->custom([['field' => 'total_spent', 'op' => 'lte', 'value' => 4999]])));
    }

    public function test_last_order_days_within_and_before(): void
    {
        foreach (['recente@exemplo.pt', 'antiga@exemplo.pt', 'nunca@exemplo.pt'] as $email) {
            $this->subscription($email);
        }

        $this->order('recente@exemplo.pt', ['paid_at' => now()->subDays(10)]);
        // A mais recente e que conta: a antiga nao a torna inativa.
        $this->order('recente@exemplo.pt', ['paid_at' => now()->subDays(400)]);
        $this->order('antiga@exemplo.pt', ['paid_at' => now()->subDays(200)]);

        $this->assertSame(['recente@exemplo.pt'], $this->promo($this->custom([['field' => 'last_order_days', 'op' => 'within', 'value' => 30]])));
        // Quem nunca comprou nao tem "ultima compra": nao entra em nenhum dos dois.
        $this->assertSame(['antiga@exemplo.pt'], $this->promo($this->custom([['field' => 'last_order_days', 'op' => 'before', 'value' => 90]])));
    }

    public function test_has_account(): void
    {
        $this->subscription('conta@exemplo.pt');
        $this->subscription('sem@exemplo.pt');
        $this->subscription('equipa@exemplo.pt');
        User::factory()->create(['email' => ' Conta@Exemplo.pt ']);
        User::factory()->admin()->create(['email' => 'equipa@exemplo.pt']);

        $this->assertSame(['conta@exemplo.pt'], $this->promo($this->custom([['field' => 'has_account', 'value' => true]])));
        // A equipa nao e uma conta de cliente.
        $this->assertSame(['equipa@exemplo.pt', 'sem@exemplo.pt'], $this->promo($this->custom([['field' => 'has_account', 'value' => false]])));
    }

    public function test_subscribed_days_within_and_before(): void
    {
        $this->subscription('nova@exemplo.pt', now()->subDays(5));
        $this->subscription('velha@exemplo.pt', now()->subDays(300));

        $this->assertSame(['nova@exemplo.pt'], $this->promo($this->custom([['field' => 'subscribed_days', 'op' => 'within', 'value' => 30]])));
        $this->assertSame(['velha@exemplo.pt'], $this->promo($this->custom([['field' => 'subscribed_days', 'op' => 'before', 'value' => 30]])));
    }

    public function test_topic(): void
    {
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::PROMOS, NewsletterTopics::REMINDERS])->create(['email' => 'lembretes@exemplo.pt']);
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::PROMOS])->create(['email' => 'so-promos@exemplo.pt']);

        $this->assertSame(['lembretes@exemplo.pt'], $this->promo($this->custom([['field' => 'topic', 'value' => NewsletterTopics::REMINDERS]])));
    }

    public function test_all_requires_every_rule_and_any_requires_one(): void
    {
        $lamps = Category::factory()->create();

        foreach (['ambas@exemplo.pt', 'so-categoria@exemplo.pt', 'so-gasto@exemplo.pt', 'nada@exemplo.pt'] as $email) {
            $this->subscription($email);
        }

        $this->item($this->order('ambas@exemplo.pt', ['total_cents' => 9000]), $lamps);
        $this->item($this->order('so-categoria@exemplo.pt', ['total_cents' => 1000]), $lamps);
        $this->order('so-gasto@exemplo.pt', ['total_cents' => 9000]);

        $rules = [
            ['field' => 'bought_category', 'value' => $lamps->id],
            ['field' => 'total_spent', 'op' => 'gte', 'value' => 5000],
        ];

        $this->assertSame(['ambas@exemplo.pt'], $this->promo($this->custom($rules, 'all')));
        $this->assertSame(['ambas@exemplo.pt', 'so-categoria@exemplo.pt', 'so-gasto@exemplo.pt'], $this->promo($this->custom($rules, 'any')));
    }

    public function test_a_non_subscriber_who_bought_never_enters_a_marketing_campaign(): void
    {
        $lamps = Category::factory()->create();

        $this->subscription('inscrita@exemplo.pt');
        // Comprou, mas nunca se inscreveu, esta pendente ou desistiu.
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@exemplo.pt']);
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'saiu@exemplo.pt']);
        // Inscrita, mas sem o tema da promocao.
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::MONTHLY])->create(['email' => 'so-mensal@exemplo.pt']);

        foreach (['inscrita', 'pendente', 'saiu', 'so-mensal', 'nunca-inscreveu'] as $name) {
            $this->item($this->order("{$name}@exemplo.pt", ['total_cents' => 99999]), $lamps);
        }

        $segments = [
            $this->custom([['field' => 'bought_category', 'value' => $lamps->id]]),
            $this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 0]]),
            $this->custom([['field' => 'total_spent', 'op' => 'gte', 'value' => 0]], 'any'),
            $this->custom([['field' => 'has_account', 'value' => false], ['field' => 'bought_category', 'value' => $lamps->id]], 'any'),
        ];

        foreach ([CampaignType::NEWSLETTER, CampaignType::LAUNCH, CampaignType::PROMO] as $type) {
            foreach ($segments as $segment) {
                $campaign = $this->campaign($type, $segment);
                $emails = $this->emails($campaign);

                $this->assertNotContains('pendente@exemplo.pt', $emails);
                $this->assertNotContains('saiu@exemplo.pt', $emails);
                $this->assertNotContains('nunca-inscreveu@exemplo.pt', $emails);

                if ($type === CampaignType::PROMO) {
                    $this->assertSame(['inscrita@exemplo.pt'], $emails);
                }
            }
        }

        // O tema continua a ser pedido: o so-mensal fica de fora (sem base) e nao e destinatario.
        $estimate = $this->audience()->estimate($this->campaign(CampaignType::PROMO, $segments[1]));
        $this->assertSame(1, $estimate['recipients']);
        $this->assertSame(1, $estimate['skipped']['no_base']);
    }

    public function test_a_customers_campaign_stays_inside_the_customer_base(): void
    {
        $base = User::factory()->create(['email' => 'base@exemplo.pt']);
        $order = $this->order('base@exemplo.pt', ['user_id' => $base->id]);
        Checkout::factory()->create(['user_id' => $base->id, 'order_id' => $order->id, 'status' => 'completed', 'marketing_opt_out' => false]);

        // Comprou como convidado: fora da base de clientes.
        $this->order('convidado@exemplo.pt');
        // Tem conta, mas recusou ofertas no checkout.
        $refused = User::factory()->create(['email' => 'recusou@exemplo.pt']);
        $refusedOrder = $this->order('recusou@exemplo.pt', ['user_id' => $refused->id]);
        Checkout::factory()->create(['user_id' => $refused->id, 'order_id' => $refusedOrder->id, 'status' => 'completed', 'marketing_opt_out' => true]);

        $campaign = $this->campaign(CampaignType::CUSTOMERS, $this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 1]]));

        $this->assertSame(['base@exemplo.pt'], $this->emails($campaign));
        $this->assertSame(['recipients' => 1, 'skipped' => ['suppressed' => 0, 'no_base' => 2]], $this->audience()->estimate($campaign));
    }

    public function test_paid_orders_from_any_channel_count_but_cancelled_refunded_and_unpaid_do_not(): void
    {
        $lamps = Category::factory()->create();
        $staff = User::factory()->admin()->create();

        $counts = [
            'loja@exemplo.pt' => [],
            'etsy@exemplo.pt' => ['sales_channel' => 'etsy'],
            'manual@exemplo.pt' => ['sales_channel' => 'manual'],
            'escrita@exemplo.pt' => ['created_by_user_id' => $staff->id],
        ];
        $doesNot = [
            'cancelada@exemplo.pt' => ['status' => 'cancelled'],
            'reembolsada@exemplo.pt' => ['status' => 'refunded'],
            'porpagar@exemplo.pt' => ['payment_status' => 'pending', 'status' => 'pending_payment'],
        ];

        foreach ([...$counts, ...$doesNot] as $email => $attributes) {
            $this->subscription($email);
            $this->item($this->order($email, $attributes), $lamps);
        }

        $expected = ['escrita@exemplo.pt', 'etsy@exemplo.pt', 'loja@exemplo.pt', 'manual@exemplo.pt'];

        $this->assertSame($expected, $this->promo($this->custom([['field' => 'bought_category', 'value' => $lamps->id]])));
        $this->assertSame($expected, $this->promo($this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 1]])));
    }

    public function test_bought_category_gives_the_same_people_as_the_ready_category_segment(): void
    {
        $lamps = Category::factory()->create();
        $staff = User::factory()->admin()->create();

        foreach ([
            'loja@exemplo.pt' => [],
            'etsy@exemplo.pt' => ['sales_channel' => 'etsy'],
            'escrita@exemplo.pt' => ['created_by_user_id' => $staff->id],
            'cancelada@exemplo.pt' => ['status' => 'cancelled'],
        ] as $email => $attributes) {
            $this->subscription($email);
            $this->item($this->order($email, $attributes), $lamps);
        }

        $this->subscription('nunca@exemplo.pt');

        $this->assertSame(
            $this->promo(['key' => CampaignSegment::CATEGORY, 'category_id' => $lamps->id]),
            $this->promo($this->custom([['field' => 'bought_category', 'value' => $lamps->id]])),
        );
    }

    public function test_a_field_that_does_not_serve_the_type_is_refused(): void
    {
        foreach ([
            [CampaignType::CUSTOMERS, ['field' => 'topic', 'value' => NewsletterTopics::PROMOS]],
            [CampaignType::CUSTOMERS, ['field' => 'subscribed_days', 'op' => 'within', 'value' => 30]],
        ] as [$type, $rule]) {
            $this->assertValidationError('segment.rules.0.field', fn () => CampaignSegment::clean($type, $this->custom([$rule])));
        }

        // O aviso de servico nao tem segmento livre.
        $this->assertValidationError('segment.key', fn () => CampaignSegment::clean(CampaignType::SERVICE, $this->custom([['field' => 'has_account', 'value' => true]])));

        // E servem nos tipos de marketing.
        $clean = CampaignSegment::clean(CampaignType::PROMO, $this->custom([['field' => 'topic', 'value' => NewsletterTopics::PROMOS]]));
        $this->assertSame('custom', $clean['key']);
    }

    public function test_unknown_categories_and_products_are_refused(): void
    {
        $this->assertValidationError('segment.rules.0.value', fn () => CampaignSegment::clean(CampaignType::PROMO, $this->custom([['field' => 'bought_category', 'value' => 999]])));
        $this->assertValidationError('segment.rules.1.value', fn () => CampaignSegment::clean(CampaignType::PROMO, $this->custom([
            ['field' => 'has_account', 'value' => true],
            ['field' => 'not_bought_product', 'value' => 999],
        ])));
    }

    public function test_zero_and_eleven_rules_are_refused_and_ten_are_kept(): void
    {
        $rule = ['field' => 'has_account', 'value' => true];

        $this->assertValidationError('segment.rules', fn () => CampaignSegment::clean(CampaignType::PROMO, $this->custom([])));
        $this->assertValidationError('segment.rules', fn () => CampaignSegment::clean(CampaignType::PROMO, $this->custom(array_fill(0, 11, $rule))));

        $this->assertCount(10, CampaignSegment::clean(CampaignType::PROMO, $this->custom(array_fill(0, 10, $rule)))['rules']);
    }

    public function test_bad_matches_operators_and_values_are_refused(): void
    {
        $bad = [
            'segment.match' => [$this->custom([['field' => 'has_account', 'value' => true]], 'some')],
            'segment.rules.0.field' => [$this->custom([['field' => 'colour', 'value' => 1]]), $this->custom(['not a rule'])],
            'segment.rules.0.op' => [
                $this->custom([['field' => 'orders_count', 'value' => 1]]),
                $this->custom([['field' => 'orders_count', 'op' => 'within', 'value' => 1]]),
                $this->custom([['field' => 'last_order_days', 'op' => 'gte', 'value' => 1]]),
            ],
            'segment.rules.0.value' => [
                $this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => -1]]),
                $this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => 1001]]),
                $this->custom([['field' => 'total_spent', 'op' => 'gte', 'value' => 10_000_001]]),
                $this->custom([['field' => 'last_order_days', 'op' => 'within', 'value' => 0]]),
                $this->custom([['field' => 'last_order_days', 'op' => 'within', 'value' => 3651]]),
                $this->custom([['field' => 'subscribed_days', 'op' => 'before', 'value' => 'muito']]),
                $this->custom([['field' => 'has_account', 'value' => 'talvez']]),
                $this->custom([['field' => 'topic', 'value' => 'inventado']]),
                $this->custom([['field' => 'orders_count', 'op' => 'gte', 'value' => true]]),
            ],
        ];

        foreach ($bad as $key => $segments) {
            foreach ($segments as $segment) {
                $this->assertValidationError($key, fn () => CampaignSegment::clean(CampaignType::PROMO, $segment));
            }
        }
    }

    public function test_the_stored_segment_is_cleaned_to_what_the_rules_use(): void
    {
        $clean = CampaignSegment::clean(CampaignType::PROMO, [
            'key' => 'custom',
            'match' => 'any',
            'category_id' => 7,
            'rules' => [
                ['field' => 'has_account', 'op' => 'gte', 'value' => '1', 'extra' => 'x'],
                ['field' => 'orders_count', 'op' => 'gte', 'value' => '3'],
            ],
        ]);

        $this->assertSame([
            'key' => 'custom',
            'match' => 'any',
            'rules' => [
                ['field' => 'has_account', 'value' => true],
                ['field' => 'orders_count', 'op' => 'gte', 'value' => 3],
            ],
        ], $clean);
    }

    public function test_the_count_and_the_send_use_the_same_audience(): void
    {
        $lamps = Category::factory()->create();

        foreach (range(1, 12) as $i) {
            $this->subscription("pessoa{$i}@exemplo.pt");

            if ($i % 3 === 0) {
                $this->item($this->order("pessoa{$i}@exemplo.pt", ['total_cents' => $i * 1000]), $lamps);
            }
        }

        $campaign = $this->campaign(CampaignType::PROMO, $this->custom([
            ['field' => 'bought_category', 'value' => $lamps->id],
            ['field' => 'total_spent', 'op' => 'gte', 'value' => 8000],
        ], 'any'));

        $estimate = $this->audience()->estimate($campaign);

        $this->assertSame(['pessoa12@exemplo.pt', 'pessoa3@exemplo.pt', 'pessoa6@exemplo.pt', 'pessoa9@exemplo.pt'], $this->emails($campaign));
        $this->assertSame(count($this->emails($campaign)), $estimate['recipients']);
    }

    public function test_the_audience_is_loaded_with_a_constant_number_of_queries(): void
    {
        $lamps = Category::factory()->create();
        $campaign = $this->campaign(CampaignType::PROMO, $this->custom([
            ['field' => 'bought_category', 'value' => $lamps->id],
            ['field' => 'not_bought_product', 'value' => Product::factory()->create()->id],
            ['field' => 'total_spent', 'op' => 'gte', 'value' => 1000],
            ['field' => 'has_account', 'value' => true],
            ['field' => 'subscribed_days', 'op' => 'before', 'value' => 1],
            ['field' => 'topic', 'value' => NewsletterTopics::PROMOS],
        ], 'any'));

        // Um so produto: os nomes do factory esgotam-se com centenas.
        $product = Product::factory()->create(['category_id' => $lamps->id]);

        $seed = function (int $from, int $to) use ($lamps, $product): void {
            foreach (range($from, $to) as $i) {
                $this->subscription("pessoa{$i}@exemplo.pt");
                $this->item($this->order("pessoa{$i}@exemplo.pt"), $lamps, $product);

                if ($i % 2 === 0) {
                    User::factory()->create(['email' => "pessoa{$i}@exemplo.pt"]);
                }
            }
        };

        $measure = function () use ($campaign): array {
            DB::flushQueryLog();
            $count = $this->audience()->recipients($campaign)->count();
            $recipients = count(DB::getQueryLog());
            DB::flushQueryLog();
            $this->audience()->estimate($campaign);

            return [$count, $recipients, count(DB::getQueryLog())];
        };

        $seed(1, 20);

        // Uma volta para aquecer (as definicoes leem-se uma vez).
        $this->audience()->estimate($campaign);

        DB::enableQueryLog();
        [$fewCount, $fewRecipients, $fewEstimate] = $measure();

        // Muito mais gente, ainda num so lote: as mesmas consultas.
        DB::disableQueryLog();
        $seed(21, 300);
        DB::enableQueryLog();
        [$manyCount, $manyRecipients, $manyEstimate] = $measure();
        DB::disableQueryLog();

        $this->assertSame(20, $fewCount);
        $this->assertSame(300, $manyCount);
        $this->assertSame($fewRecipients, $manyRecipients);
        $this->assertSame($fewEstimate, $manyEstimate);
    }

    public function test_a_second_batch_of_500_adds_a_constant_number_of_queries(): void
    {
        $campaign = $this->campaign(CampaignType::PROMO, $this->custom([
            ['field' => 'orders_count', 'op' => 'lte', 'value' => 5],
            ['field' => 'has_account', 'value' => false],
        ]));

        $rows = [];

        foreach (range(1, 1100) as $i) {
            $rows[] = [
                'email' => "lote{$i}@exemplo.pt",
                'status' => NewsletterSubscription::STATUS_CONFIRMED,
                'source' => NewsletterSubscription::SOURCE_ACCOUNT,
                'consent_version' => NewsletterSubscription::CONSENT_VERSION,
                'topics' => json_encode(NewsletterTopics::ALL),
                'confirmed_at' => now()->toDateTimeString(),
                'created_at' => now()->toDateTimeString(),
                'updated_at' => now()->toDateTimeString(),
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('newsletter_subscriptions')->insert($chunk);
        }

        DB::enableQueryLog();
        $this->assertSame(1100, $this->audience()->recipients($campaign)->count());
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        // 3 lotes: nunca uma consulta por pessoa (1100 pessoas).
        $this->assertLessThan(40, $queries);
    }

    public function test_the_sentence_describes_the_segment_in_portuguese(): void
    {
        $lamps = Category::factory()->create(['name' => 'Candeeiros']);
        $product = Product::factory()->create(['name' => 'Candeeiro Lua']);
        $this->subscription('ana@exemplo.pt');
        $audience = $this->audience();
        $estimate = ['recipients' => 3, 'skipped' => ['suppressed' => 0, 'no_base' => 0]];

        $segment = $this->custom([
            ['field' => 'bought_category', 'value' => $lamps->id],
            ['field' => 'total_spent', 'op' => 'gte', 'value' => 5000],
        ]);

        $this->assertSame('À medida: compraram Candeeiros e gastaram pelo menos 50 €', $audience->describe($segment));
        $this->assertSame(
            'Vai para 3 pessoas agora. À medida: compraram Candeeiros e gastaram pelo menos 50 €.',
            $audience->sentence($estimate, null, null, $segment),
        );

        $this->assertSame(
            'À medida: não compraram Candeeiros ou fizeram pelo menos 2 compras',
            $audience->describe($this->custom([
                ['field' => 'not_bought_category', 'value' => $lamps->id],
                ['field' => 'orders_count', 'op' => 'gte', 'value' => 2],
            ], 'any')),
        );

        $this->assertSame(
            'À medida: compraram Candeeiro Lua, a última compra foi há mais de 90 dias, têm conta, subscreveram nos últimos 30 dias e aceitam Promoções',
            $audience->describe($this->custom([
                ['field' => 'bought_product', 'value' => $product->id],
                ['field' => 'last_order_days', 'op' => 'before', 'value' => 90],
                ['field' => 'has_account', 'value' => true],
                ['field' => 'subscribed_days', 'op' => 'within', 'value' => 30],
                ['field' => 'topic', 'value' => NewsletterTopics::PROMOS],
            ])),
        );

        // Um segmento pronto nao muda a frase de sempre.
        $this->assertSame('Vai para 3 pessoas agora.', $audience->sentence($estimate, null, null, ['key' => 'all']));
        $this->assertSame('Vai para 3 pessoas agora.', $audience->sentence($estimate, null));
    }

    public function test_ready_made_segments_are_untouched_by_the_custom_one(): void
    {
        $this->subscription('ana@exemplo.pt');
        $this->subscription('rui@exemplo.pt');
        $this->order('ana@exemplo.pt');

        $this->assertSame(['rui@exemplo.pt'], $this->promo(['key' => CampaignSegment::NEVER_BOUGHT]));
        $this->assertSame(['ana@exemplo.pt', 'rui@exemplo.pt'], $this->promo(['key' => CampaignSegment::ALL]));
        $this->assertSame(['key' => 'all'], CampaignSegment::clean(CampaignType::PROMO, null));
    }
}
