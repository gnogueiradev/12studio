<?php

namespace Tests\Feature\Marketing;

use App\Email\Suppressions;
use App\Marketing\ViewTracking;
use App\Models\EmailSuppression;
use App\Models\Product;
use App\Models\ProductView;
use App\Models\User;
use App\Models\Variant;
use App\Store\CookieConsent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

/**
 * "Viu e nao comprou", a primeira peca: o interruptor do dono e o registo das
 * visitas a paginas de produto (so de clientes com sessao, so com o
 * interruptor ligado, sem cookies nem IP).
 */
class ViewTrackingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->travelTo('2026-12-15 12:00:00');

        // "Sugestões com base no que vês" aceite no aviso de cookies: sem
        // ela nada se regista (ver o teste sem consentimento).
        $this->withCookie(CookieConsent::COOKIE, (string) json_encode([
            'v' => CookieConsent::VERSION,
            'id' => (string) Str::uuid(),
            'c' => [CookieConsent::MEDIA, CookieConsent::PERSONALIZATION],
            'o' => [CookieConsent::MEDIA, CookieConsent::PERSONALIZATION],
            't' => now()->timestamp,
        ]));
    }

    private function confirmed(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    private function product(string $slug = 'vaso-ondas'): Product
    {
        $product = Product::factory()->create(['name' => 'Vaso Ondas', 'slug' => $slug]);
        Variant::factory()->for($product)->isDefault()->create(['price_cents' => 1500, 'stock' => 3]);

        return $product;
    }

    public function test_the_switch_is_born_off(): void
    {
        $this->assertFalse(app(ViewTracking::class)->enabled());
    }

    public function test_only_the_owner_can_switch_view_tracking_and_it_asks_for_the_password(): void
    {
        $tracking = app(ViewTracking::class);

        $this->actingAs(User::factory()->owner()->create())
            ->post(route('admin.marketing.view-tracking'), ['enabled' => true])
            ->assertRedirect(route('password.confirm'));
        $this->assertFalse($tracking->enabled());

        $this->confirmed(User::factory()->admin()->create())
            ->post(route('admin.marketing.view-tracking'), ['enabled' => true])
            ->assertForbidden();
        $this->assertFalse($tracking->enabled());

        $owner = User::factory()->owner()->create();
        $this->confirmed($owner)
            ->post(route('admin.marketing.view-tracking'), ['enabled' => true])
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertTrue($tracking->enabled());

        $this->confirmed($owner)
            ->get(route('admin.marketing.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('viewTracking', true)
                ->where('canToggle', true));

        $this->confirmed($owner)
            ->post(route('admin.marketing.view-tracking'), ['enabled' => false])
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertFalse($tracking->enabled());

        $this->confirmed($owner)
            ->post(route('admin.marketing.view-tracking'), [])
            ->assertSessionHasErrors('enabled');
    }

    public function test_nothing_is_recorded_while_the_switch_is_off(): void
    {
        $this->product();
        $ana = User::factory()->create();

        $this->actingAs($ana, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        $this->assertSame(0, ProductView::query()->count());
    }

    public function test_a_customer_view_is_recorded_and_each_visit_counts(): void
    {
        app(ViewTracking::class)->enable();
        $product = $this->product();
        $ana = User::factory()->create();

        $this->actingAs($ana, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        $view = ProductView::query()->sole();
        $this->assertSame($ana->id, $view->user_id);
        $this->assertSame($product->id, $view->product_id);
        $this->assertSame(1, $view->views);
        $this->assertSame(now()->toDateTimeString(), $view->first_viewed_at->toDateTimeString());

        $this->travel(2)->hours();
        $this->actingAs($ana, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        // Um upsert: a mesma linha, mais uma visita, a primeira data intacta.
        $view = ProductView::query()->sole();
        $this->assertSame(2, $view->views);
        $this->assertSame('2026-12-15 12:00:00', $view->first_viewed_at->toDateTimeString());
        $this->assertSame(now()->toDateTimeString(), $view->last_viewed_at->toDateTimeString());
    }

    public function test_nothing_is_recorded_without_the_cookie_consent(): void
    {
        app(ViewTracking::class)->enable();
        $this->product();
        $ana = User::factory()->create();

        // Sem cookie de consentimento, e com ele mas so com os videos.
        $this->defaultCookies = [];
        $this->actingAs($ana, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        $this->withCookie(CookieConsent::COOKIE, (string) json_encode([
            'v' => CookieConsent::VERSION, 'id' => (string) Str::uuid(), 'c' => [CookieConsent::MEDIA],
            'o' => [CookieConsent::MEDIA, CookieConsent::PERSONALIZATION], 't' => now()->timestamp,
        ]));
        $this->actingAs($ana, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        $this->assertSame(0, ProductView::query()->count());
    }

    public function test_guests_staff_and_missing_products_leave_no_trace(): void
    {
        app(ViewTracking::class)->enable();
        $this->product();
        $admin = User::factory()->admin()->create();
        $production = User::factory()->production()->create();

        $this->get('/produtos/vaso-ondas')->assertOk();
        $this->actingAs($admin)->get('/produtos/vaso-ondas')->assertOk();
        $this->actingAs($production, 'customer')->get('/produtos/vaso-ondas')->assertOk();
        Auth::guard('customer')->forgetUser();
        $this->actingAs(User::factory()->create(), 'customer')->get('/produtos/nao-existe')->assertNotFound();

        $this->assertSame(0, ProductView::query()->count());
    }

    public function test_a_customer_who_opted_out_or_was_erased_leaves_no_view(): void
    {
        app(ViewTracking::class)->enable();
        $this->product();

        $optedOut = User::factory()->create(['marketing_opt_out_at' => now()->subDay()]);
        $this->actingAs($optedOut, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        $erased = User::factory()->create(['email' => 'apagada@exemplo.pt']);
        app(Suppressions::class)->suppress('apagada@exemplo.pt', EmailSuppression::REASON_ERASURE);
        Auth::guard('customer')->forgetUser();
        $this->actingAs($erased, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        $this->assertSame(0, ProductView::query()->count());
    }

    public function test_a_disabled_account_leaves_no_view(): void
    {
        app(ViewTracking::class)->enable();
        $this->product();
        $disabled = User::factory()->disabled()->create();

        $this->actingAs($disabled, 'customer')->get('/produtos/vaso-ondas');

        $this->assertSame(0, ProductView::query()->count());
    }

    public function test_a_head_request_is_not_recorded(): void
    {
        app(ViewTracking::class)->enable();
        $this->product();

        $this->actingAs(User::factory()->create(), 'customer')->call('HEAD', '/produtos/vaso-ondas');

        $this->assertSame(0, ProductView::query()->count());
    }

    public function test_a_failing_recording_never_breaks_the_page_and_reports_only_the_class(): void
    {
        app(ViewTracking::class)->enable();
        $this->product();
        $ana = User::factory()->create(['email' => 'ana.segredo@exemplo.pt']);

        // A tabela some a meio: a pagina abre na mesma.
        Schema::drop('product_views');

        $reported = [];
        $this->app->make(ExceptionHandler::class)
            ->reportable(function (RuntimeException $exception) use (&$reported): void {
                $reported[] = $exception->getMessage();
            });

        $this->actingAs($ana, 'customer')->get('/produtos/vaso-ondas')->assertOk();

        $this->assertNotSame([], $reported);
        foreach ($reported as $message) {
            $this->assertStringNotContainsString('ana.segredo', $message);
            $this->assertStringNotContainsString('product_views', $message);
        }
    }

    public function test_views_older_than_90_days_are_pruned(): void
    {
        $product = $this->product();
        $ana = User::factory()->create();
        $old = ProductView::query()->create([
            'user_id' => $ana->id, 'product_id' => $product->id, 'views' => 3,
            'first_viewed_at' => now()->subDays(120), 'last_viewed_at' => now()->subDays(91),
        ]);
        $other = $this->product('outro');
        $recent = ProductView::query()->create([
            'user_id' => $ana->id, 'product_id' => $other->id, 'views' => 1,
            'first_viewed_at' => now()->subDays(100), 'last_viewed_at' => now()->subDays(89),
        ]);

        $this->artisan('model:prune', ['--model' => [ProductView::class]])->assertSuccessful();

        $this->assertNull(ProductView::query()->find($old->id));
        $this->assertNotNull(ProductView::query()->find($recent->id));
    }

    public function test_the_nightly_prune_includes_product_views(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('ProductView', (string) $event->command);
    }

    public function test_deleting_the_account_deletes_its_views(): void
    {
        $product = $this->product();
        $ana = User::factory()->create();
        ProductView::query()->create([
            'user_id' => $ana->id, 'product_id' => $product->id, 'views' => 1,
            'first_viewed_at' => now(), 'last_viewed_at' => now(),
        ]);

        $ana->delete();

        $this->assertSame(0, ProductView::query()->count());
    }
}
