<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Em producao a loja so se serve em https: o ForceHttps manda o http para
 * https com 308, menos o health check em localhost.
 */
class ForceHttpsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['app.url' => 'https://loja.example', 'security.force_https' => true]);

        Route::get('_test/https', fn () => 'ok');
        Route::post('_test/https', fn () => 'ok');
    }

    private function inProduction(): void
    {
        $this->app->detectEnvironment(fn (): string => 'production');
    }

    public function test_plain_http_is_redirected_to_https_in_production(): void
    {
        $this->inProduction();

        $this->get('http://loja.example/_test/https?a=1')
            ->assertStatus(308)
            ->assertRedirect('https://loja.example/_test/https?a=1');
    }

    public function test_a_post_keeps_its_method_with_a_308(): void
    {
        $this->inProduction();

        $this->post('http://loja.example/_test/https')
            ->assertStatus(308)
            ->assertRedirect('https://loja.example/_test/https');
    }

    /**
     * O www ja nao serve de exemplo: o CanonicalHost manda-o para o dominio
     * sem www antes de o ForceHttps o ver (CanonicalHostTest).
     */
    public function test_a_subdomain_of_the_app_url_keeps_its_host(): void
    {
        $this->inProduction();

        $this->get('http://pt.loja.example/_test/https')
            ->assertRedirect('https://pt.loja.example/_test/https');
    }

    public function test_a_forged_host_is_sent_to_the_app_url_domain(): void
    {
        $this->inProduction();

        $this->get('http://atacante.example/_test/https')
            ->assertRedirect('https://loja.example/_test/https');
    }

    public function test_requests_through_the_tls_proxy_pass(): void
    {
        $this->inProduction();

        $this->get('http://loja.example/_test/https', ['X-Forwarded-Proto' => 'https'])
            ->assertOk();
    }

    public function test_the_localhost_health_check_is_not_redirected(): void
    {
        $this->inProduction();

        $this->get('http://localhost/up')->assertOk();
    }

    public function test_outside_production_nothing_changes(): void
    {
        $this->get('http://loja.example/_test/https')->assertOk();
    }

    public function test_the_emergency_switch_turns_it_off(): void
    {
        $this->inProduction();
        config(['security.force_https' => false]);

        $this->get('http://loja.example/_test/https')->assertOk();
    }
}
