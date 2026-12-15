<?php

namespace Tests\Feature;

use App\Models\User;
use App\Stats\VisitStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_login_page()
    {
        $response = $this->get(route('dashboard'));
        $response->assertRedirect(route('login'));
    }

    public function test_authenticated_users_can_visit_the_dashboard()
    {
        $user = User::factory()->admin()->create();
        $this->actingAs($user);

        $response = $this->get(route('dashboard'));
        $response->assertOk();
    }

    public function test_uma_falha_nas_visitas_nao_parte_o_painel_e_conta_como_zeros()
    {
        Exceptions::fake();
        app(VisitStats::class)->enableCounting();
        // Sem a tabela dos contadores, o VisitReport rebenta a ler.
        Schema::drop('site_daily_counts');

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/dashboard')
                ->where('visits.enabled', true)
                ->where('visits.since', null)
                ->where('visits.online', ['total' => 0, 'product' => 0])
                ->where('visits.entriesToday', 0)
                ->where('visits.entriesYesterdaySameHour', 0));

        Exceptions::assertReported(fn (RuntimeException $e): bool => $e->getMessage() === 'Visitas por ler: QueryException');
    }
}
