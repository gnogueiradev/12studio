<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ComingSoonTest extends TestCase
{
    use RefreshDatabase;

    public function test_closed_store_shows_the_landing(): void
    {
        config(['access.store_open' => false]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('coming-soon')
                ->missing('page'));
    }

    /**
     * Enquanto a loja esta fechada, a "em breve" e a unica pagina que o Google
     * ve: leva titulo, descricao, canonical e a marca em JSON-LD.
     */
    public function test_the_landing_carries_its_seo(): void
    {
        config(['access.store_open' => false]);

        $html = $this->get('/')
            ->assertInertia(fn (Assert $page) => $page->where('title', 'Peças impressas em 3D, feitas em Portugal'))
            ->getContent();

        $this->assertStringContainsString('<meta name="description" content="Peças impressas em 3D, feitas em Portugal: decoração', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.url('/').'">', $html);
        $this->assertStringContainsString('<meta property="og:title" content="Peças impressas em 3D, feitas em Portugal - ', $html);
        $this->assertStringContainsString('"@type":"OnlineStore"', $html);
        $this->assertStringContainsString('"@type":"WebSite"', $html);
        $this->assertStringNotContainsString('name="robots"', $html);
    }

    /**
     * O texto da "em breve" so existe em portugues: em /en o canonical e o da
     * raiz e nao ha hreflang a dizer que ha uma versao inglesa.
     */
    public function test_the_landing_in_another_language_points_to_the_root(): void
    {
        config(['access.store_open' => false]);

        $html = $this->get('/en')->assertOk()->getContent();

        $this->assertStringContainsString('<link rel="canonical" href="'.url('/').'">', $html);
        $this->assertStringNotContainsString('hreflang=', $html);
        $this->assertStringContainsString('<meta property="og:locale" content="pt_PT">', $html);
    }

    public function test_open_store_shows_the_montra(): void
    {
        config(['access.store_open' => true]);

        $this->get(route('home'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/page')
                ->has('page.blocks'));
    }
}
