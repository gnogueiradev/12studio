<?php

namespace Tests\Feature\Admin;

use App\Models\SiteDailyCount;
use App\Models\User;
use App\Stats\DailyCounter;
use App\Stats\VisitStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A pagina "Visitas" do backoffice e os dois interruptores (so o dono).
 */
class VisitsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-15 12:30:00');
    }

    private function confirmed(User $user): static
    {
        return $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    }

    public function test_qualquer_admin_ve_a_pagina_e_so_o_dono_a_pode_mexer(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.marketing.stats'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/marketing/estatisticas')
                ->where('canToggle', false)
                ->where('days', 30)
                ->has('report.days', 30)
                ->has('report.funnel'));

        $this->actingAs(User::factory()->owner()->create())
            ->get(route('admin.marketing.stats'))
            ->assertInertia(fn (Assert $page) => $page->where('canToggle', true));
    }

    public function test_a_producao_e_os_visitantes_nao_veem_a_pagina(): void
    {
        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.marketing.stats'))
            ->assertForbidden();

        auth()->logout();

        $this->get(route('admin.marketing.stats'))->assertRedirect(route('login'));
    }

    public function test_o_intervalo_vem_do_query_param_dias(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.marketing.stats', ['dias' => 7]))
            ->assertInertia(fn (Assert $page) => $page->where('days', 7)->has('report.days', 7));

        $this->actingAs($admin)
            ->get(route('admin.marketing.stats', ['dias' => 45]))
            ->assertInertia(fn (Assert $page) => $page->where('days', 30)->has('report.days', 30));
    }

    public function test_so_o_dono_liga_a_contagem_e_com_a_password_confirmada(): void
    {
        $stats = app(VisitStats::class);

        $this->actingAs(User::factory()->owner()->create())
            ->post(route('admin.marketing.stats.counting'), ['enabled' => true])
            ->assertRedirect(route('password.confirm'));
        $this->assertFalse($stats->countingEnabled());

        $this->confirmed(User::factory()->admin()->create())
            ->post(route('admin.marketing.stats.counting'), ['enabled' => true])
            ->assertForbidden();
        $this->assertFalse($stats->countingEnabled());

        $owner = User::factory()->owner()->create();

        $this->confirmed($owner)
            ->post(route('admin.marketing.stats.counting'), ['enabled' => true])
            ->assertRedirect(route('admin.marketing.stats'));
        $this->assertTrue($stats->countingEnabled());

        $this->confirmed($owner)
            ->post(route('admin.marketing.stats.counting'), [])
            ->assertSessionHasErrors('enabled');
    }

    public function test_so_o_dono_liga_o_percurso_e_desligar_a_contagem_desliga_os_dois(): void
    {
        $stats = app(VisitStats::class);
        $stats->enableCounting();

        $this->confirmed(User::factory()->admin()->create())
            ->post(route('admin.marketing.stats.journeys'), ['enabled' => true])
            ->assertForbidden();
        $this->assertFalse($stats->journeysEnabled());

        $owner = User::factory()->owner()->create();

        $this->confirmed($owner)
            ->post(route('admin.marketing.stats.journeys'), ['enabled' => true])
            ->assertRedirect(route('admin.marketing.stats'));
        $this->assertTrue($stats->journeysEnabled());

        $this->confirmed($owner)
            ->post(route('admin.marketing.stats.counting'), ['enabled' => false])
            ->assertRedirect(route('admin.marketing.stats'));
        $this->assertFalse($stats->countingEnabled());
        $this->assertFalse($stats->journeysEnabled());
    }

    public function test_ligar_o_percurso_sem_a_contagem_e_um_erro_de_validacao(): void
    {
        $stats = app(VisitStats::class);
        $owner = User::factory()->owner()->create();

        $this->confirmed($owner)
            ->from(route('admin.marketing.stats'))
            ->post(route('admin.marketing.stats.journeys'), ['enabled' => true])
            ->assertRedirect(route('admin.marketing.stats'))
            ->assertSessionHasErrors('enabled');
        $this->assertFalse($stats->journeysEnabled());

        $this->confirmed($owner)
            ->postJson(route('admin.marketing.stats.journeys'), ['enabled' => true])
            ->assertUnprocessable();

        // Desligar o percurso nunca e erro.
        $this->confirmed($owner)
            ->post(route('admin.marketing.stats.journeys'), ['enabled' => false])
            ->assertSessionHasNoErrors();
    }

    public function test_com_a_contagem_desligada_e_historico_a_pagina_traz_enabled_false_e_since(): void
    {
        SiteDailyCount::query()->create([
            'day' => '2026-11-20',
            'metric' => DailyCounter::ENTRY,
            'dimension' => '',
            'value' => '',
            'count' => 3,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.marketing.stats'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('report.enabled', false)
                ->where('report.since', '2026-11-20')
                ->where('report.funnel.entries', 3));
    }

    public function test_o_painel_traz_os_numeros_das_visitas(): void
    {
        app(VisitStats::class)->enableCounting();
        SiteDailyCount::query()->create([
            'day' => '2026-12-15',
            'metric' => DailyCounter::ENTRY,
            'dimension' => '',
            'value' => '',
            'count' => 4,
        ]);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('visits.enabled', true)
                ->where('visits.entriesToday', 4)
                ->where('visits.entriesYesterdaySameHour', 0)
                ->where('visits.online.total', 0)
                ->where('visits.online.product', 0));
    }

    public function test_a_pagina_traz_o_bloco_agora_e_recarrega_so_esse(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->entriesToday(6);

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.marketing.stats'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('live.enabled', true)
                ->where('live.entriesToday', 6)
                ->where('live.online', ['total' => 0, 'product' => 0])
                ->reloadOnly('live', fn (Assert $reload) => $reload
                    ->missing('report')
                    ->missing('days')
                    ->where('live.entriesToday', 6)));
    }

    public function test_recarregar_so_o_agora_nao_corre_o_relatorio_do_periodo(): void
    {
        app(VisitStats::class)->enableCounting();
        $this->entriesToday(2);
        $admin = User::factory()->admin()->create();

        $queries = $this->partialQueries($admin, route('admin.marketing.stats'), 'admin/marketing/estatisticas', 'live');

        // O relatorio do periodo e o unico que le a amostra do percurso.
        $this->assertSame([], array_values(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'site_visit_hits'))));
    }

    public function test_recarregar_so_as_visitas_do_painel_nao_le_as_encomendas_nem_o_stock(): void
    {
        app(VisitStats::class)->enableCounting();
        $admin = User::factory()->admin()->create();

        $queries = $this->partialQueries($admin, route('admin.dashboard'), 'admin/dashboard', 'visits');

        $this->assertSame([], array_values(array_filter(
            $queries,
            fn (string $sql): bool => str_contains($sql, '"orders"') || str_contains($sql, '"variants"') || str_contains($sql, '"order_items"'),
        )));
    }

    private function entriesToday(int $count): void
    {
        SiteDailyCount::query()->create([
            'day' => '2026-12-15',
            'metric' => DailyCounter::ENTRY,
            'dimension' => '',
            'value' => '',
            'count' => $count,
        ]);
    }

    /**
     * Um recarregamento parcial do Inertia (o que o usePoll faz) e as queries
     * que correu.
     *
     * @return list<string>
     */
    private function partialQueries(User $user, string $url, string $component, string $only): array
    {
        $this->actingAs($user);
        // A versao dos assets que a app calcula (senao o Inertia responde 409).
        $version = (string) $this->get($url)->viewData('page')['version'];
        DB::enableQueryLog();

        $this->get($url, [
            'X-Inertia' => 'true',
            'X-Inertia-Version' => $version,
            'X-Inertia-Partial-Component' => $component,
            'X-Inertia-Partial-Data' => $only,
        ])->assertOk()->assertJsonPath('props.'.$only.'.enabled', true);

        $queries = array_map(fn (array $query): string => $query['query'], DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    }
}
