<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Segunda ronda da revisao de seguranca de 2026-11-27: os limites que
 * faltavam a volta das contas da equipa.
 */
class StaffRateLimitsTest extends TestCase
{
    use RefreshDatabase;

    public function test_guessing_the_login_gate_is_throttled(): void
    {
        config(['access.login_secret' => 'segredo-de-teste-com-mais-de-32-caracteres']);

        for ($i = 0; $i < 10; $i++) {
            $this->get('/acesso/errado-'.$i)->assertNotFound();
        }

        $this->get('/acesso/errado-11')->assertTooManyRequests();
    }

    public function test_confirming_the_password_is_throttled(): void
    {
        // Com uma sessao roubada, a confirmacao era a ultima porta antes da
        // equipa, das chaves de API e do consentimento OAuth, e podia-se
        // tentar sem fim.
        $admin = User::factory()->admin()->create();

        for ($i = 0; $i < 5; $i++) {
            $this->actingAs($admin)->post('/user/confirm-password', ['password' => 'errada-'.$i]);
        }

        $this->actingAs($admin)->post('/user/confirm-password', ['password' => 'outra'])->assertTooManyRequests();
    }

    public function test_confirming_the_password_is_throttled_across_ips(): void
    {
        // So por conta+IP, quem rodasse IPs tinha mais 5 tentativas por
        // minuto em cada um (2.a ronda de 2026-12-10).
        $admin = User::factory()->admin()->create();

        for ($i = 1; $i <= 20; $i++) {
            $this->actingAs($admin)->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->post('/user/confirm-password', ['password' => 'errada-'.$i]);
        }

        $this->actingAs($admin)->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->post('/user/confirm-password', ['password' => 'outra'])
            ->assertTooManyRequests();
    }

    public function test_two_factor_codes_have_a_daily_cap(): void
    {
        // 5 por minuto sem tecto diario davam 7200 tentativas por dia a quem
        // ja tinha a password (2.a ronda de 2026-12-10).
        $admin = User::factory()->admin()->withTwoFactor()->create();

        for ($i = 0; $i < 30; $i++) {
            $this->travel(1)->minutes();
            $this->withSession(['login.id' => $admin->id, 'login.remember' => false])
                ->post('/two-factor-challenge', ['code' => '000000']);
        }

        $this->travel(1)->minutes();
        $this->withSession(['login.id' => $admin->id, 'login.remember' => false])
            ->post('/two-factor-challenge', ['code' => '000000'])
            ->assertTooManyRequests();
    }

    public function test_the_login_of_one_email_is_throttled_across_ips(): void
    {
        // O limite era email+IP: com muitos IPs, tentativas sem fim contra
        // a mesma conta.
        User::factory()->owner()->create(['email' => 'dono@example.com']);

        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->post('/login', ['email' => 'dono@example.com', 'password' => 'errada']);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->post('/login', ['email' => 'dono@example.com', 'password' => 'errada'])
            ->assertTooManyRequests();
    }

    public function test_passkey_attempts_are_throttled_per_ip_whatever_the_credential(): void
    {
        // A chave do limite levava o credential.id que o cliente manda: um
        // id novo por pedido e o limite nunca chegava.
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/passkeys/login', ['credential' => ['id' => 'cred-'.$i]]);
        }

        $this->postJson('/passkeys/login', ['credential' => ['id' => 'cred-novo']])->assertTooManyRequests();
    }
}
