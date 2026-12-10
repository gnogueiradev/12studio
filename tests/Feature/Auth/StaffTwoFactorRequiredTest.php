<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-11-27: o dono e os admins mexem em
 * encomendas, clientes, chaves de API e definicoes, e entravam so com a
 * password. Sem o codigo da app confirmado ficam presos na pagina de
 * Seguranca ate o ativarem. A equipa de producao fica de fora.
 *
 * Revisao de seguranca de 2026-12-10: a passkey deixou de contar. O Fortify
 * so pede o desafio a quem tem o codigo da app, e um admin so com passkey
 * entrava pelo /login so com a password.
 *
 * Nos outros testes a regra esta desligada (phpunit.xml), para as factories
 * continuarem a criar admins sem 2FA.
 */
class StaffTwoFactorRequiredTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.staff_two_factor_required' => true]);
    }

    public function test_an_admin_without_a_second_factor_is_sent_to_the_security_page(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin')->assertRedirect(route('security.edit'));
        $this->actingAs($admin)->get('/admin/encomendas')->assertRedirect(route('security.edit'));
    }

    public function test_the_owner_without_a_second_factor_is_sent_to_the_security_page(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)->get('/admin/clientes')->assertRedirect(route('security.edit'));
    }

    public function test_an_admin_with_the_app_code_goes_in(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_a_passkey_alone_does_not_count_as_the_second_factor(): void
    {
        $admin = User::factory()->admin()->create();
        $this->addPasskey($admin);

        $this->actingAs($admin)->get('/admin')->assertRedirect(route('security.edit'));
        $this->actingAs($admin)->get('/admin/clientes')->assertRedirect(route('security.edit'));
    }

    public function test_an_admin_with_only_a_passkey_logging_in_with_the_password_lands_on_the_security_page(): void
    {
        $owner = User::factory()->owner()->create([
            'email' => 'dono@example.com',
            'password' => 'password-roubada-123',
        ]);
        $this->addPasskey($owner);

        $this->post('/login', ['email' => 'dono@example.com', 'password' => 'password-roubada-123'])
            ->assertRedirect();

        // Sem desafio (o Fortify so o pede a quem tem o codigo da app), mas
        // o backoffice fica fechado ate o ativar — e a pagina nao.
        $this->get('/admin')->assertRedirect(route('security.edit'));
        $this->get('/admin/clientes')->assertRedirect(route('security.edit'));
        $this->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk();
    }

    public function test_an_admin_with_the_app_code_and_a_passkey_gets_the_challenge(): void
    {
        $owner = User::factory()->owner()->withTwoFactor()->create([
            'email' => 'dono@example.com',
            'password' => 'password-roubada-123',
        ]);
        $this->addPasskey($owner);

        $this->post('/login', ['email' => 'dono@example.com', 'password' => 'password-roubada-123'])
            ->assertRedirect(route('two-factor.login'));
        $this->assertGuest('web');
        $this->get('/admin')->assertRedirect();
        $this->assertGuest('web');
    }

    public function test_an_admin_with_only_a_passkey_can_still_turn_on_the_app_code(): void
    {
        $admin = User::factory()->admin()->create();
        $this->addPasskey($admin);

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('two-factor.enable'))
            ->assertSessionHasNoErrors();
        $this->assertNotNull($admin->fresh()?->two_factor_secret);
    }

    public function test_an_admin_without_a_second_factor_can_still_set_it_up(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('security.edit'))
            ->assertOk();

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('two-factor.enable'))
            ->assertSessionHasNoErrors();
        $this->assertNotNull($admin->fresh()?->two_factor_secret);

        $this->actingAs($admin)->get(route('password.confirm'))->assertOk();
        $this->actingAs($admin)->post(route('logout'))->assertRedirect();
    }

    public function test_the_production_team_is_not_asked_for_a_second_factor(): void
    {
        $production = User::factory()->production()->create();

        $this->actingAs($production)->get('/admin/producao')->assertOk();
    }

    public function test_the_rule_can_be_switched_off(): void
    {
        config(['access.staff_two_factor_required' => false]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    private function addPasskey(User $user): void
    {
        DB::table('passkeys')->insert([
            'user_id' => $user->id,
            'name' => 'Portatil',
            'credential_id' => 'cred-'.$user->id,
            'credential' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
