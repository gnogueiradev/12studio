<?php

namespace Tests\Feature\Shop;

use App\Automations\AbandonedCartAutomation;
use App\Automations\Automations;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\CartReminderConsent;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\ReminderOptOut;
use App\Models\User;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartEmail;
use App\Shop\PromoEmailProbes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O 1.o passo do /finalizar: grava o email no carrinho, com a caixa de
 * novidades, ofertas e lembretes, e as props que a pagina precisa.
 */
class CheckoutEmailStepTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->fakeStripe();
        Cache::flush();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
        RateLimiter::clear('checkout-email');
    }

    private function cartWith(): Cart
    {
        $product = Product::factory()->create(['name' => 'Vaso']);
        $variant = Variant::factory()->for($product)->create(['price_cents' => 1500, 'size_label' => 'G']);
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->for($variant)->create(['qty' => 2]);

        return $cart;
    }

    private function holding(Cart $cart): static
    {
        return $this->withCookie((string) config('shop.cart.cookie'), $cart->token);
    }

    public function test_grava_o_email_e_volta_atras(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'Ana@Example.com'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('ana@example.com', $cart->fresh()->email);
    }

    public function test_resposta_igual_seja_quem_for(): void
    {
        User::factory()->create(['email' => 'cliente@example.com']);
        $cart = $this->cartWith();
        $other = $this->cartWith();

        $known = $this->holding($cart)->post('/finalizar/email', ['email' => 'cliente@example.com']);
        $unknown = $this->holding($other)->post('/finalizar/email', ['email' => 'ninguem@example.com']);

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame(302, $known->getStatusCode());
        $known->assertSessionHasNoErrors();
        $unknown->assertSessionHasNoErrors();
        $this->assertSame(
            array_keys((array) $known->getSession()->get('inertia.flash_data.cart', [])),
            array_keys((array) $unknown->getSession()->get('inertia.flash_data.cart', [])),
        );
    }

    public function test_com_sessao_grava_sempre_o_email_da_conta(): void
    {
        $cart = $this->cartWith();
        $this->actingAs(User::factory()->create(['email' => 'conta@example.com']), 'customer');

        $this->holding($cart)->post('/finalizar/email', ['email' => 'outra@example.com'])
            ->assertRedirect();

        $this->assertSame('conta@example.com', $cart->fresh()->email);
    }

    public function test_a_equipa_nao_grava(): void
    {
        $cart = $this->cartWith();
        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNull($cart->fresh()->email);
    }

    public function test_sem_carrinho_da_404(): void
    {
        $this->post('/finalizar/email', ['email' => 'ana@example.com'])->assertNotFound();
    }

    public function test_email_invalido_da_erro(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@localhost'])
            ->assertSessionHasErrors('email');

        $this->assertNull($cart->fresh()->email);
    }

    public function test_passado_o_teto_continua_sem_erro(): void
    {
        $cart = $this->cartWith();

        for ($i = 1; $i <= 5; $i++) {
            $this->holding($cart)->post('/finalizar/email', ['email' => "a{$i}@example.com"]);
        }

        $this->holding($cart)->post('/finalizar/email', ['email' => 'a6@example.com'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('a5@example.com', $cart->fresh()->email);
    }

    public function test_com_codigo_conta_para_o_teto_dos_codigos(): void
    {
        $code = PromoCode::factory()->create();
        $cart = $this->cartWith();
        $cart->update(['promo_code' => $code->code]);

        for ($i = 1; $i <= PromoEmailProbes::PER_CART; $i++) {
            $this->assertTrue(app(PromoEmailProbes::class)->allow(request(), $cart->id, "x{$i}@example.com"));
        }

        $this->holding($cart)->post('/finalizar/email', ['email' => 'novo@example.com'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertNull($cart->fresh()->email);
    }

    public function test_outra_sessao_nao_ve_o_email(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com']);
        $this->flushSession();

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('email_given', null));
    }

    public function test_mesma_sessao_ve_o_email(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com']);

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('email_given', 'ana@example.com'));
    }

    public function test_com_sessao_o_email_dado_e_o_da_conta(): void
    {
        $cart = $this->cartWith();
        $this->actingAs(User::factory()->create(['email' => 'conta@example.com']), 'customer');

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('email_given', 'conta@example.com'));
    }

    public function test_a_caixa_aparece_sempre_que_ha_carrinho_mesmo_com_a_automacao_desligada(): void
    {
        $cart = $this->cartWith();

        $this->assertFalse(app(Automations::class)->enabled(AbandonedCartAutomation::KEY));
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page
                ->where('reminder', ['offered' => true, 'checked' => false])
                ->missing('marketing_opt_out'));
    }

    public function test_conta_que_recusou_ofertas_ve_a_caixa_por_marcar(): void
    {
        $cart = $this->cartWith();
        $this->actingAs(User::factory()->create(['marketing_opt_out_at' => now()]), 'customer');

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page
                ->where('reminder', ['offered' => true, 'checked' => false])
                ->missing('marketing_opt_out'));
    }

    public function test_cliente_da_base_ve_a_caixa_por_marcar(): void
    {
        $cart = $this->cartWith();
        $account = User::factory()->create();
        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $account->id,
            'email' => $account->email,
            'status' => 'shipped',
        ]);
        Checkout::factory()->create([
            'user_id' => $account->id,
            'order_id' => $order->id,
            'status' => 'completed',
            'marketing_opt_out' => false,
        ]);
        $this->actingAs($account, 'customer');

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder', ['offered' => true, 'checked' => false]));
    }

    public function test_a_caixa_e_oferecida_a_um_cliente_ja_inscrito(): void
    {
        $cart = $this->cartWith();
        $account = User::factory()->create();
        NewsletterSubscription::factory()->create(['email' => $account->email]);
        $this->actingAs($account, 'customer');

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder', ['offered' => true, 'checked' => false]));
    }

    public function test_marcar_a_caixa_grava_o_consentimento_e_vem_marcada(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true]);

        $this->assertSame(1, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.checked', true));
    }

    public function test_a_caixa_marcada_grava_a_prova_com_a_versao_2_e_a_origem_checkout(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/es/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $proof = CartReminderConsent::query()->sole();
        $this->assertSame(CartReminderConsent::ACTION_GRANTED, $proof->action);
        $this->assertSame(2, $proof->text_version);
        $this->assertSame(2, CartReminderConsent::TEXT_VERSION);
        $this->assertSame('checkout', $proof->source);
        $this->assertSame(CartReminderConsent::SOURCE_CHECKOUT, $proof->source);
        $this->assertSame('es', $proof->locale);
        $this->assertSame('ana@example.com', $proof->email);
        $this->assertSame($proof->id, $cart->fresh()->reminder_consent_id);
    }

    public function test_o_email_sem_a_caixa_nao_grava_consentimento(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com'])
            ->assertSessionHasNoErrors();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => false])
            ->assertSessionHasNoErrors();

        $this->assertSame('ana@example.com', $cart->fresh()->email);
        $this->assertSame(0, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());
        $this->assertNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));
    }

    public function test_um_pedido_com_reminder_mode_de_uma_pagina_antiga_grava_a_prova_da_versao_1(): void
    {
        // Uma pagina aberta antes do deploy ainda manda `reminder_mode`:
        // mostrou a caixa da versao 1, so o lembrete do carrinho. Marcada (a
        // caixa de pedido, `opt_in`), a prova e um `granted` da versao 1,
        // nunca um consentimento de marketing (a Task 2 so inscreve com a 2).
        $cart = $this->cartWith();
        Cart::query()->whereKey($cart->id)->toBase()->update(['reminder_mode' => 'opt_in']);

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $proof = CartReminderConsent::query()->sole();
        $this->assertSame(CartReminderConsent::ACTION_GRANTED, $proof->action);
        $this->assertSame(1, $proof->text_version);
        $this->assertSame(CartReminderConsent::SOURCE_CHECKOUT, $proof->source);
        $this->assertNotNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));
        // A coluna antiga fica limpa na primeira gravacao.
        $this->assertNull($cart->fresh()->reminder_mode);

        // Desmarcar e igual, venha de onde vier.
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => false, 'reminder_mode' => 'sempre'])
            ->assertSessionHasNoErrors();

        $this->assertNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));
        $this->assertSame(
            [CartReminderConsent::ACTION_GRANTED, CartReminderConsent::ACTION_WITHDRAWN],
            CartReminderConsent::query()->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_o_tique_da_rota_b_antiga_e_uma_recusa_e_nunca_um_consentimento(): void
    {
        // Na caixa de recusa da rota (b) (`reminder_mode` opt_out), marcada
        // queria dizer "Nao quero um lembrete": vale como desmarcar.
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_out'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame('ana@example.com', $cart->fresh()->email);
        $this->assertSame(0, CartReminderConsent::query()->count());
        $this->assertNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));

        // Com um consentimento de antes, retira-o.
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true]);
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_out'])
            ->assertSessionHasNoErrors();

        $this->assertNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));
        $this->assertSame(
            [CartReminderConsent::ACTION_GRANTED, CartReminderConsent::ACTION_WITHDRAWN],
            CartReminderConsent::query()->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_um_tique_da_versao_1_mostra_a_caixa_nova_por_marcar(): void
    {
        // A caixa da versao 1 era so o lembrete: a nova (novidades, ofertas
        // e lembretes) nao vem marcada por ela.
        $cart = $this->cartWith();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);

        $this->assertSame(1, app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com')?->text_version);
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page
                ->where('email_given', 'ana@example.com')
                ->where('reminder', ['offered' => true, 'checked' => false]));
    }

    public function test_um_tique_da_versao_2_mostra_a_caixa_marcada(): void
    {
        $cart = $this->cartWith();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true]);

        $this->assertSame(2, app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com')?->text_version);
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page
                ->where('email_given', 'ana@example.com')
                ->where('reminder', ['offered' => true, 'checked' => true]));
    }

    public function test_marcar_a_caixa_nova_depois_da_antiga_grava_a_prova_da_versao_2(): void
    {
        $cart = $this->cartWith();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);

        // A pagina nova mostra a caixa nova por marcar: o tique da versao 1
        // nao conta para ela.
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.checked', false));

        // A pessoa marca-a (a pagina nova nao manda `reminder_mode`): viu o
        // texto da versao 2.
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true])
            ->assertSessionHasNoErrors();

        $this->assertSame(
            [[CartReminderConsent::ACTION_GRANTED, 1], [CartReminderConsent::ACTION_GRANTED, 2]],
            CartReminderConsent::query()->orderBy('id')->get()->map(fn ($row): array => [$row->action, $row->text_version])->all(),
        );
        $this->assertSame(2, app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com')?->text_version);

        // Repetir nao duplica, e uma pagina antiga depois nao baixa a versao.
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true]);
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);
        $this->assertSame(2, CartReminderConsent::query()->count());
        $this->assertSame(2, app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com')?->text_version);
    }

    public function test_resposta_igual_para_cliente_da_base_e_desconhecido(): void
    {
        $known = User::factory()->create(['email' => 'cliente@example.com']);
        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $known->id, 'email' => $known->email, 'status' => 'shipped',
        ]);
        Checkout::factory()->create([
            'user_id' => $known->id, 'order_id' => $order->id, 'status' => 'completed', 'marketing_opt_out' => false,
        ]);
        // Linhas de prova do mesmo email noutro carrinho.
        $elsewhere = $this->cartWith();
        app(CartEmail::class)->remember($elsewhere, 'cliente@example.com', true, 'pt');
        app(CartEmail::class)->remember($elsewhere, 'cliente@example.com', false, 'pt');

        $responses = [];
        foreach (['cliente@example.com', 'ninguem@example.com'] as $email) {
            $cart = $this->cartWith();
            $this->flushSession();
            $responses[] = $this->holding($cart)->post('/finalizar/email', ['email' => $email, 'reminder' => true]);
        }

        $this->assertSame($responses[0]->getStatusCode(), $responses[1]->getStatusCode());
        foreach ($responses as $response) {
            $response->assertSessionHasNoErrors();
        }
        $this->assertSame(
            array_keys((array) $responses[0]->getSession()->get('inertia.flash_data.cart', [])),
            array_keys((array) $responses[1]->getSession()->get('inertia.flash_data.cart', [])),
        );
    }

    public function test_so_a_conta_levanta_o_pedido_de_nao_receber_lembretes(): void
    {
        ReminderOptOut::add('conta@example.com');

        $guest = $this->cartWith();
        $this->holding($guest)->post('/finalizar/email', ['email' => 'conta@example.com', 'reminder' => true]);
        $this->assertTrue(ReminderOptOut::blocks('conta@example.com'));

        $mine = $this->cartWith();
        $this->actingAs(User::factory()->create(['email' => 'conta@example.com']), 'customer');
        $this->holding($mine)->post('/finalizar/email', ['email' => 'conta@example.com', 'reminder' => true]);
        $this->assertFalse(ReminderOptOut::blocks('conta@example.com'));
    }

    public function test_o_teto_dos_codigos_com_outro_email_retira_o_consentimento_do_anterior(): void
    {
        // R17: o passo nao gravou, mas o ultimo ato da pessoa e "nao e esse
        // endereco": o do carrinho perde o consentimento.
        $code = PromoCode::factory()->create();
        $cart = $this->cartWith();
        $cart->update(['promo_code' => $code->code]);

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true]);
        $this->assertNotNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));

        for ($i = 1; $i < PromoEmailProbes::PER_CART; $i++) {
            $this->assertTrue(app(PromoEmailProbes::class)->allow(request(), $cart->id, "x{$i}@example.com"));
        }

        $this->holding($cart)->post('/finalizar/email', ['email' => 'rui@example.com', 'reminder' => true])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $cart = $cart->fresh();
        $this->assertSame('ana@example.com', $cart->email);
        $this->assertNull($cart->reminder_consent_id);
        $this->assertNull(app(CartEmail::class)->consentFor($cart, 'ana@example.com'));
        $this->assertSame(
            [CartReminderConsent::ACTION_GRANTED, CartReminderConsent::ACTION_WITHDRAWN],
            CartReminderConsent::query()->where('email', 'ana@example.com')->orderBy('id')->pluck('action')->all(),
        );
        $this->assertFalse(CartReminderConsent::query()->where('email', 'rui@example.com')->exists());
    }

    public function test_passado_o_teto_com_outro_email_marcado_retira_o_consentimento_do_anterior(): void
    {
        $cart = $this->cartWith();

        for ($i = 1; $i <= 4; $i++) {
            $this->holding($cart)->post('/finalizar/email', ['email' => "a{$i}@example.com"]);
        }
        $this->holding($cart)->post('/finalizar/email', ['email' => 'a5@example.com', 'reminder' => true]);
        $this->assertNotNull(app(CartEmail::class)->consentFor($cart->fresh(), 'a5@example.com'));

        // O sexto, marcado: passado o teto nao grava, e o a5 deixa de ter o lembrete.
        $this->holding($cart)->post('/finalizar/email', ['email' => 'a6@example.com', 'reminder' => true])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $cart = $cart->fresh();
        $this->assertSame('a5@example.com', $cart->email);
        $this->assertNull($cart->reminder_consent_id);
        $this->assertSame(CartReminderConsent::ACTION_WITHDRAWN, CartReminderConsent::query()->where('email', 'a5@example.com')->orderByDesc('id')->value('action'));
        $this->assertSame(0, CartReminderConsent::query()->where('email', 'a6@example.com')->count());
    }

    public function test_o_mesmo_email_que_nao_grava_nao_retira_nada(): void
    {
        // A equipa nao grava; o email e o do carrinho: nada a retirar.
        $cart = $this->cartWith();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true]);

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true])
            ->assertSessionHasNoErrors();

        $this->assertNotNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));
        $this->assertSame(1, CartReminderConsent::query()->count());
    }

    public function test_o_limitador_de_email_existe(): void
    {
        $cart = $this->cartWith();

        for ($i = 0; $i < 20; $i++) {
            $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com'])->assertRedirect();
        }

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com'])->assertStatus(429);
    }
}
