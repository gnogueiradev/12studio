<?php

namespace Tests\Feature\Store;

use App\Marketing\ViewTracking;
use App\Models\CookieConsentLog;
use App\Stats\VisitStats;
use App\Store\CookieConsent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O aviso de cookies da montra: o que o StoreLayout recebe, a gravacao da
 * escolha (cookie + registo de prova) e quando o aviso volta.
 */
class CookieConsentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->travelTo('2026-12-15 12:00:00');
    }

    /**
     * @param  list<string>  $categories
     * @param  list<string>  $offered
     */
    private function withConsent(array $categories, array $offered = ['media'], ?int $at = null, int $version = CookieConsent::VERSION, ?string $id = null): static
    {
        return $this->withCookie(CookieConsent::COOKIE, (string) json_encode([
            'v' => $version,
            'id' => $id ?? (string) Str::uuid(),
            'c' => $categories,
            'o' => $offered,
            't' => $at ?? now()->timestamp,
        ]));
    }

    /** @return array{v: int, id: string, c: list<string>, o: list<string>, t: int} */
    private function savedCookie(TestResponse $response): array
    {
        $cookie = $response->getCookie(CookieConsent::COOKIE);
        $this->assertNotNull($cookie);

        /** @var array{v: int, id: string, c: list<string>, o: list<string>, t: int} */
        return json_decode((string) $cookie->getValue(), true);
    }

    public function test_a_first_visit_has_not_decided_and_only_media_is_offered(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.cookies', [
                'decided' => false,
                'categories' => [],
                'offered' => ['media'],
            ]));
    }

    public function test_personalization_is_offered_only_with_view_tracking_on(): void
    {
        app(ViewTracking::class)->enable();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.cookies.offered', ['media', 'personalization']));
    }

    public function test_accepting_all_sets_the_cookie_and_records_the_proof(): void
    {
        $response = $this->postJson(route('store.cookies'), ['categories' => ['media'], 'action' => 'accept_all'])
            ->assertOk()
            ->assertExactJson(['decided' => true, 'categories' => ['media'], 'offered' => ['media']]);

        $cookie = $response->getCookie(CookieConsent::COOKIE);
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertSame(now()->addDays(CookieConsent::DAYS)->timestamp, $cookie->getExpiresTime());

        $saved = $this->savedCookie($response);
        $this->assertSame(['media'], $saved['c']);

        $log = CookieConsentLog::query()->sole();
        $this->assertSame($saved['id'], $log->consent_id);
        $this->assertSame(['media'], $log->categories);
        $this->assertSame(['media'], $log->offered);
        $this->assertSame('accept_all', $log->action);
        $this->assertSame(CookieConsent::VERSION, $log->version);
    }

    public function test_the_choice_endpoint_is_limited_per_ipv6_64_and_per_day(): void
    {
        // Cada escolha grava uma linha: vinte por minuto pela /64 inteira,
        // nao por endereco (rodar o fim do IPv6 nao abre uma quota nova).
        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => sprintf('2001:db8:1:2::%x', $i)])
                ->postJson(route('store.cookies'), ['categories' => [], 'action' => 'reject_all'])->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::ff'])
            ->postJson(route('store.cookies'), ['categories' => [], 'action' => 'reject_all'])->assertTooManyRequests();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])
            ->postJson(route('store.cookies'), ['categories' => [], 'action' => 'reject_all'])->assertOk();

        // E um teto por dia: 200 pela mesma /64, mesmo a 20 por minuto.
        for ($i = 21; $i <= 200; $i++) {
            if ($i % 20 === 1) {
                $this->travel(61)->seconds();
            }

            $this->withServerVariables(['REMOTE_ADDR' => sprintf('2001:db8:1:2::%x', $i)])
                ->postJson(route('store.cookies'), ['categories' => [], 'action' => 'reject_all'])->assertOk();
        }

        $this->travel(61)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::abcd'])
            ->postJson(route('store.cookies'), ['categories' => [], 'action' => 'reject_all'])->assertTooManyRequests();
        $this->assertSame(201, CookieConsentLog::query()->count());
    }

    public function test_the_choice_is_remembered_on_the_next_page(): void
    {
        $this->withConsent(['media'])->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.cookies.decided', true)
            ->where('storefront.cookies.categories', ['media']));
    }

    public function test_rejecting_is_a_decision_too(): void
    {
        $response = $this->postJson(route('store.cookies'), ['categories' => [], 'action' => 'reject_all'])
            ->assertOk()
            ->assertJsonPath('categories', []);

        $this->assertSame([], $this->savedCookie($response)['c']);
        $this->assertSame('reject_all', CookieConsentLog::query()->sole()->action);

        $this->withConsent([])->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.cookies.decided', true)
            ->where('storefront.cookies.categories', []));
    }

    public function test_changing_your_mind_keeps_the_same_consent_id(): void
    {
        $id = (string) Str::uuid();

        // O postJson dos testes so leva cookies com withCredentials(); o
        // fetch do browser leva-os sempre na mesma origem.
        $response = $this->withConsent(['media'], id: $id)
            ->withCredentials()
            ->postJson(route('store.cookies'), ['categories' => [], 'action' => 'custom'])
            ->assertOk();

        $this->assertSame($id, $this->savedCookie($response)['id']);
        $this->assertSame($id, CookieConsentLog::query()->sole()->consent_id);
    }

    public function test_only_offered_categories_and_known_actions_are_accepted(): void
    {
        // Uma categoria que nao existe, uma que a loja nao oferece (o
        // registo das visitas esta desligado) e uma acao inventada.
        $this->postJson(route('store.cookies'), ['categories' => ['marketing'], 'action' => 'custom'])
            ->assertUnprocessable();
        $this->postJson(route('store.cookies'), ['categories' => ['personalization'], 'action' => 'custom'])
            ->assertUnprocessable();
        $this->postJson(route('store.cookies'), ['categories' => ['media'], 'action' => 'tudo'])
            ->assertUnprocessable();
        $this->postJson(route('store.cookies'), ['action' => 'custom'])
            ->assertUnprocessable();

        $this->assertSame(0, CookieConsentLog::query()->count());
        app(ViewTracking::class)->enable();

        $this->postJson(route('store.cookies'), ['categories' => ['media', 'personalization'], 'action' => 'custom'])
            ->assertOk()
            ->assertJsonPath('categories', ['media', 'personalization']);
    }

    public function test_the_banner_comes_back_after_six_months_or_a_new_policy_version(): void
    {
        $this->withConsent(['media'], at: now()->subDays(CookieConsent::DAYS + 1)->timestamp)
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->where('storefront.cookies.decided', false)
                ->where('storefront.cookies.categories', []));

        $this->withConsent(['media'], version: CookieConsent::VERSION - 1)
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('storefront.cookies.decided', false));
    }

    public function test_a_new_category_asks_again_but_keeps_what_was_accepted(): void
    {
        app(ViewTracking::class)->enable();

        $this->withConsent(['media'], offered: ['media'])
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->where('storefront.cookies.decided', false)
                ->where('storefront.cookies.categories', ['media']));
    }

    public function test_estatisticas_so_se_oferece_com_o_percurso_ligado(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.cookies.offered', ['media']));

        app(VisitStats::class)->enableCounting();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.cookies.offered', ['media']));

        app(VisitStats::class)->enableJourneys();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.cookies.offered', ['media', 'statistics']));
    }

    public function test_categoria_nova_volta_a_mostrar_o_aviso(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();

        $this->withConsent(['media'], offered: ['media'])
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('storefront.cookies.decided', true));

        $stats->enableJourneys();

        $this->withConsent(['media'], offered: ['media'])
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->where('storefront.cookies.decided', false)
                ->where('storefront.cookies.categories', ['media']));
    }

    public function test_aceitar_estatisticas_fica_no_registo(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();
        $stats->enableJourneys();

        $response = $this->postJson(route('store.cookies'), ['categories' => ['statistics'], 'action' => 'custom'])->assertOk();

        $this->assertSame(['statistics'], $this->savedCookie($response)['c']);
        $log = CookieConsentLog::query()->firstOrFail();
        $this->assertSame(['statistics'], $log->categories);
        $this->assertSame(['media', 'statistics'], $log->offered);
    }

    public function test_estatisticas_recusada_com_o_percurso_desligado(): void
    {
        $this->postJson(route('store.cookies'), ['categories' => ['statistics'], 'action' => 'custom'])->assertStatus(422);
    }

    public function test_a_tampered_cookie_counts_as_no_choice(): void
    {
        $this->withCookie(CookieConsent::COOKIE, '{"v":1,"id":"nao-e-uuid","c":["media"],"o":["media"],"t":1}')
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('storefront.cookies.decided', false));
    }

    public function test_the_choice_endpoint_works_with_the_store_closed(): void
    {
        config(['access.store_open' => false]);

        $this->postJson(route('store.cookies'), ['categories' => [], 'action' => 'reject_all'])->assertOk();
    }

    public function test_records_are_pruned_after_three_years(): void
    {
        $old = CookieConsentLog::query()->create([
            'consent_id' => (string) Str::uuid(), 'version' => 1, 'categories' => [], 'offered' => ['media'],
            'action' => 'reject_all', 'created_at' => now()->subDays(CookieConsentLog::RETENTION_DAYS + 1),
        ]);
        $recent = CookieConsentLog::query()->create([
            'consent_id' => (string) Str::uuid(), 'version' => 1, 'categories' => ['media'], 'offered' => ['media'],
            'action' => 'accept_all', 'created_at' => now()->subDays(CookieConsentLog::RETENTION_DAYS - 1),
        ]);

        $this->artisan('model:prune', ['--model' => [CookieConsentLog::class]])->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);

        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));
        $this->assertStringContainsString('CookieConsentLog', (string) $event?->command);
    }
}
