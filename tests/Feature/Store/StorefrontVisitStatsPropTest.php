<?php

namespace Tests\Feature\Store;

use App\Models\User;
use App\Stats\VisitStats;
use App\Store\StorePage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A prop `storefront.visitStats.track`: o beacon so arranca para quem conta.
 * A equipa e a pre-visualizacao do editor ficam de fora aqui, porque o POST
 * /v nao tem sessao e nao as consegue distinguir.
 */
class StorefrontVisitStatsPropTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
    }

    public function test_nada_se_conta_com_a_contagem_desligada(): void
    {
        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.visitStats.track', false));
    }

    public function test_um_visitante_conta_com_a_contagem_ligada(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->get('/')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.visitStats.track', true));
    }

    public function test_a_equipa_com_sessao_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        $this->actingAs(User::factory()->admin()->create())
            ->get('/')
            ->assertInertia(fn (Assert $page) => $page
                ->where('storefront.visitStats.track', false));
    }

    public function test_a_pre_visualizacao_do_editor_nao_conta(): void
    {
        app(VisitStats::class)->enableCounting();

        Route::middleware(['web', 'store.shared'])->get('/_preview-prova', function (Request $request) {
            $request->attributes->set(StorePage::PREVIEW, true);

            return Inertia::render('store/page');
        });

        $this->get('/_preview-prova')->assertInertia(fn (Assert $page) => $page
            ->where('storefront.visitStats.track', false));
    }
}
