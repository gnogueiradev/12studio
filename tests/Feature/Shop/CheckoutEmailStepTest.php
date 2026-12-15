<?php

namespace Tests\Feature\Shop;

use App\Automations\AbandonedCartAutomation;
use App\Automations\Automations;
use App\Marketing\CartReminderSwitch;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O 1.o passo do /finalizar: grava o email no carrinho, com a caixa do
 * lembrete, e as props que a pagina precisa.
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

    private function remindersOn(): void
    {
        app(Automations::class)->enable(AbandonedCartAutomation::KEY, null);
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

    public function test_caixa_so_aparece_com_a_automacao_ligada(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.offered', false));

        $this->remindersOn();

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page
                ->where('reminder.offered', true)
                ->where('reminder.mode', 'opt_in')
                ->where('reminder.checked', false));
    }

    public function test_conta_que_recusou_ofertas_nao_ve_a_caixa(): void
    {
        $this->remindersOn();
        $cart = $this->cartWith();
        $this->actingAs(User::factory()->create(['marketing_opt_out_at' => now()]), 'customer');

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.offered', false));
    }

    public function test_cliente_da_base_nao_ve_a_caixa(): void
    {
        $this->remindersOn();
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
            ->assertInertia(fn (Assert $page) => $page->where('reminder.offered', false));
    }

    public function test_inscrito_com_lembretes_nao_ve_a_caixa(): void
    {
        $this->remindersOn();
        $cart = $this->cartWith();
        $account = User::factory()->create();
        NewsletterSubscription::factory()->create(['email' => $account->email]);
        $this->actingAs($account, 'customer');

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.offered', false));
    }

    public function test_com_o_interruptor_ligado_o_modo_e_opt_out(): void
    {
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->cartWith();

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.mode', 'opt_out'));
    }

    public function test_marcar_a_caixa_grava_o_consentimento_e_vem_marcada(): void
    {
        $this->remindersOn();
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);

        $this->assertSame(1, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());
        $this->assertSame('opt_in', $cart->fresh()->reminder_mode);
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.checked', true));
    }

    public function test_sem_a_caixa_a_mostra_o_pedido_nao_concede_nada(): void
    {
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);

        $this->assertSame(0, CartReminderConsent::query()->count());
    }

    public function test_em_opt_out_marcar_recusa(): void
    {
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_out']);

        $row = CartReminderConsent::query()->sole();
        $this->assertSame(CartReminderConsent::ACTION_WITHDRAWN, $row->action);
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.checked', true));

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => false, 'reminder_mode' => 'opt_out']);

        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.checked', false));
        $this->assertSame(0, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());
        $this->assertFalse(app(CartEmail::class)->refused($cart->fresh(), 'ana@example.com'));
    }

    public function test_em_opt_out_marcar_e_desmarcar_nao_levanta_o_pedido_da_conta_nem_vira_consentimento(): void
    {
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        ReminderOptOut::add('conta@example.com');
        $cart = $this->cartWith();
        $this->actingAs(User::factory()->create(['email' => 'conta@example.com']), 'customer');

        $this->holding($cart)->post('/finalizar/email', ['reminder' => true, 'reminder_mode' => 'opt_out', 'email' => 'x@example.com']);
        $this->holding($cart)->post('/finalizar/email', ['reminder' => false, 'reminder_mode' => 'opt_out', 'email' => 'x@example.com']);

        $this->assertTrue(ReminderOptOut::blocks('conta@example.com'));
        $this->assertSame(0, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());

        // O dono passa a opt_in: nada do que ficou conta como consentimento.
        app(SettingService::class)->set(CartReminderSwitch::KEY, false);
        $this->assertNull(app(CartEmail::class)->consentFor($cart->fresh(), 'conta@example.com'));
        $this->holding($cart)->get('/finalizar')
            ->assertInertia(fn (Assert $page) => $page->where('reminder.mode', 'opt_in')->where('reminder.checked', false));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function modes(): array
    {
        return ['opt_in' => [false], 'opt_out' => [true]];
    }

    #[DataProvider('modes')]
    public function test_resposta_igual_para_cliente_da_base_e_desconhecido_com_a_automacao_ligada(bool $optOut): void
    {
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, $optOut);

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
        app(CartEmail::class)->refuse($elsewhere, 'cliente@example.com', 'pt');

        $responses = [];
        foreach (['cliente@example.com', 'ninguem@example.com'] as $email) {
            $cart = $this->cartWith();
            $this->flushSession();
            $responses[] = $this->holding($cart)->post('/finalizar/email', ['email' => $email, 'reminder' => true, 'reminder_mode' => $optOut ? 'opt_out' : 'opt_in']);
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
        $this->remindersOn();
        ReminderOptOut::add('conta@example.com');

        $guest = $this->cartWith();
        $this->holding($guest)->post('/finalizar/email', ['email' => 'conta@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);
        $this->assertTrue(ReminderOptOut::blocks('conta@example.com'));

        $mine = $this->cartWith();
        $this->actingAs(User::factory()->create(['email' => 'conta@example.com']), 'customer');
        $this->holding($mine)->post('/finalizar/email', ['email' => 'conta@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);
        $this->assertFalse(ReminderOptOut::blocks('conta@example.com'));
    }

    public function test_modo_mostrado_opt_out_com_o_servidor_em_opt_in_marcado_recusa_e_nao_concede(): void
    {
        // A pagina mostrou a caixa de recusa; entretanto o dono desligou o
        // interruptor. Marcar continua a querer dizer "nao quero" (R15).
        $this->remindersOn();
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_out'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(0, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());
        $this->assertSame(CartReminderConsent::ACTION_WITHDRAWN, CartReminderConsent::query()->sole()->action);
        $this->assertTrue(app(CartEmail::class)->refused($cart->fresh(), 'ana@example.com'));
        $this->assertNull($cart->fresh()->reminder_consent_id);
        $this->assertSame('opt_out', $cart->fresh()->reminder_mode);
    }

    public function test_modo_mostrado_opt_in_com_o_servidor_em_opt_out_marcado_nao_concede(): void
    {
        // A pagina mostrou a caixa de pedido; entretanto o dono ligou o
        // interruptor: o pedido nao vale (o servidor ja nao pede), nem e recusa.
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in'])
            ->assertSessionHasNoErrors();

        $this->assertSame(0, CartReminderConsent::query()->count());
        $this->assertSame('ana@example.com', $cart->fresh()->email);
        $this->assertSame('opt_in', $cart->fresh()->reminder_mode);
    }

    public function test_desmarcar_a_caixa_de_pedido_nao_desfaz_uma_recusa(): void
    {
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->cartWith();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_out']);

        // Uma pagina antiga (opt_in) com a caixa por marcar: nao e "nao recuso".
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => false, 'reminder_mode' => 'opt_in']);

        $this->assertTrue(app(CartEmail::class)->refused($cart->fresh(), 'ana@example.com'));
        $this->assertSame(0, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_UNREFUSED)->count());
    }

    public function test_desmarcar_a_recusa_com_o_servidor_em_opt_in_nao_a_desfaz(): void
    {
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->cartWith();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_out']);

        // O interruptor desligou-se: so com o modo igual dos dois lados se desfaz.
        app(SettingService::class)->set(CartReminderSwitch::KEY, false);
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => false, 'reminder_mode' => 'opt_out']);

        $this->assertTrue(app(CartEmail::class)->refused($cart->fresh(), 'ana@example.com'));
    }

    public function test_o_modo_mostrado_fica_no_carrinho_sem_mexer_em_updated_at(): void
    {
        $this->remindersOn();
        $cart = $this->cartWith();
        $updatedAt = $cart->fresh()->updated_at;

        $this->travel(2)->hours();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder_mode' => 'opt_in']);
        $this->assertSame('opt_in', $cart->fresh()->reminder_mode);

        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => false, 'reminder_mode' => 'opt_out']);
        $this->assertSame('opt_out', $cart->fresh()->reminder_mode);

        // Sem a caixa a mostra (sem modo), o carrinho fica sem modo.
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com']);
        $this->assertNull($cart->fresh()->reminder_mode);

        $this->assertEquals($updatedAt, $cart->fresh()->updated_at);
    }

    public function test_caixa_marcada_sem_modo_ou_com_modo_desconhecido_da_erro(): void
    {
        $this->remindersOn();
        $cart = $this->cartWith();

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true])
            ->assertSessionHasErrors('reminder_mode');
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder_mode' => 'sempre'])
            ->assertSessionHasErrors('reminder_mode');

        $this->assertNull($cart->fresh()->email);
        $this->assertSame(0, CartReminderConsent::query()->count());
    }

    public function test_o_teto_dos_codigos_com_outro_email_retira_o_consentimento_do_anterior(): void
    {
        // R17: o passo nao gravou, mas o ultimo ato da pessoa e "nao e esse
        // endereco": o do carrinho perde o consentimento.
        $this->remindersOn();
        $code = PromoCode::factory()->create();
        $cart = $this->cartWith();
        $cart->update(['promo_code' => $code->code]);

        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);
        $this->assertNotNull(app(CartEmail::class)->consentFor($cart->fresh(), 'ana@example.com'));

        for ($i = 1; $i < PromoEmailProbes::PER_CART; $i++) {
            $this->assertTrue(app(PromoEmailProbes::class)->allow(request(), $cart->id, "x{$i}@example.com"));
        }

        $this->holding($cart)->post('/finalizar/email', ['email' => 'rui@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in'])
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
        $this->remindersOn();
        $cart = $this->cartWith();

        for ($i = 1; $i <= 4; $i++) {
            $this->holding($cart)->post('/finalizar/email', ['email' => "a{$i}@example.com", 'reminder_mode' => 'opt_in']);
        }
        $this->holding($cart)->post('/finalizar/email', ['email' => 'a5@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);
        $this->assertNotNull(app(CartEmail::class)->consentFor($cart->fresh(), 'a5@example.com'));

        // O sexto, marcado: passado o teto nao grava, e o a5 deixa de ter o lembrete.
        $this->holding($cart)->post('/finalizar/email', ['email' => 'a6@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $cart = $cart->fresh();
        $this->assertSame('a5@example.com', $cart->email);
        $this->assertNull($cart->reminder_consent_id);
        $this->assertSame(CartReminderConsent::ACTION_WITHDRAWN, CartReminderConsent::query()->where('email', 'a5@example.com')->orderByDesc('id')->value('action'));
        $this->assertSame(0, CartReminderConsent::query()->where('email', 'a6@example.com')->count());
    }

    public function test_em_opt_out_passado_o_teto_recusa_o_email_do_carrinho(): void
    {
        $this->remindersOn();
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->cartWith();

        for ($i = 1; $i <= 5; $i++) {
            $this->holding($cart)->post('/finalizar/email', ['email' => "a{$i}@example.com", 'reminder' => false, 'reminder_mode' => 'opt_out']);
        }
        $this->assertFalse(app(CartEmail::class)->refused($cart->fresh(), 'a5@example.com'));

        $this->holding($cart)->post('/finalizar/email', ['email' => 'a6@example.com', 'reminder' => false, 'reminder_mode' => 'opt_out'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // A rota (b) ja nao vai para o a5: a pessoa disse que o seu e outro.
        $this->assertSame('a5@example.com', $cart->fresh()->email);
        $this->assertTrue(app(CartEmail::class)->refused($cart->fresh(), 'a5@example.com'));
        $this->assertFalse(app(CartEmail::class)->refused($cart->fresh(), 'a6@example.com'));
    }

    public function test_o_mesmo_email_que_nao_grava_nao_retira_nada(): void
    {
        // A equipa nao grava; o email e o do carrinho: nada a retirar.
        $this->remindersOn();
        $cart = $this->cartWith();
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in']);

        $this->actingAs(User::factory()->create(['is_admin' => true]), 'web');
        $this->holding($cart)->post('/finalizar/email', ['email' => 'ana@example.com', 'reminder' => true, 'reminder_mode' => 'opt_in'])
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
