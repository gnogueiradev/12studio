<?php

namespace Tests\Feature\Admin;

use App\Email\Suppressions;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CartReminderConsent;
use App\Models\User;
use App\Shop\CartEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O pedido RGPD por email, no ecra de Clientes: exportar e apagar para um
 * email que nao e um Contacto (so um carrinho com o email e a prova).
 */
class PrivacyRequestTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return User::factory()->owner()->create();
    }

    private function cartWithEmail(string $email): Cart
    {
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->create();
        app(CartEmail::class)->remember($cart, $email, true, 'pt');

        return $cart->fresh();
    }

    public function test_pedido_rgpd_por_email_que_nao_e_contacto(): void
    {
        $cart = $this->cartWithEmail('visitante@exemplo.pt');
        $this->cartWithEmail('outra@exemplo.pt');
        $owner = $this->owner();

        Log::spy();

        $response = $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.clientes.privacy.export'), ['email' => ' Visitante@Exemplo.pt '])
            ->assertOk();

        $disposition = (string) $response->headers->get('Content-Disposition');
        $this->assertStringStartsWith('attachment;', $disposition);
        $this->assertStringNotContainsString('visitante', $disposition);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('visitante@exemplo.pt', $response->json('email'));
        $this->assertCount(1, $response->json('carts'));
        $this->assertCount(1, $response->json('reminder_consents'));
        $this->assertStringNotContainsString('outra@exemplo.pt', (string) $response->getContent());

        // Registado como o resto: so o hash e quem exportou.
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context === ['email_hash' => Suppressions::hash('visitante@exemplo.pt'), 'user_id' => $owner->id])->once();

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.clientes.privacy.erase'), ['email' => 'visitante@exemplo.pt'])
            ->assertRedirect(route('admin.clientes.index'));

        $this->assertNull($cart->fresh()->email);
        $this->assertSame(0, CartReminderConsent::query()->where('email', 'visitante@exemplo.pt')->count());
        $this->assertSame(1, CartReminderConsent::query()->where('email', 'outra@exemplo.pt')->count());

        // Idempotente: a segunda vez nao falha.
        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.clientes.privacy.erase'), ['email' => 'visitante@exemplo.pt'])
            ->assertRedirect(route('admin.clientes.index'));
    }

    public function test_pedido_rgpd_so_o_dono_com_palavra_passe(): void
    {
        $this->cartWithEmail('visitante@exemplo.pt');
        $export = route('admin.clientes.privacy.export');
        $erase = route('admin.clientes.privacy.erase');
        $body = ['email' => 'visitante@exemplo.pt'];

        $this->post($export, $body)->assertRedirect('/login');
        $this->post($erase, $body)->assertRedirect('/login');

        // O dono sem a password confirmada ha pouco: vai confirmar primeiro.
        $owner = $this->owner();
        $this->actingAs($owner)->post($export, $body)->assertRedirect(route('password.confirm'));
        $this->actingAs($owner)->post($erase, $body)->assertRedirect(route('password.confirm'));

        foreach ([User::factory()->admin()->create(), User::factory()->production()->create()] as $other) {
            foreach ([$export, $erase] as $url) {
                $this->actingAs($other)
                    ->withSession(['auth.password_confirmed_at' => time()])
                    ->post($url, $body)
                    ->assertForbidden();
            }
        }

        $this->assertSame(1, CartReminderConsent::query()->where('email', 'visitante@exemplo.pt')->count());

        // O email e obrigatorio e valido.
        foreach ([$export, $erase] as $url) {
            $this->actingAs($owner)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->post($url, ['email' => 'isto-nao-e-um-email'])
                ->assertSessionHasErrors('email');
            $this->actingAs($owner)
                ->withSession(['auth.password_confirmed_at' => time()])
                ->post($url, [])
                ->assertSessionHasErrors('email');
        }
    }

    public function test_o_email_nunca_vai_no_url(): void
    {
        foreach (['admin.clientes.privacy.export', 'admin.clientes.privacy.erase'] as $name) {
            $route = Route::getRoutes()->getByName($name);

            $this->assertNotNull($route);
            $this->assertSame(['POST'], $route->methods());
            $this->assertSame([], $route->parameterNames());
        }

        $owner = $this->owner();

        // Um GET (o email na query) nao serve.
        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->get(route('admin.clientes.privacy.export').'?email=visitante@exemplo.pt')
            ->assertStatus(405);
    }

    public function test_um_email_da_equipa_nao_se_apaga_aqui(): void
    {
        User::factory()->admin()->create(['email' => 'equipa@exemplo.pt']);

        $this->actingAs($this->owner())
            ->withSession(['auth.password_confirmed_at' => time()])
            ->post(route('admin.clientes.privacy.erase'), ['email' => 'equipa@exemplo.pt'])
            ->assertSessionHasErrors('email');
    }

    public function test_o_cartao_so_aparece_ao_dono(): void
    {
        $this->actingAs($this->owner())
            ->get(route('admin.clientes.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canErase', true));

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.clientes.index'))
            ->assertInertia(fn (Assert $page) => $page->where('canErase', false));
    }
}
