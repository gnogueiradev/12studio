<?php

namespace Tests\Feature\Email;

use App\Automations\OptOutLink;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxGate;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\ReminderOptOut;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartEmail;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * "Nao quero mais lembretes", pelo link assinado do email `reminder`: bloqueia
 * so os lembretes do carrinho, nunca os outros emails ao mesmo endereco. Como
 * as outras saidas, funciona sem sessao nem CSRF (RFC 8058) e com a loja
 * desligada.
 */
class ReminderOptOutTest extends TestCase
{
    use RefreshDatabase;

    private function makeRun(string $email = 'ana@exemplo.pt'): AutomationRun
    {
        return AutomationRun::factory()->create([
            'automation' => 'abandoned_cart',
            'subject_type' => 'cart',
            'family' => EmailFamily::REMINDER,
            'email' => $email,
        ]);
    }

    private function path(AutomationRun $run): string
    {
        $url = OptOutLink::forReminder($run);

        return (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);
    }

    private function enforceCsrf(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests()
            {
                return false;
            }
        });
    }

    public function test_o_link_assinado_mostra_a_pagina(): void
    {
        $run = $this->makeRun();

        $this->get($this->path($run))
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/reminders-unsubscribe')
                ->where('action', $this->path($run))
                ->where('done', false));

        // Abrir o link nao recusa: os leitores de email abrem-nos sozinhos.
        $this->assertFalse(ReminderOptOut::blocks('ana@exemplo.pt'));
    }

    public function test_confirmar_bloqueia_so_lembretes(): void
    {
        $this->enforceCsrf();
        $now = CarbonImmutable::parse('2026-12-02 10:00:00', 'UTC');
        CarbonImmutable::setTestNow($now);
        $cart = Cart::factory()->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt');
        $run = $this->makeRun('Ana@Exemplo.pt');
        $run->forceFill(['subject_id' => $cart->id])->save();
        $reminder = OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt', 'family' => EmailFamily::REMINDER, 'kind' => 'teste', 'automation_run_id' => $run->id,
        ]);

        // Antes de recusar, o consentimento do carrinho deixa-o sair: e a recusa que o trava.
        $this->assertSame(GateDecision::SEND, app(OutboxGate::class)->check($reminder, $now)->action);

        // O POST de um clique chega sem sessao nem CSRF.
        $this->call('POST', $this->path($run), ['List-Unsubscribe' => 'One-Click'])
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('store/reminders-unsubscribe')
                ->where('done', true));

        $this->assertTrue(ReminderOptOut::blocks('ana@exemplo.pt'));
        $this->assertSame(1, ReminderOptOut::query()->count());

        // Repetir nao duplica.
        $this->call('POST', $this->path($run))->assertOk();
        $this->assertSame(1, ReminderOptOut::query()->count());

        // O gate salta o lembrete, mas um `customer` ao mesmo endereco passa.
        $this->assertSame(GateDecision::REASON_NO_CONSENT, app(OutboxGate::class)->check($reminder, $now)->reason);

        $user = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $order = Order::factory()->paid()->channel('website')->create(['user_id' => $user->id, 'email' => 'ana@exemplo.pt', 'status' => 'shipped']);
        Checkout::factory()->create(['user_id' => $user->id, 'order_id' => $order->id, 'status' => 'completed', 'marketing_opt_out' => false]);
        $customer = OutboundEmail::factory()->create(['email' => 'ana@exemplo.pt', 'family' => EmailFamily::CUSTOMER, 'kind' => 'teste']);
        $this->assertSame(GateDecision::SEND, app(OutboxGate::class)->check($customer, $now)->action);
    }

    public function test_sem_assinatura_da_403(): void
    {
        $run = $this->makeRun();
        $other = $this->makeRun('rui@exemplo.pt');
        $path = $this->path($run);

        $this->get("/lembretes/sair/{$run->id}")->assertForbidden();
        $this->post("/lembretes/sair/{$run->id}")->assertForbidden();

        // A assinatura de uma corrida nao serve para outra.
        $this->post(str_replace("/lembretes/sair/{$run->id}", "/lembretes/sair/{$other->id}", $path))->assertForbidden();
        $this->post(substr($path, 0, -1).(str_ends_with($path, '0') ? '1' : '0'))->assertForbidden();

        $this->assertSame(0, ReminderOptOut::query()->count());
    }

    public function test_funciona_com_a_loja_desligada(): void
    {
        config(['access.store_open' => false]);
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'off');
        $run = $this->makeRun();

        $this->get($this->path($run))->assertOk();
        $this->post($this->path($run), ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertTrue(ReminderOptOut::blocks('ana@exemplo.pt'));
    }

    public function test_required_for_de_um_reminder_da_o_link_de_lembretes(): void
    {
        $run = $this->makeRun();

        $url = OptOutLink::requiredFor($run);

        $this->assertSame(OptOutLink::forReminder($run), $url);
        $this->assertStringContainsString("/lembretes/sair/{$run->id}", $url);
        $this->assertStringContainsString('signature=', $url);

        // Os headers de um clique usam o mesmo link, e o `for()` nao o da.
        $this->assertArrayHasKey('List-Unsubscribe', OptOutLink::headers($url));
        $this->assertNull(OptOutLink::for(EmailFamily::REMINDER, 'ana@exemplo.pt'));
    }

    public function test_o_link_com_o_prefixo_da_lingua_resolve(): void
    {
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'es', 'en', 'fr']);
        $run = $this->makeRun();

        $url = OptOutLink::forReminder($run, 'en');
        $this->assertStringContainsString("/en/lembretes/sair/{$run->id}?signature=", $url);
        $path = (string) parse_url($url, PHP_URL_PATH).'?'.parse_url($url, PHP_URL_QUERY);

        $this->get($path)
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('store/reminders-unsubscribe')->where('done', false));
        $this->post($path)->assertOk();
        $this->assertTrue(ReminderOptOut::blocks('ana@exemplo.pt'));

        // A assinatura e a do caminho com o prefixo: sem ele nao vale.
        $this->get(str_replace('/en/', '/', $path))->assertForbidden();
    }
}
