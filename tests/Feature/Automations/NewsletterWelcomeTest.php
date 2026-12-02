<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\NewsletterWelcomeAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\NewsletterWelcomeMail;
use App\Models\AutomationRun;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * A serie de boas-vindas da newsletter: a quem confirma uma inscricao v2 que
 * aceita as novidades, depois de a automacao ter sido ligada, a historia da
 * loja (passo 1) e, 4 dias depois de esse email ter saido, as pecas mais
 * vendidas (passo 2). Familia `marketing`, tema `news`.
 */
class NewsletterWelcomeTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Lisboa = UTC em dezembro; dentro das horas de envio.
        $this->travelTo(Carbon::parse('2026-12-02 10:00:00'));
        $this->fixMailEnvironment();
        Mail::fake();
        $this->automations()->enable(NewsletterWelcomeAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function automation(): NewsletterWelcomeAutomation
    {
        $automation = $this->automations()->get(NewsletterWelcomeAutomation::KEY);
        $this->assertInstanceOf(NewsletterWelcomeAutomation::class, $automation);

        return $automation;
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    private function scan(): int
    {
        return $this->automations()->scanOne(NewsletterWelcomeAutomation::KEY, CarbonImmutable::now());
    }

    /**
     * Uma inscricao confirmada ha `$minutesAgo` minutos (v2, os quatro temas,
     * salvo outra indicacao).
     *
     * @param  array<string, mixed>  $attributes
     */
    private function subscription(string $email, int $minutesAgo = 0, array $attributes = []): NewsletterSubscription
    {
        return NewsletterSubscription::factory()->create([
            'email' => $email,
            'confirmed_at' => now()->subMinutes($minutesAgo),
            ...$attributes,
        ]);
    }

    /**
     * Os sujeitos devidos num passo.
     *
     * @return list<int>
     */
    private function dueIds(int $step = NewsletterWelcomeAutomation::STEP_STORY): array
    {
        return collect($this->automation()->due(CarbonImmutable::now()))
            ->filter(fn (AutomationCandidate $candidate): bool => $candidate->step === $step)
            ->map(fn (AutomationCandidate $candidate): int => $candidate->subjectId)
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @param  list<NewsletterSubscription>  $subscriptions
     * @return list<int>
     */
    private function ids(array $subscriptions): array
    {
        return collect($subscriptions)->map(fn (NewsletterSubscription $subscription): int => $subscription->id)->sort()->values()->all();
    }

    /** Um produto que a montra mostra, criado ha `$daysAgo` dias. */
    private function product(string $name, int $daysAgo = 30): Product
    {
        $product = Product::factory()->create(['name' => $name, 'slug' => str($name)->slug()->value(), 'created_at' => now()->subDays($daysAgo)]);
        Variant::factory()->for($product)->create();

        return $product;
    }

    /**
     * Uma venda de `$qty` unidades do produto, numa encomenda criada ha
     * `$daysAgo` dias.
     *
     * @param  array<string, mixed>  $order
     */
    private function sell(Product $product, int $qty, int $daysAgo = 10, array $order = []): void
    {
        $createdAt = now()->subDays($daysAgo);

        OrderItem::factory()->create([
            'order_id' => Order::factory()->paid()->create(['created_at' => $createdAt, 'paid_at' => $createdAt, ...$order])->id,
            'variant_id' => $product->variants()->firstOrFail()->id,
            'product_name' => $product->name,
            'qty' => $qty,
        ]);
    }

    /**
     * O passo 1 agendado e enviado a uma inscricao nova; devolve-a.
     */
    private function welcomed(string $email): NewsletterSubscription
    {
        $subscription = $this->subscription($email);
        $this->assertSame(1, $this->scan());
        $this->deliver();
        $this->assertSame(OutboundEmail::STATUS_SENT, OutboundEmail::query()->where('kind', 'newsletter_welcome_1')->where('email', $email)->sole()->status);

        return $subscription;
    }

    public function test_only_v2_subscriptions_with_news_are_due(): void
    {
        $this->travel(1)->hours();

        $all = $this->subscription('ana@exemplo.pt');
        $news = $this->subscription('noticias@exemplo.pt', 30, ['topics' => [NewsletterTopics::NEWS]]);
        // Sem as novidades, nada.
        $this->subscription('promos@exemplo.pt', 30, ['topics' => [NewsletterTopics::MONTHLY, NewsletterTopics::PROMOS]]);
        // Uma inscricao v1 so aceitou o resumo mensal: nunca recebe a serie.
        NewsletterSubscription::factory()->legacy()->create(['email' => 'antigo@exemplo.pt', 'confirmed_at' => now()->subMinutes(30)]);
        // Por confirmar ou ja saiu: nunca.
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@exemplo.pt']);
        $this->subscription('saiu@exemplo.pt', 30, ['status' => NewsletterSubscription::STATUS_UNSUBSCRIBED, 'unsubscribed_at' => now()]);

        $this->assertSame($this->ids([$all, $news]), $this->dueIds());

        foreach ($this->automation()->due(CarbonImmutable::now()) as $candidate) {
            $this->assertSame('newsletter_subscription', $candidate->subjectType);
            $this->assertSame(NewsletterWelcomeAutomation::STEP_STORY, $candidate->step);
            $this->assertSame(EmailFamily::MARKETING, $candidate->family);

            if ($candidate->subjectId === $all->id) {
                $this->assertSame('ana@exemplo.pt', $candidate->email);
            }
        }

        $this->assertSame(2, $this->automations()->dueCount(NewsletterWelcomeAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(2, $this->scan());
        $this->assertSame(0, $this->scan());
        $this->assertSame(2, OutboundEmail::query()->where('kind', 'newsletter_welcome_1')->where('family', EmailFamily::MARKETING)->count());

        $this->deliver();
        Mail::assertSent(NewsletterWelcomeMail::class, 2);
        $this->assertSame([], Mail::sent(NewsletterWelcomeMail::class, fn (NewsletterWelcomeMail $mail): bool => $mail->hasTo('antigo@exemplo.pt'))->all());
    }

    public function test_subscriptions_confirmed_before_enabling_are_not_due(): void
    {
        // A automacao foi ligada as 10:00 (setUp).
        $this->subscription('antes@exemplo.pt', 1);
        $atEnabling = $this->subscription('na-hora@exemplo.pt');
        $this->travel(2)->days();
        $after = $this->subscription('depois@exemplo.pt');

        $this->assertSame($this->ids([$atEnabling, $after]), $this->dueIds());

        // Desligada e ligada outra vez: so contam as confirmadas desde a
        // ultima vez que foi ligada.
        $this->automations()->disable(NewsletterWelcomeAutomation::KEY, null);
        // Desligada, "se ligares agora" nao sai nenhuma: as que ja existem
        // ficaram de antes.
        $this->assertSame(0, $this->automations()->dueCount(NewsletterWelcomeAutomation::KEY, CarbonImmutable::now()));
        $this->travel(1)->hours();
        $this->automations()->enable(NewsletterWelcomeAutomation::KEY, null);
        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->scan());

        // Uma nova conta; e, passados 7 dias da confirmacao, ja nao.
        $this->travel(1)->minutes();
        $new = $this->subscription('nova@exemplo.pt');
        $this->assertSame([$new->id], $this->dueIds());
        $this->travelTo(now()->addDays(7)->addMinute());
        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->scan());
        $this->assertDatabaseCount('automation_runs', 0);
    }

    public function test_step_two_waits_four_days_after_step_one_was_sent(): void
    {
        $this->travel(1)->minutes();
        // Uma peca na montra: sem nenhuma, o passo 2 nao sai.
        $this->product('Vaso');
        $subscription = $this->subscription('ana@exemplo.pt');
        $this->assertSame(1, $this->scan());

        // O passo 1 ainda nao saiu (esta na fila): o passo 2 nao conta.
        $this->travel(5)->days();
        $this->assertSame([], $this->dueIds(NewsletterWelcomeAutomation::STEP_BEST_SELLERS));

        // Sai agora: os 4 dias contam daqui, e nao de quando foi agendado.
        $this->deliver();
        $first = OutboundEmail::query()->where('kind', 'newsletter_welcome_1')->sole();
        $this->assertSame(OutboundEmail::STATUS_SENT, $first->status);

        $this->travelTo(now()->addDays(4)->subMinute());
        $this->assertSame([], $this->dueIds(NewsletterWelcomeAutomation::STEP_BEST_SELLERS));
        $this->assertSame(0, $this->scan());

        $this->travel(2)->minutes();
        $this->assertSame([$subscription->id], $this->dueIds(NewsletterWelcomeAutomation::STEP_BEST_SELLERS));
        $this->assertSame(1, $this->scan());
        $this->assertSame(0, $this->scan());

        $second = OutboundEmail::query()->where('kind', 'newsletter_welcome_2')->sole();
        $this->assertSame(EmailFamily::MARKETING, $second->family);
        $this->assertSame(NewsletterTopics::NEWS, $second->topic);
        $this->assertSame(2, AutomationRun::query()->where('automation', NewsletterWelcomeAutomation::KEY)->where('subject_id', $subscription->id)->count());

        $this->deliver();
        Mail::assertSent(NewsletterWelcomeMail::class, fn (NewsletterWelcomeMail $mail): bool => $mail->hasTo('ana@exemplo.pt') && $mail->step === NewsletterWelcomeAutomation::STEP_BEST_SELLERS);
    }

    public function test_step_two_needs_step_one_to_have_gone_out_recently(): void
    {
        $this->travel(1)->minutes();
        // O passo 1 saltado (por exemplo, a supressao): nunca ha passo 2.
        $this->subscription('saltou@exemplo.pt');
        $this->scan();
        OutboundEmail::query()->where('email', 'saltou@exemplo.pt')->update(['status' => OutboundEmail::STATUS_SKIPPED, 'skip_reason' => GateDecision::REASON_SUPPRESSED]);
        // O passo 1 pode ter saido (`unknown`): conta pela reserva.
        $unknown = $this->subscription('incerto@exemplo.pt');
        $this->scan();
        OutboundEmail::query()->where('email', 'incerto@exemplo.pt')->update(['status' => OutboundEmail::STATUS_UNKNOWN, 'reserved_at' => now()]);

        $this->travelTo(now()->addDays(4)->addMinute());
        $this->assertSame([$unknown->id], $this->dueIds(NewsletterWelcomeAutomation::STEP_BEST_SELLERS));

        // Com a automacao parada muito tempo, a serie nao continua tarde: 7
        // dias depois do prazo, ja nao.
        $this->travel(7)->days();
        $this->assertSame([], $this->dueIds(NewsletterWelcomeAutomation::STEP_BEST_SELLERS));
    }

    /**
     * O que muda depois de o passo 2 estar agendado.
     *
     * @return array<string, array{0: Closure(NewsletterSubscription): void, 1: string}>
     */
    public static function reasonsToSkip(): array
    {
        return [
            'unsubscribed' => [
                fn (NewsletterSubscription $subscription) => $subscription->forceFill(['status' => NewsletterSubscription::STATUS_UNSUBSCRIBED, 'unsubscribed_at' => now()])->save(),
                GateDecision::REASON_NO_CONSENT,
            ],
            'dropped the news topic' => [
                fn (NewsletterSubscription $subscription) => $subscription->forceFill(['topics' => [NewsletterTopics::MONTHLY, NewsletterTopics::PROMOS]])->save(),
                GateDecision::REASON_NO_TOPIC,
            ],
        ];
    }

    /**
     * @param  Closure(NewsletterSubscription): void  $change
     */
    #[DataProvider('reasonsToSkip')]
    public function test_unsubscribing_or_dropping_news_skips_the_pending_step(Closure $change, string $reason): void
    {
        $this->travel(1)->minutes();
        $this->product('Vaso');
        $subscription = $this->welcomed('ana@exemplo.pt');

        $this->travelTo(now()->addDays(4)->addMinute());
        $this->assertSame(1, $this->scan());
        $run = AutomationRun::query()->where('step', NewsletterWelcomeAutomation::STEP_BEST_SELLERS)->sole();
        $this->assertTrue($this->automation()->stillApplies($run));

        $this->travel(5)->minutes();
        $change($subscription);
        $this->assertFalse($this->automation()->stillApplies($run));
        $this->assertFalse($this->automation()->stillApplies(AutomationRun::query()->where('step', NewsletterWelcomeAutomation::STEP_STORY)->sole()));
        $this->deliver();

        $row = OutboundEmail::query()->where('kind', 'newsletter_welcome_2')->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame($reason, $row->skip_reason);
        Mail::assertSent(NewsletterWelcomeMail::class, 1);
        Mail::assertSent(NewsletterWelcomeMail::class, fn (NewsletterWelcomeMail $mail): bool => $mail->step === NewsletterWelcomeAutomation::STEP_STORY);
    }

    public function test_step_two_with_no_product_in_the_store_does_not_go_out(): void
    {
        $this->travel(1)->minutes();
        $this->welcomed('ana@exemplo.pt');
        $this->travelTo(now()->addDays(4)->addMinute());
        $this->assertSame(1, $this->scan());
        $run = AutomationRun::query()->where('step', NewsletterWelcomeAutomation::STEP_BEST_SELLERS)->sole();

        // Sem nenhuma peca na montra, "os mais procurados" sairia vazio.
        $this->assertSame([], NewsletterWelcomeAutomation::products()['products']);
        $this->assertFalse($this->automation()->stillApplies($run));
        $this->deliver();

        $row = OutboundEmail::query()->where('kind', 'newsletter_welcome_2')->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertSent(NewsletterWelcomeMail::class, 1);
        Mail::assertNotSent(NewsletterWelcomeMail::class, fn (NewsletterWelcomeMail $mail): bool => $mail->step === NewsletterWelcomeAutomation::STEP_BEST_SELLERS);

        // O passo 1 nao precisa de pecas.
        $this->assertTrue($this->automation()->stillApplies(AutomationRun::query()->where('step', NewsletterWelcomeAutomation::STEP_STORY)->sole()));
    }

    public function test_dropping_news_before_step_two_keeps_it_from_being_due(): void
    {
        $this->travel(1)->minutes();
        $subscription = $this->welcomed('ana@exemplo.pt');
        $subscription->forceFill(['topics' => [NewsletterTopics::MONTHLY]])->save();

        $this->travelTo(now()->addDays(4)->addMinute());
        $this->assertSame([], $this->dueIds(NewsletterWelcomeAutomation::STEP_BEST_SELLERS));
        $this->assertSame(0, $this->scan());
    }

    public function test_rows_carry_the_news_topic_and_the_preferences_link(): void
    {
        $this->travel(1)->minutes();
        $best = $this->product('Vaso Geométrico');
        $this->sell($best, 3);

        $subscription = $this->welcomed('ana@exemplo.pt');
        $row = OutboundEmail::query()->where('kind', 'newsletter_welcome_1')->sole();
        $this->assertSame(EmailFamily::MARKETING, $row->family);
        $this->assertSame(NewsletterTopics::NEWS, $row->topic);

        $this->travelTo(now()->addDays(4)->addMinute());
        $this->assertSame(1, $this->scan());
        $this->deliver();
        $this->assertSame(NewsletterTopics::NEWS, OutboundEmail::query()->where('kind', 'newsletter_welcome_2')->sole()->topic);

        $unsubscribe = app(Subscriptions::class)->unsubscribeUrl($subscription);
        $preferences = app(Subscriptions::class)->preferencesUrl($subscription);

        /** @var array<int, NewsletterWelcomeMail> $sent */
        $sent = [];
        Mail::assertSent(NewsletterWelcomeMail::class, function (NewsletterWelcomeMail $mail) use (&$sent): bool {
            $sent[$mail->step] = $mail;

            return $mail->hasTo('ana@exemplo.pt');
        });
        $this->assertSame([1, 2], array_keys($sent));

        $sent[1]->assertHasSubject('Obrigado por te juntares à 12studio');
        $sent[2]->assertHasSubject('Algumas peças da 12studio');

        foreach ($sent as $step => $mail) {
            $headers = $mail->headers()->text;
            $this->assertSame(EmailFamily::MARKETING, $headers[EmailFamily::HEADER]);
            // O kind e o da classe nos dois passos; o template e que muda.
            $this->assertSame('newsletter_welcome', $headers[EmailFamily::KIND_HEADER]);
            $this->assertSame('<'.$unsubscribe.'>', $headers['List-Unsubscribe']);
            $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);

            ['html' => $html, 'text' => $text] = $this->renderMail($mail);
            $this->assertStringContainsString('Escolher os temas', $html);
            $this->assertStringContainsString(e($preferences), $html);
            $this->assertStringContainsString(e($unsubscribe), $html);
            $this->assertStringContainsString('Ver a loja', $text);

            foreach ([$html, $text] as $part) {
                // Sem precos, sem codigos e sem promessas.
                $this->assertStringNotContainsString('€', $part);
                $this->assertStringNotContainsStringIgnoringCase('desconto', $part);
                $this->assertStringNotContainsStringIgnoringCase('código', $part);
                $this->assertStringNotContainsString('por mês', $part);
            }
        }

        ['html' => $html, 'text' => $text] = $this->renderMail($sent[2]);
        $this->assertStringContainsString('Os mais procurados', $text);
        $this->assertStringContainsString('Vaso Geométrico', $html);
        $this->assertStringContainsString('https://loja.test/produtos/vaso-geometrico', $html);
        $this->assertStringNotContainsString('Vaso Geométrico', $this->renderMail($sent[1])['html']);
    }

    public function test_best_sellers_fall_back_to_newest_products(): void
    {
        // Sem produtos, nada (o email sai so com o botao da loja).
        $this->assertSame(['best_sellers' => false, 'products' => []], NewsletterWelcomeAutomation::products());

        $oldest = $this->product('Mais antigo', 50);
        $old = $this->product('Antigo', 40);
        $middle = $this->product('Do meio', 30);
        $newer = $this->product('Recente', 20);
        $newest = $this->product('Novissimo', 10);
        // Fora da montra: arquivado, ou sem nenhuma variante a venda.
        $archived = Product::factory()->archived()->create(['name' => 'Arquivado', 'created_at' => now()->subDay()]);
        Variant::factory()->for($archived)->create();
        $inactive = Product::factory()->create(['name' => 'Sem variantes', 'created_at' => now()->subDay()]);
        Variant::factory()->for($inactive)->create(['active' => false]);

        // Sem vendas: os 4 mais recentes da montra.
        $this->assertSame(
            ['best_sellers' => false, 'products' => array_map($this->card(...), [$newest, $newer, $middle, $old])],
            NewsletterWelcomeAutomation::products(),
        );

        // Vendas que nao contam: ha mais de 90 dias, canceladas, por pagar,
        // ou de um produto fora da montra.
        $this->sell($oldest, 30, 91);
        $this->sell($oldest, 30, 5, ['status' => 'cancelled']);
        $this->sell($oldest, 30, 5, ['status' => 'pending_payment', 'payment_status' => 'pending', 'paid_at' => null]);
        $this->sell($archived, 50);
        $this->assertFalse(NewsletterWelcomeAutomation::products()['best_sellers']);

        // Com vendas: so os vendidos, do mais vendido para o menos.
        $this->sell($old, 2);
        $this->sell($oldest, 3, 89);
        $this->sell($old, 2);
        $this->assertSame(
            ['best_sellers' => true, 'products' => array_map($this->card(...), [$old, $oldest])],
            NewsletterWelcomeAutomation::products(),
        );

        // No maximo 4.
        $this->sell($middle, 1);
        $this->sell($newer, 5);
        $this->sell($newest, 6);
        $this->assertSame(
            ['best_sellers' => true, 'products' => array_map($this->card(...), [$newest, $newer, $old, $oldest])],
            NewsletterWelcomeAutomation::products(),
        );
    }

    /** @return array{name: string, url: string} */
    private function card(Product $product): array
    {
        return ['name' => $product->name, 'url' => 'https://loja.test/produtos/'.$product->slug];
    }

    public function test_catalog_preview_and_starts_disabled(): void
    {
        $this->automations()->disable(NewsletterWelcomeAutomation::KEY, null);

        $automation = $this->automation();
        $this->assertSame('Boas-vindas da newsletter', $automation->label());
        $this->assertSame([EmailFamily::MARKETING], $automation->families());
        $this->assertSame(NewsletterTopics::NEWS, $automation->topicFor(EmailFamily::MARKETING));
        $this->assertSame(['newsletter_welcome_1', 'newsletter_welcome_2'], $automation->templateKeys());
        $this->assertSame('newsletter_welcome_2', $automation->templateKey(NewsletterWelcomeAutomation::STEP_BEST_SELLERS));
        $this->assertSame(NewsletterWelcomeAutomation::class, collect(Automations::AUTOMATIONS)->last());

        foreach (['newsletter_welcome_1' => 'A história da 12studio', 'newsletter_welcome_2' => 'Os mais procurados'] as $key => $label) {
            $definition = TemplateCatalog::get($key);
            $this->assertSame($label, $definition->label);
            $this->assertSame(EmailFamily::MARKETING, $definition->family);
            $this->assertSame(['marca'], array_keys($definition->variables));
            $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
            $this->assertSame(['default' => 'Normal'], TemplatePreview::variants($key));
        }

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.marketing.automations.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('automations.11.key', NewsletterWelcomeAutomation::KEY)
                ->where('automations.11.enabled', false)
                ->etc());

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'newsletter_welcome_1']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Obrigado por te juntares à 12studio'))
            ->getContent();
        $this->assertStringContainsString('Ver a loja', $html);
        $this->assertStringNotContainsString('signature=', $html);

        // Sem produtos na loja, a pre-visualizacao do passo 2 usa pecas de exemplo.
        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'newsletter_welcome_2']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->getContent();
        $this->assertStringContainsString('Vaso Geométrico', $html);
        $this->assertStringNotContainsString('signature=', $html);
        $this->assertDatabaseCount('products', 0);
    }
}
