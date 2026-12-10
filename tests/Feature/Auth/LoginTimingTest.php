<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10: o login so fazia o bcrypt a um email
 * da equipa. Um cliente, uma conta desativada ou um email inexistente
 * respondiam logo, e o tempo de resposta dizia quem era da equipa.
 *
 * Sem medir tempos (instaveis no CI): conta-se que ha sempre um Hash::check,
 * contra um hash do mesmo custo que as passwords da equipa.
 */
class LoginTimingTest extends TestCase
{
    use RefreshDatabase;

    /** Um HashManager que conta os check() e guarda os hashes comparados. */
    private HashManager $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        $this->hasher = new class($this->app) extends HashManager
        {
            /** @var array<int, string> */
            public array $checked = [];

            public function check(#[SensitiveParameter] $value, $hashedValue, array $options = []): bool
            {
                $this->checked[] = (string) $hashedValue;

                return parent::check($value, $hashedValue, $options);
            }
        };

        Hash::swap($this->hasher);
    }

    public function test_every_refused_login_still_runs_one_bcrypt_of_the_same_cost(): void
    {
        $staff = User::factory()->admin()->create(['email' => 'equipa@example.com']);
        User::factory()->create(['email' => 'cliente@example.com']);
        User::factory()->admin()->create(['email' => 'desativada@example.com', 'disabled_at' => now()]);

        $staffCost = password_get_info((string) $staff->password)['options']['cost'];

        foreach (['equipa@example.com', 'cliente@example.com', 'desativada@example.com', 'ninguem@example.com'] as $email) {
            $this->hasher->checked = [];

            $this->post(route('login.store'), ['email' => $email, 'password' => 'errada'])
                ->assertSessionHasErrors('email');
            $this->assertGuest('web');

            $this->assertCount(1, $this->hasher->checked, $email);
            $info = password_get_info($this->hasher->checked[0]);
            $this->assertSame('bcrypt', $info['algoName'], $email);
            $this->assertSame($staffCost, $info['options']['cost'], $email);
        }
    }

    public function test_the_right_password_still_lets_staff_in(): void
    {
        $staff = User::factory()->admin()->create(['email' => 'equipa@example.com', 'password' => 'a-certa-123']);

        $this->post(route('login.store'), ['email' => 'equipa@example.com', 'password' => 'a-certa-123']);

        $this->assertAuthenticatedAs($staff, 'web');
    }

    public function test_the_right_password_of_a_customer_still_fails(): void
    {
        User::factory()->create(['email' => 'cliente@example.com', 'password' => 'a-certa-123']);

        $this->post(route('login.store'), ['email' => 'cliente@example.com', 'password' => 'a-certa-123'])
            ->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }
}
