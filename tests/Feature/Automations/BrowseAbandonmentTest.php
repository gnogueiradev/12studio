<?php

namespace Tests\Feature\Automations;

use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Automations\BrowseAbandonmentAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Locale\LocalizedEmails;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\BrowseAbandonmentMail;
use App\Marketing\ViewTracking;
use App\Models\Automation as AutomationState;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductTranslation;
use App\Models\ProductView;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterTopics;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\TestCase;

/**
 * "Viu e nao comprou": a um cliente com sessao que viu paginas de produto
 * entre 24 e 72 horas antes e nao comprou, um lembrete com ate 3 pecas.
 * Nasce desligada; sem carrinho recente, sem compra depois da primeira
 * visita, no maximo um a cada 30 dias por pessoa; a familia segue a regra
 * D1(a) do carrinho abandonado.
 */
class BrowseAbandonmentTest extends TestCase
{
    use ComparesMailFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        $this->fixMailEnvironment();
        Mail::fake();
        $this->automations()->enable(BrowseAbandonmentAutomation::KEY, null);
        app(ViewTracking::class)->enable();
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function automation(): BrowseAbandonmentAutomation
    {
        $automation = $this->automations()->get(BrowseAbandonmentAutomation::KEY);
        $this->assertInstanceOf(BrowseAbandonmentAutomation::class, $automation);

        return $automation;
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    /** Um produto a venda com uma variante ao preco dado. */
    private function product(string $name = 'Vaso Ondas', int $price = 1500): Product
    {
        $product = Product::factory()->create(['name' => $name]);
        Variant::factory()->for($product)->isDefault()->create(['price_cents' => $price, 'stock' => 5]);

        return $product;
    }

    /** Uma visita: a ultima ha `$lastHoursAgo` horas, a primeira ha `$firstHoursAgo`. */
    private function visit(User $user, Product $product, float $lastHoursAgo = 30, int $views = 1, ?float $firstHoursAgo = null): ProductView
    {
        return ProductView::query()->create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'views' => $views,
            'first_viewed_at' => now()->subMinutes((int) round(($firstHoursAgo ?? $lastHoursAgo) * 60)),
            'last_viewed_at' => now()->subMinutes((int) round($lastHoursAgo * 60)),
        ]);
    }

    /** Um cliente com uma visita a um produto novo. */
    private function viewer(string $email, float $hoursAgo = 30, string $name = 'Ana Silva'): User
    {
        $user = $this->customer($email, $name);
        $this->visit($user, $this->product('Peca '.$user->id), $hoursAgo);

        return $user;
    }

    /** Um cliente da base (CustomerBase), com a compra paga de ha um mes. */
    private function customer(string $email, string $name = 'Ana Silva'): User
    {
        $user = User::factory()->create(['email' => $email, 'name' => $name]);
        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $email,
            'status' => 'shipped',
            'created_at' => now()->subMonth(),
        ]);
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => null,
            'status' => 'completed',
            'marketing_opt_out' => false,
            'created_at' => now()->subMonth(),
        ]);

        return $user;
    }

    /** @return list<int> */
    private function dueIds(): array
    {
        return collect($this->automation()->due(CarbonImmutable::now()))
            ->map(fn (AutomationCandidate $candidate): int => $candidate->subjectId)
            ->sort()
            ->values()
            ->all();
    }

    public function test_it_is_registered_and_born_off(): void
    {
        $this->assertArrayHasKey(BrowseAbandonmentAutomation::KEY, $this->automations()->all());
        $this->assertSame('browse_abandonment', BrowseAbandonmentAutomation::KEY);
        $this->assertSame('Viu e não comprou', $this->automation()->label());
        $this->assertSame([EmailFamily::CUSTOMER, EmailFamily::MARKETING], $this->automation()->families());
        $this->assertSame(NewsletterTopics::REMINDERS, $this->automation()->topicFor(EmailFamily::MARKETING));
        $this->assertNull($this->automation()->topicFor(EmailFamily::CUSTOMER));

        // Sem ninguem a ligar: o estado (que o setUp ligou) apaga-se e nasce desligada.
        AutomationState::query()->where('key', BrowseAbandonmentAutomation::KEY)->delete();
        $this->assertFalse($this->automations()->enabled(BrowseAbandonmentAutomation::KEY));
    }

    public function test_a_disabled_automation_sends_nothing(): void
    {
        $this->viewer('ana@exemplo.pt');
        $this->automations()->disable(BrowseAbandonmentAutomation::KEY, null);

        $this->assertArrayNotHasKey(BrowseAbandonmentAutomation::KEY, $this->automations()->scan(CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $this->deliver();

        $this->assertSame(0, AutomationRun::query()->count());
        Mail::assertNothingOutgoing();
    }

    public function test_due_window_is_24_to_72_hours_after_the_last_view(): void
    {
        $inside = $this->viewer('ana@exemplo.pt', 30);
        $nearStart = $this->viewer('bruno@exemplo.pt', 24.25);
        $nearEnd = $this->viewer('carla@exemplo.pt', 71.5);

        $this->viewer('cedo@exemplo.pt', 23);
        $this->viewer('tarde@exemplo.pt', 73);

        $expected = collect([$inside, $nearStart, $nearEnd])->map(fn (User $user): int => $user->id)->sort()->values()->all();
        $this->assertSame($expected, $this->dueIds());

        foreach ($this->automation()->due(CarbonImmutable::now()) as $candidate) {
            $this->assertSame('user', $candidate->subjectType);
            $this->assertSame(now()->toDateTimeString(), $candidate->runAt->toDateTimeString());

            if ($candidate->subjectId === $inside->id) {
                $this->assertSame('ana@exemplo.pt', $candidate->email);
                $this->assertSame(EmailFamily::CUSTOMER, $candidate->family);
            }
        }

        // O varrimento agenda uma vez, corra as vezes que correr.
        $this->assertSame(3, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(0, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(3, AutomationRun::query()->where('automation', BrowseAbandonmentAutomation::KEY)->count());
        $this->assertSame(0, $this->automations()->dueCount(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
    }

    public function test_staff_disabled_and_emailless_accounts_are_left_out(): void
    {
        $ok = $this->viewer('ana@exemplo.pt');

        foreach ([
            User::factory()->admin()->create(['email' => 'admin@exemplo.pt']),
            User::factory()->production()->create(['email' => 'producao@exemplo.pt']),
            User::factory()->disabled()->create(['email' => 'desativado@exemplo.pt']),
            User::factory()->withoutEmail()->create(),
        ] as $user) {
            $this->visit($user, $this->product('Peca '.$user->id), 30);
        }

        $this->assertSame([$ok->id], $this->dueIds());
    }

    public function test_a_purchase_after_the_earliest_first_view_stops_it(): void
    {
        // A visita mais antiga (first_viewed_at) de dentro da janela e a de referencia.
        $paid = $this->viewer('paga@exemplo.pt', 30);
        Order::factory()->paid()->create(['user_id' => $paid->id, 'email' => 'paga@exemplo.pt', 'created_at' => now()->subHours(20)]);

        // Ficou a pagar no Multibanco, e a compra foi como convidado (so o email).
        $pending = $this->viewer('multibanco@exemplo.pt', 30);
        Order::factory()->create(['user_id' => $pending->id, 'email' => 'multibanco@exemplo.pt', 'status' => 'pending_payment', 'payment_status' => 'pending', 'created_at' => now()->subHours(20)]);
        $guest = $this->viewer('convidado@exemplo.pt', 30);
        Order::factory()->paid()->create(['user_id' => null, 'email' => 'Convidado@Exemplo.pt', 'created_at' => now()->subHours(20)]);

        // Antes da primeira visita nao conta (a compra de ha um mes de todos).
        // Uma encomenda cancelada sem pagamento tambem nao.
        $cancelled = $this->viewer('cancelada@exemplo.pt', 30);
        Order::factory()->create(['user_id' => $cancelled->id, 'email' => 'cancelada@exemplo.pt', 'status' => 'cancelled', 'payment_status' => 'failed', 'created_at' => now()->subHours(20)]);

        // Comprou depois da primeira visita mesmo que a ultima seja anterior a compra: a primeira e que conta.
        $early = $this->customer('cedo@exemplo.pt');
        $this->visit($early, $this->product('Peca cedo'), lastHoursAgo: 30, firstHoursAgo: 50);
        Order::factory()->paid()->create(['user_id' => $early->id, 'email' => 'cedo@exemplo.pt', 'created_at' => now()->subHours(45)]);

        $this->assertSame([$cancelled->id], $this->dueIds());
        $this->assertNotContains($paid->id, $this->dueIds());
        $this->assertNotContains($pending->id, $this->dueIds());
        $this->assertNotContains($guest->id, $this->dueIds());
    }

    public function test_a_recent_cart_with_items_stops_it(): void
    {
        $recent = $this->viewer('recente@exemplo.pt', 30);
        $cart = Cart::factory()->create(['user_id' => $recent->id, 'created_at' => now()->subHours(40), 'updated_at' => now()->subHours(40)]);
        CartItem::factory()->for($cart)->create(['updated_at' => now()->subHours(40)]);

        $old = $this->viewer('antigo@exemplo.pt', 30);
        $oldCart = Cart::factory()->create(['user_id' => $old->id, 'created_at' => now()->subHours(80), 'updated_at' => now()->subHours(80)]);
        CartItem::factory()->for($oldCart)->create(['updated_at' => now()->subHours(80)]);

        // Um carrinho vazio, ou de outra pessoa, nao conta.
        $empty = $this->viewer('vazio@exemplo.pt', 30);
        Cart::factory()->create(['user_id' => $empty->id, 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        $other = $this->viewer('outro@exemplo.pt', 30);
        $strangerCart = Cart::factory()->create(['user_id' => User::factory()->create()->id, 'created_at' => now()->subHours(2), 'updated_at' => now()->subHours(2)]);
        CartItem::factory()->for($strangerCart)->create(['updated_at' => now()->subHours(2)]);

        $this->assertSame(collect([$old, $empty, $other])->map(fn (User $user): int => $user->id)->sort()->values()->all(), $this->dueIds());
    }

    public function test_at_most_one_every_30_days_per_person(): void
    {
        $recent = $this->viewer('recente@exemplo.pt', 30);
        AutomationRun::factory()->create(['automation' => BrowseAbandonmentAutomation::KEY, 'subject_type' => 'user', 'subject_id' => $recent->id, 'step' => 1, 'email' => 'recente@exemplo.pt', 'created_at' => now()->subDays(20)]);

        $again = $this->viewer('outra-vez@exemplo.pt', 30);
        AutomationRun::factory()->create(['automation' => BrowseAbandonmentAutomation::KEY, 'subject_type' => 'user', 'subject_id' => $again->id, 'step' => 1, 'email' => 'outra-vez@exemplo.pt', 'created_at' => now()->subDays(31)]);

        // A corrida de outra automacao nao conta.
        $other = $this->viewer('luis@exemplo.pt', 30);
        AutomationRun::factory()->create(['automation' => 'abandoned_cart', 'email' => 'luis@exemplo.pt', 'created_at' => now()->subDay()]);

        $this->assertSame(collect([$again, $other])->map(fn (User $user): int => $user->id)->sort()->values()->all(), $this->dueIds());

        // A segunda corrida da mesma pessoa, 31 dias depois, nao choca com o indice unico.
        $this->assertSame(2, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(2, AutomationRun::query()->where('automation', BrowseAbandonmentAutomation::KEY)->where('subject_id', $again->id)->count());
    }

    public function test_the_same_person_is_reminded_again_after_30_days(): void
    {
        $user = $this->viewer('ana@exemplo.pt');
        $this->assertSame(1, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));

        $this->travel(29)->days();
        $this->visit($user, $this->product('Outra peca'), 30);
        $this->assertSame([], $this->dueIds());

        $this->travel(2)->days();
        $this->visit($user, $this->product('Mais uma peca'), 30);
        $this->assertSame([$user->id], $this->dueIds());
        $this->assertSame(1, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(2, AutomationRun::query()->where('automation', BrowseAbandonmentAutomation::KEY)->count());
    }

    public function test_candidate_selection_does_not_query_per_user(): void
    {
        foreach (range(1, 3) as $i) {
            $this->viewer("pessoa{$i}@exemplo.pt");
        }

        $few = $this->selectionQueries();
        $this->assertGreaterThan(0, $few);

        foreach (range(4, 12) as $i) {
            $this->viewer("pessoa{$i}@exemplo.pt");
        }

        // As visitas, as compras, os carrinhos e as corridas leem-se em lote:
        // o mesmo numero de consultas com 3 pessoas ou com 12.
        $this->assertSame($few, $this->selectionQueries());
    }

    /** As consultas do `due()` as visitas, encomendas, carrinhos e corridas (a familia, por pessoa, fica de fora). */
    private function selectionQueries(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->automation()->due(CarbonImmutable::now());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return collect($queries)
            ->filter(fn (array $query): bool => preg_match('/from "(product_views|carts|automation_runs)"|from "orders" where \(/', $query['query']) === 1)
            ->count();
    }

    public function test_only_sellable_products_count_at_most_three_ordered_by_views_then_recency(): void
    {
        $user = $this->customer('ana@exemplo.pt');
        $a = $this->product('Alfa');
        $b = $this->product('Beta');
        $c = $this->product('Gama');
        $d = $this->product('Delta');
        $e = $this->product('Epsilon');

        $this->visit($user, $a, lastHoursAgo: 40, views: 2);
        $this->visit($user, $b, lastHoursAgo: 30, views: 2);
        $this->visit($user, $c, lastHoursAgo: 50, views: 5);
        $this->visit($user, $d, lastHoursAgo: 25, views: 1);
        $this->visit($user, $e, lastHoursAgo: 26, views: 1);

        // Fora: arquivado, sem variante a venda, e uma visita fora da janela.
        $archived = Product::factory()->archived()->create(['name' => 'Arquivado']);
        Variant::factory()->for($archived)->create(['price_cents' => 1000]);
        $this->visit($user, $archived, 30, 9);
        $noVariant = Product::factory()->create(['name' => 'Sem variante']);
        Variant::factory()->for($noVariant)->create(['price_cents' => 1000, 'active' => false]);
        $this->visit($user, $noVariant, 30, 9);
        $outside = $this->product('Fora da janela');
        $this->visit($user, $outside, 5, 9);

        $this->assertSame([$user->id], $this->dueIds());
        $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now());

        $products = BrowseAbandonmentAutomation::productsFor($user, CarbonImmutable::now());
        // Gama (5), depois Beta e Alfa (2 cada, a mais recente primeiro).
        $this->assertSame(['Gama', 'Beta', 'Alfa'], collect($products)->pluck('product.name')->all());
    }

    public function test_a_user_whose_only_views_are_unsellable_is_not_a_candidate(): void
    {
        $user = $this->customer('ana@exemplo.pt');
        $archived = Product::factory()->archived()->create();
        Variant::factory()->for($archived)->create();
        $this->visit($user, $archived);
        $noVariant = Product::factory()->create();
        Variant::factory()->for($noVariant)->create(['active' => false]);
        $this->visit($user, $noVariant);

        $this->assertSame([], $this->dueIds());
    }

    public function test_with_view_tracking_off_nothing_is_due_or_sent(): void
    {
        $user = $this->viewer('ana@exemplo.pt');
        $this->assertSame([$user->id], $this->dueIds());

        // Desligado o registo, a automacao nao manda nada, mesmo ligada.
        app(ViewTracking::class)->disable();
        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $this->deliver();
        Mail::assertNothingOutgoing();

        // Uma corrida ja agendada tambem nao sai.
        app(ViewTracking::class)->enable();
        $this->assertSame(1, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->sole();
        $this->assertTrue($this->automation()->stillApplies($run));
        app(ViewTracking::class)->disable();
        $this->assertFalse($this->automation()->stillApplies($run));
        $this->deliver();
        Mail::assertNothingOutgoing();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, OutboundEmail::query()->sole()->status);
        // As visitas ficam: saem aos 90 dias, nao ao desligar.
        $this->assertSame(1, ProductView::query()->count());
    }

    public function test_an_opted_out_customer_with_a_reminders_subscription_gets_nothing(): void
    {
        $user = $this->viewer('ana@exemplo.pt');
        $user->forceFill(['marketing_opt_out_at' => now()->subDay()])->save();
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::REMINDERS])->create(['email' => 'ana@exemplo.pt']);

        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $this->deliver();
        Mail::assertNothingOutgoing();
    }

    public function test_family_follows_d1a_and_without_base_no_email(): void
    {
        $client = $this->viewer('cliente@exemplo.pt');
        $reader = $this->viewer('leitor@exemplo.pt');
        $this->removeBase($reader);
        NewsletterSubscription::factory()->create(['email' => 'leitor@exemplo.pt', 'topics' => NewsletterTopics::ALL]);
        $nobody = $this->viewer('ninguem@exemplo.pt');
        $this->removeBase($nobody);
        $unticked = $this->viewer('desmarcou@exemplo.pt');
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::MONTHLY, NewsletterTopics::NEWS])->create(['email' => 'desmarcou@exemplo.pt']);

        $families = collect($this->automation()->due(CarbonImmutable::now()))
            ->mapWithKeys(fn (AutomationCandidate $candidate): array => [$candidate->subjectId => $candidate->family])
            ->sortKeys()->all();
        $this->assertSame([
            $client->id => EmailFamily::CUSTOMER,
            $reader->id => EmailFamily::MARKETING,
            $nobody->id => null,
            $unticked->id => null,
        ], $families);

        $this->assertSame(2, $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->where('subject_id', $nobody->id)->sole();
        $this->assertSame(GateDecision::REASON_NO_BASE, $run->skip_reason);

        $this->deliver();
        Mail::assertSent(BrowseAbandonmentMail::class, 2);
        Mail::assertNotSent(BrowseAbandonmentMail::class, fn (BrowseAbandonmentMail $mail): bool => $mail->hasTo('desmarcou@exemplo.pt') || $mail->hasTo('ninguem@exemplo.pt'));

        // So o de marketing leva "Escolher os temas".
        Mail::assertSent(BrowseAbandonmentMail::class, fn (BrowseAbandonmentMail $mail): bool => $mail->hasTo('leitor@exemplo.pt') && str_contains($mail->render(), 'Escolher os temas'));
        Mail::assertSent(BrowseAbandonmentMail::class, fn (BrowseAbandonmentMail $mail): bool => $mail->hasTo('cliente@exemplo.pt') && ! str_contains($mail->render(), 'Escolher os temas'));
    }

    /** Tira a compra antiga que fazia dele um cliente da base. */
    private function removeBase(User $user): void
    {
        Checkout::query()->where('user_id', $user->id)->delete();
        Order::query()->where('user_id', $user->id)->delete();
    }

    public function test_the_email_shows_the_products_with_image_name_price_and_no_discount(): void
    {
        $user = $this->customer('cliente@exemplo.pt', 'Ana Silva');
        $vase = Product::factory()->create(['name' => 'Vaso Geométrico', 'slug' => 'vaso-geometrico']);
        Variant::factory()->for($vase)->isDefault()->create(['price_cents' => 1590]);
        Variant::factory()->for($vase)->create(['price_cents' => 2490]);
        ProductImage::factory()->primary()->create(['product_id' => $vase->id, 'path' => 'products/vaso.jpg']);
        $this->visit($user, $vase, 30, 3);

        $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now());
        $this->deliver();

        $mail = null;
        Mail::assertSent(BrowseAbandonmentMail::class, function (BrowseAbandonmentMail $sent) use (&$mail): bool {
            $mail = $sent;

            return $sent->hasTo('cliente@exemplo.pt');
        });
        $this->assertInstanceOf(BrowseAbandonmentMail::class, $mail);
        $mail->assertHasSubject('Ainda a pensar nisto?');

        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('Olá Ana Silva, vimos que estiveste a ver estas peças. Ficam aqui para quando quiseres voltar.', $part);
            $this->assertStringContainsString('Vaso Geométrico', $part);
            $this->assertStringContainsString('desde 15,90 €', $part);
            $this->assertStringContainsString('https://loja.test/produtos/vaso-geometrico', $part);
            $this->assertStringContainsString('Ver na loja', $part);
            $this->assertStringContainsString('/ofertas/sair/', $part);
            // Sem desconto nenhum.
            $this->assertStringNotContainsStringIgnoringCase('desconto', $part);
            $this->assertStringNotContainsStringIgnoringCase('código', $part);
        }

        $this->assertStringContainsString('<img', $html);
        $this->assertStringContainsString('https://loja.test/storage/products/vaso.jpg', $html);

        $headers = $mail->headers()->text;
        $this->assertSame(EmailFamily::CUSTOMER, $headers[EmailFamily::HEADER]);
        $this->assertSame('browse_abandonment', $headers[EmailFamily::KIND_HEADER]);
        $this->assertStringContainsString('/ofertas/sair/', $headers['List-Unsubscribe']);
    }

    public function test_the_email_goes_in_the_users_language_with_translated_names_and_prefixed_links(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
        app(LocalizedEmails::class)->enable();

        $user = $this->customer('ana@exemplo.pt');
        $user->forceFill(['locale' => 'en'])->save();
        $vase = Product::factory()->create(['name' => 'Vaso Geométrico', 'slug' => 'vaso-geometrico']);
        Variant::factory()->for($vase)->isDefault()->create(['price_cents' => 1590]);
        ProductTranslation::query()->create(['product_id' => $vase->id, 'locale' => 'en', 'name' => 'Geometric Vase']);
        $this->visit($user, $vase, 30);

        $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now());
        $this->assertSame('en', OutboundEmail::query()->sole()->locale);
        $this->deliver();

        $mail = null;
        Mail::assertSent(BrowseAbandonmentMail::class, function (BrowseAbandonmentMail $sent) use (&$mail): bool {
            $mail = $sent;

            return true;
        });
        $this->assertInstanceOf(BrowseAbandonmentMail::class, $mail);
        $this->assertSame('en', $mail->locale);
        $mail->assertHasSubject('Still thinking about it?');

        $html = (string) $mail->render();
        $this->assertStringContainsString('Geometric Vase', $html);
        $this->assertStringNotContainsString('Vaso Geométrico', $html);
        $this->assertStringContainsString('https://loja.test/en/produtos/vaso-geometrico', $html);
        $this->assertStringContainsString('from €15.90', $html);
        $this->assertStringContainsString('View in the shop', $html);
    }

    public function test_it_no_longer_applies_after_a_purchase_a_recent_cart_or_without_products(): void
    {
        $user = $this->viewer('ana@exemplo.pt');
        $this->automations()->scanOne(BrowseAbandonmentAutomation::KEY, CarbonImmutable::now());
        $run = AutomationRun::query()->sole();
        $this->assertTrue($this->automation()->stillApplies($run));

        // Uma compra depois (ainda por pagar no Multibanco tambem conta).
        $this->travel(10)->minutes();
        $order = Order::factory()->create(['user_id' => $user->id, 'email' => 'ana@exemplo.pt', 'status' => 'pending_payment', 'payment_status' => 'pending']);
        $this->assertFalse($this->automation()->stillApplies($run));
        $order->delete();
        $this->assertTrue($this->automation()->stillApplies($run));

        // Um carrinho com linhas mexido agora.
        $cart = Cart::factory()->create(['user_id' => $user->id]);
        CartItem::factory()->for($cart)->create();
        $this->assertFalse($this->automation()->stillApplies($run));
        $cart->delete();
        $this->assertTrue($this->automation()->stillApplies($run));

        // Tirou os lembretes.
        $subscription = NewsletterSubscription::factory()->withTopics([NewsletterTopics::MONTHLY])->create(['email' => 'ana@exemplo.pt']);
        $this->assertFalse($this->automation()->stillApplies($run));
        $subscription->delete();

        // Um produto que deixou de estar a venda: sem pecas, nao ha email.
        ProductView::query()->where('user_id', $user->id)->each(fn (ProductView $view) => $view->product()->update(['status' => 'archived']));
        $this->assertFalse($this->automation()->stillApplies($run));

        // A conta desativada.
        $user->forceFill(['disabled_at' => now()])->save();
        $this->assertFalse($this->automation()->stillApplies($run));

        $this->deliver();
        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_the_pt_mail_matches_its_fixture(): void
    {
        $user = (new User)->forceFill(['name' => 'Ana Silva', 'email' => 'cliente@exemplo.pt']);
        $mail = new BrowseAbandonmentMail(
            $user,
            [
                ['name' => 'Vaso Geométrico', 'url' => 'https://loja.test/produtos/vaso-geometrico', 'image' => 'https://loja.test/storage/products/vaso.jpg', 'price' => '15,90 €'],
                ['name' => 'Marcador de livro', 'url' => 'https://loja.test/produtos/marcador', 'image' => null, 'price' => '4,50 €'],
            ],
            EmailFamily::CUSTOMER,
            'https://loja.test',
            'https://loja.test/ofertas/sair/exemplo',
        );

        $this->assertMatchesMailFixture($mail, 'automations/browse-abandonment');
    }

    public function test_template_catalog_and_preview(): void
    {
        $definition = TemplateCatalog::get('browse_abandonment');
        $this->assertSame(['nome', 'marca'], array_keys($definition->variables));
        $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
        $this->assertSame(['browse_abandonment'], $this->automation()->templateKeys());
        $this->assertSame(['default' => 'Normal'], TemplatePreview::variants('browse_abandonment'));

        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'browse_abandonment']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Ainda a pensar nisto?'))
            ->getContent();

        $this->assertStringContainsString('vimos que estiveste a ver estas peças', $html);
        $this->assertStringContainsString('Ver na loja', $html);
        $this->assertStringNotContainsString('signature=', $html);
    }
}
