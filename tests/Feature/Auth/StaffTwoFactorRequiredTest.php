<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-11-27: o dono e os admins mexem em
 * encomendas, clientes, chaves de API e definicoes, e entravam so com a
 * password. Sem um segundo fator (codigo da app ou passkey) ficam presos na
 * pagina de Seguranca ate o ativarem. A equipa de producao fica de fora.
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

    public function test_an_admin_with_a_passkey_goes_in(): void
    {
        $admin = User::factory()->admin()->create();
        DB::table('passkeys')->insert([
            'user_id' => $admin->id,
            'name' => 'Portatil',
            'credential_id' => 'cred-1',
            'credential' => '{}',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($admin)->get('/admin')->assertOk();
    }

    public function test_an_admin_with_only_a_passkey_cannot_log_in_with_the_password(): void
    {
        $admin = User::factory()->admin()->create();
        $this->addPasskey($admin);

        // Um POST /login a serio: com actingAs() o buraco nao aparecia. O
        // Fortify so pede o segundo passo a quem tem codigo da app, por isso
        // a password sozinha abria o backoffice (2.a ronda de 2026-12-10).
        $this->post(route('login.store'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }

    public function test_production_staff_with_a_passkey_still_logs_in_with_the_password(): void
    {
        $staff = User::factory()->production()->create();
        $this->addPasskey($staff);

        $this->post(route('login.store'), [
            'email' => $staff->email,
            'password' => 'password',
        ]);

        $this->assertAuthenticatedAs($staff, 'web');
    }

    public function test_an_admin_with_the_app_code_is_asked_for_it_after_the_password(): void
    {
        $admin = User::factory()->admin()->withTwoFactor()->create();
        $this->addPasskey($admin);

        $this->post(route('login.store'), [
            'email' => $admin->email,
            'password' => 'password',
        ])->assertRedirect(route('two-factor.login'));

        $this->assertGuest('web');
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
}
