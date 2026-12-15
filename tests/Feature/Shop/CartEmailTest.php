<?php

namespace Tests\Feature\Shop;

use App\Email\Suppressions;
use App\Models\Cart;
use App\Models\CartReminderConsent;
use App\Models\ReminderOptOut;
use App\Models\User;
use App\Shop\CartEmail;
use App\Stats\VisitStats;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CartEmailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-16 10:00');
        Cache::flush();
        app(VisitStats::class)->enableCounting();
    }

    private function service(): CartEmail
    {
        return app(CartEmail::class);
    }

    private function cart(): Cart
    {
        return Cart::factory()->create();
    }

    public function test_grava_o_email_normalizado_e_a_hora(): void
    {
        $cart = $this->cart();

        $this->assertTrue($this->service()->remember($cart, ' Ana@Exemplo.PT ', false, 'pt'));

        $cart->refresh();
        $this->assertSame('ana@exemplo.pt', $cart->email);
        $this->assertTrue($cart->email_at->equalTo(now()));
    }

    public function test_a_caixa_grava_a_prova_e_liga_o_carrinho(): void
    {
        $cart = $this->cart();

        $this->service()->remember($cart, 'ana@x.pt', true, 'pt');

        $rows = CartReminderConsent::query()->get();
        $this->assertCount(1, $rows);
        $this->assertSame(CartReminderConsent::ACTION_GRANTED, $rows[0]->action);
        $this->assertSame(1, $rows[0]->text_version);
        $this->assertSame('pt', $rows[0]->locale);
        $this->assertSame($rows[0]->id, $cart->fresh()->reminder_consent_id);
    }

    public function test_desmarcar_grava_withdrawn_e_desliga(): void
    {
        $cart = $this->cart();

        $this->service()->remember($cart, 'ana@x.pt', true, 'pt');
        $this->service()->remember($cart, 'ana@x.pt', false, 'pt');

        $this->assertSame(
            [CartReminderConsent::ACTION_GRANTED, CartReminderConsent::ACTION_WITHDRAWN],
            CartReminderConsent::query()->orderBy('id')->pluck('action')->all(),
        );
        $this->assertNull($cart->fresh()->reminder_consent_id);
    }

    public function test_mudar_de_email_retira_o_consentimento_do_anterior(): void
    {
        $cart = $this->cart();

        $this->service()->remember($cart, 'a@x.pt', true, 'pt');
        $this->service()->remember($cart, 'b@x.pt', false, 'pt');

        $last = CartReminderConsent::query()->where('email', 'a@x.pt')->orderByDesc('id')->first();
        $this->assertSame(CartReminderConsent::ACTION_WITHDRAWN, $last->action);
        $this->assertNull($this->service()->consentFor($cart->fresh(), 'a@x.pt'));
        $this->assertNull($this->service()->consentFor($cart->fresh(), 'b@x.pt'));
        $this->assertSame('b@x.pt', $cart->fresh()->email);
    }

    public function test_repetir_o_mesmo_estado_nao_duplica_linhas(): void
    {
        $cart = $this->cart();

        $this->service()->remember($cart, 'ana@x.pt', true, 'pt');
        $this->service()->remember($cart, 'ana@x.pt', true, 'pt');

        $this->assertSame(1, CartReminderConsent::query()->count());
        $this->assertNotNull($this->service()->consentFor($cart->fresh(), 'ana@x.pt'));
    }

    public function test_refuse_grava_a_recusa_uma_vez(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'ana@x.pt', false, 'pt');

        $this->service()->refuse($cart, 'ana@x.pt', 'pt');
        $this->service()->refuse($cart, 'ana@x.pt', 'pt');

        $this->assertSame(1, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_WITHDRAWN)->count());
        $this->assertTrue($this->service()->refused($cart, 'ana@x.pt'));

        $this->service()->remember($cart->fresh(), 'ana@x.pt', true, 'pt');

        $this->assertFalse($this->service()->refused($cart, 'ana@x.pt'));
    }

    public function test_o_sexto_email_diferente_nao_grava(): void
    {
        $cart = $this->cart();

        foreach (range(1, 5) as $i) {
            $this->assertTrue($this->service()->remember($cart->fresh(), "e{$i}@x.pt", false, 'pt'));
        }

        $this->assertFalse($this->service()->remember($cart->fresh(), 'e6@x.pt', false, 'pt'));
        $this->assertSame('e5@x.pt', $cart->fresh()->email);
        $this->assertTrue($this->service()->remember($cart->fresh(), 'e5@x.pt', false, 'pt'));
    }

    public function test_marcar_sem_email_provado_nao_levanta_o_bloqueio(): void
    {
        $cart = $this->cart();
        ReminderOptOut::add('a@x.pt');

        $this->service()->remember($cart, 'a@x.pt', true, 'pt');

        $this->assertTrue(ReminderOptOut::blocks('a@x.pt'));
        $this->assertFalse(CartReminderConsent::query()->first()->verified);
    }

    public function test_marcar_com_email_provado_levanta_o_bloqueio(): void
    {
        $cart = $this->cart();
        ReminderOptOut::add('a@x.pt');

        $this->service()->remember($cart, 'a@x.pt', true, 'pt', true);

        $this->assertFalse(ReminderOptOut::blocks('a@x.pt'));
        $this->assertTrue(CartReminderConsent::query()->first()->verified);
    }

    public function test_mudar_de_email_com_a_caixa_marcada_passa_o_consentimento(): void
    {
        $cart = $this->cart();

        $this->service()->remember($cart, 'a@x.pt', true, 'pt');
        $this->service()->remember($cart, 'b@x.pt', true, 'pt');

        $rows = CartReminderConsent::query()->orderBy('id')->get();
        $this->assertSame(
            [['a@x.pt', 'granted'], ['a@x.pt', 'withdrawn'], ['b@x.pt', 'granted']],
            $rows->map(fn ($r): array => [$r->email, $r->action])->all(),
        );
        $this->assertSame($rows[2]->id, $cart->fresh()->reminder_consent_id);
        $this->assertNotNull($this->service()->consentFor($cart->fresh(), 'b@x.pt'));
        $this->assertNull($this->service()->consentFor($cart->fresh(), 'a@x.pt'));
    }

    public function test_passado_o_teto_desmarcar_retira_o_consentimento_em_vigor(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'e1@x.pt', true, 'pt');
        foreach (range(2, 5) as $i) {
            $this->service()->remember($cart, "e{$i}@x.pt", false, 'pt');
        }
        $this->service()->remember($cart, 'e5@x.pt', true, 'pt');

        $this->assertFalse($this->service()->remember($cart, 'e6@x.pt', false, 'pt'));

        $cart->refresh();
        $this->assertSame('e5@x.pt', $cart->email);
        $this->assertNull($cart->reminder_consent_id);
        $this->assertNull($this->service()->consentFor($cart, 'e5@x.pt'));
        $this->assertSame(CartReminderConsent::ACTION_WITHDRAWN, CartReminderConsent::query()->orderByDesc('id')->first()->action);
    }

    public function test_passado_o_teto_marcar_nao_concede(): void
    {
        $cart = $this->cart();
        foreach (range(1, 5) as $i) {
            $this->service()->remember($cart, "e{$i}@x.pt", false, 'pt');
        }

        $this->assertFalse($this->service()->remember($cart, 'e6@x.pt', true, 'pt'));

        $this->assertSame(0, CartReminderConsent::query()->count());
        $this->assertNull($cart->fresh()->reminder_consent_id);
    }

    public function test_desmarcar_do_mesmo_email_funciona_mesmo_sem_a_cache(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'a@x.pt', true, 'pt');
        Cache::flush();

        $this->assertTrue($this->service()->remember($cart, 'a@x.pt', false, 'pt'));
        $this->assertNull($cart->fresh()->reminder_consent_id);
    }

    public function test_recusar_o_email_do_carrinho_desliga_o_consentimento(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'a@x.pt', true, 'pt');

        $this->service()->refuse($cart->fresh(), 'a@x.pt', 'pt');

        $fresh = $cart->fresh();
        $this->assertNull($fresh->reminder_consent_id);
        $this->assertNull($this->service()->consentFor($fresh, 'a@x.pt'));
        $this->assertTrue($this->service()->refused($fresh, 'a@x.pt'));
    }

    public function test_gravar_o_email_nao_mexe_em_updated_at(): void
    {
        $cart = $this->cart();
        $before = now()->subDays(3)->startOfSecond();
        Cart::query()->whereKey($cart->id)->toBase()->update(['updated_at' => $before]);

        $this->service()->remember($cart->fresh(), 'a@x.pt', true, 'pt');
        $this->service()->remember($cart->fresh(), 'b@x.pt', false, 'pt');
        $this->service()->refuse($cart->fresh(), 'b@x.pt', 'pt');

        $this->assertTrue($cart->fresh()->updated_at->equalTo($before));
    }

    public function test_o_opt_out_guarda_so_o_hash(): void
    {
        ReminderOptOut::add('Ana@X.pt');

        $row = ReminderOptOut::query()->first();
        $this->assertSame(Suppressions::hash('ana@x.pt'), $row->email_hash);
        $this->assertTrue(ReminderOptOut::addedAt('ana@x.pt')->equalTo(now()));
        $this->assertNull(ReminderOptOut::addedAt('outra@x.pt'));
    }

    public function test_o_funil_conta_uma_vez_por_carrinho(): void
    {
        $cart = $this->cart();

        $this->service()->remember($cart, 'ana@x.pt', false, 'pt');
        $this->service()->remember($cart->fresh(), 'ana@x.pt', true, 'pt');

        $this->assertSame(1, (int) DB::table('site_daily_counts')->where('metric', 'email')->sum('count'));
    }

    public function test_a_equipa_nao_grava(): void
    {
        $cart = $this->cart();
        $staff = User::factory()->owner()->create();

        $this->actingAs($staff, 'web');

        $this->assertFalse($this->service()->remember($cart, 'ana@x.pt', true, 'pt'));
        $this->assertNull($cart->fresh()->email);
        $this->assertSame(0, CartReminderConsent::query()->count());
    }

    public function test_expire_limpa_email_aos_30_dias(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'ana@x.pt', true, 'pt', mode: 'opt_in');
        $this->assertSame('opt_in', $cart->fresh()->reminder_mode);
        $fresh = $this->cart();
        $this->service()->remember($fresh, 'rui@x.pt', true, 'pt', mode: 'opt_in');
        $before = now()->subDays(40)->startOfSecond();
        Cart::query()->whereKey($cart->id)->toBase()->update(['email_at' => now()->subDays(31), 'updated_at' => $before]);

        $cleared = $this->service()->expire(CarbonImmutable::now());

        $this->assertSame(1, $cleared);
        $cart->refresh();
        $this->assertNull($cart->email);
        $this->assertNull($cart->email_at);
        $this->assertNull($cart->reminder_consent_id);
        $this->assertNull($cart->reminder_mode);
        $this->assertTrue($cart->updated_at->equalTo($before));
        $this->assertSame(2, CartReminderConsent::query()->count());
        $this->assertSame('rui@x.pt', $fresh->fresh()->email);
    }

    public function test_o_comando_esquece_os_emails(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'ana@x.pt', false, 'pt');
        Cart::query()->whereKey($cart->id)->update(['email_at' => now()->subDays(31)]);

        $this->artisan('carts:forget-emails')->assertSuccessful();

        $this->assertNull($cart->fresh()->email);
    }

    public function test_a_prova_sai_aos_tres_anos(): void
    {
        $old = CartReminderConsent::query()->create([
            'cart_id' => 1, 'email' => 'a@x.pt', 'text_version' => 1, 'locale' => 'pt',
            'action' => 'granted', 'created_at' => now()->subDays(1096),
        ]);
        $recent = CartReminderConsent::query()->create([
            'cart_id' => 1, 'email' => 'a@x.pt', 'text_version' => 1, 'locale' => 'pt',
            'action' => 'withdrawn', 'created_at' => now()->subDays(1094),
        ]);

        $this->artisan('model:prune', ['--model' => [CartReminderConsent::class]])->assertSuccessful();

        $this->assertNull(CartReminderConsent::query()->find($old->id));
        $this->assertNotNull(CartReminderConsent::query()->find($recent->id));
    }

    public function test_o_prune_noturno_inclui_as_provas(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));

        $this->assertNotNull($event);
        $this->assertStringContainsString('CartReminderConsent', (string) $event->command);
    }

    public function test_o_esquecimento_dos_emails_esta_agendado_as_04_40(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'carts:forget-emails'));

        $this->assertNotNull($event);
        $this->assertSame('40 4 * * *', $event->expression);
    }

    public function test_unrefuse_fecha_a_recusa_sem_consentimento_nem_levantar_o_opt_out(): void
    {
        ReminderOptOut::add('ana@x.pt');
        $cart = $this->cart();
        $this->service()->remember($cart, 'ana@x.pt', false, 'pt', true);
        $this->service()->refuse($cart, 'ana@x.pt', 'pt');
        $this->assertTrue($this->service()->refused($cart, 'ana@x.pt'));

        $this->service()->unrefuse($cart, 'ana@x.pt', 'pt');

        $this->assertFalse($this->service()->refused($cart, 'ana@x.pt'));
        $this->assertSame(0, CartReminderConsent::query()->where('action', CartReminderConsent::ACTION_GRANTED)->count());
        $this->assertSame(CartReminderConsent::ACTION_UNREFUSED, CartReminderConsent::query()->latest('id')->first()->action);
        $this->assertNull($cart->fresh()->reminder_consent_id);
        $this->assertNull($this->service()->consentFor($cart->fresh(), 'ana@x.pt'));
        $this->assertTrue(ReminderOptOut::blocks('ana@x.pt'));
    }

    public function test_unrefuse_sem_recusa_nao_escreve_nada(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'ana@x.pt', false, 'pt');

        $this->service()->unrefuse($cart, 'ana@x.pt', 'pt');

        $this->assertSame(0, CartReminderConsent::query()->count());
    }

    public function test_recusar_depois_de_desfazer_volta_a_recusar(): void
    {
        $cart = $this->cart();
        $this->service()->refuse($cart, 'ana@x.pt', 'pt');
        $this->service()->unrefuse($cart, 'ana@x.pt', 'pt');
        $this->service()->refuse($cart, 'ana@x.pt', 'pt');

        $this->assertTrue($this->service()->refused($cart, 'ana@x.pt'));
    }

    public function test_abandon_com_outro_email_retira_o_consentimento_do_carrinho(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'ana@x.pt', true, 'pt', mode: 'opt_in');
        $updatedAt = $cart->fresh()->updated_at;
        $this->travel(1)->hours();

        // O mesmo email (normalizado): nada muda.
        $this->service()->abandon($cart, ' Ana@X.pt ', 'pt', false);
        $this->assertNotNull($cart->fresh()->reminder_consent_id);

        $this->service()->abandon($cart, 'rui@x.pt', 'pt', false);

        $cart->refresh();
        $this->assertSame('ana@x.pt', $cart->email);
        $this->assertNull($cart->reminder_consent_id);
        $this->assertSame(
            [CartReminderConsent::ACTION_GRANTED, CartReminderConsent::ACTION_WITHDRAWN],
            CartReminderConsent::query()->orderBy('id')->pluck('action')->all(),
        );
        $this->assertFalse($this->service()->refused($cart, 'rui@x.pt'));
        $this->assertTrue($cart->updated_at->equalTo($updatedAt));
    }

    public function test_abandon_em_opt_out_recusa_o_email_do_carrinho_uma_vez(): void
    {
        $cart = $this->cart();
        $this->service()->remember($cart, 'ana@x.pt', false, 'pt', mode: 'opt_out');

        $this->service()->abandon($cart, 'rui@x.pt', 'pt', true);
        $this->service()->abandon($cart, 'eva@x.pt', 'pt', true);

        $this->assertTrue($this->service()->refused($cart->fresh(), 'ana@x.pt'));
        $this->assertSame(1, CartReminderConsent::query()->count());
    }

    public function test_abandon_sem_email_no_carrinho_nao_escreve(): void
    {
        $cart = $this->cart();

        $this->service()->abandon($cart, 'rui@x.pt', 'pt', true);

        $this->assertSame(0, CartReminderConsent::query()->count());
    }
}
