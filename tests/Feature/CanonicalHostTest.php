<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Em producao, o gemeo www do dominio do APP_URL volta para ele com 301: o
 * mesmo site em dois hosts dividia-o no Google (verificacao de SEO de
 * 2026-12-11).
 */
class CanonicalHostTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://loja.example', 'security.force_https' => true]);

        Route::get('_test/host', fn () => 'ok');
        Route::post('_test/host', fn () => 'ok');
    }

    private function inProduction(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
    }

    public function test_www_goes_to_the_app_url_host_with_a_301(): void
    {
        $this->inProduction();

        $this->get('https://www.loja.example/_test/host?a=1')
            ->assertStatus(301)
            ->assertRedirect('https://loja.example/_test/host?a=1');
    }

    public function test_plain_http_on_www_is_a_single_hop_to_https(): void
    {
        $this->inProduction();

        $this->get('http://www.loja.example/_test/host')
            ->assertStatus(301)
            ->assertRedirect('https://loja.example/_test/host');
    }

    public function test_the_app_url_host_is_served(): void
    {
        $this->inProduction();

        $this->get('https://loja.example/_test/host')->assertOk();
    }

    /**
     * Um POST no www (um webhook mal configurado) segue: o Stripe e a Etsy
     * nao seguem redirects.
     */
    public function test_a_post_on_www_is_left_alone(): void
    {
        $this->inProduction();

        $this->withoutMiddleware(PreventRequestForgery::class)
            ->post('https://www.loja.example/_test/host')
            ->assertOk();
    }

    public function test_an_app_url_with_www_takes_the_bare_domain_to_it(): void
    {
        $this->inProduction();
        config(['app.url' => 'https://www.loja.example']);

        $this->get('https://loja.example/_test/host')
            ->assertStatus(301)
            ->assertRedirect('https://www.loja.example/_test/host');
    }

    public function test_other_subdomains_and_environments_are_left_alone(): void
    {
        $this->inProduction();
        $this->get('https://admin.loja.example/_test/host')->assertOk();

        $this->app->detectEnvironment(fn (): string => 'local');
        $this->get('https://www.loja.example/_test/host')->assertOk();
    }
}
