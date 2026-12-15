<?php

namespace Tests\Feature\Automations;

use App\Automations\AbandonedCartAutomation;
use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mail\AbandonedCartMail;
use App\Marketing\CartReminderSwitch;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Checkout;
use App\Models\Color;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\ReminderOptOut;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\CartEmail;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Email\Templates\ComparesMailFixtures;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O carrinho abandonado de quem tem sessao: o carrinho guarda o cliente que
 * lhe escreveu (nunca a equipa) e, entre 24 e 72 horas depois da ultima
 * escrita, sem checkout nem compra, sai um lembrete. Uma vez por carrinho e
 * no maximo um a cada 14 dias por email; a familia segue a regra D1(a).
 */
class AbandonedCartTest extends TestCase
{
    use ComparesMailFixtures;
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Lisboa = UTC em novembro; dentro das horas de envio.
        $this->travelTo(Carbon::parse('2026-11-25 10:00:00'));
        $this->fixMailEnvironment();
        Mail::fake();
        $this->automations()->enable(AbandonedCartAutomation::KEY, null);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function automation(): AbandonedCartAutomation
    {
        $automation = $this->automations()->get(AbandonedCartAutomation::KEY);
        $this->assertInstanceOf(AbandonedCartAutomation::class, $automation);

        return $automation;
    }

    private function deliver(): void
    {
        app(AutomationSender::class)->sendBatch(100);
    }

    /**
     * Um carrinho de `$user` (ou de ninguem) com uma linha, escrito pela
     * ultima vez ha `$hoursAgo` horas.
     */
    private function cart(?User $user, float $hoursAgo = 30, bool $withItems = true): Cart
    {
        $at = now()->subMinutes((int) round($hoursAgo * 60));
        $cart = Cart::factory()->create(['user_id' => $user?->id, 'created_at' => $at, 'updated_at' => $at]);

        if ($withItems) {
            CartItem::factory()->for($cart)->create(['created_at' => $at, 'updated_at' => $at]);
        }

        return $cart;
    }

    /** Um cliente da base (CustomerBase), com a compra paga de ha um mes. */
    private function customer(string $email, string $name = 'Ana Silva'): User
    {
        $user = User::factory()->create(['email' => $email, 'name' => $name]);
        $order = Order::factory()->paid()->channel('website')->create([
            'user_id' => $user->id,
            'email' => $email,
            'status' => 'shipped',
            'created_at' => now()->subMonth(),
        ]);
        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'customer' => null,
            'status' => 'completed',
            'marketing_opt_out' => false,
            'created_at' => now()->subMonth(),
        ]);

        return $user;
    }

    /** @return list<int> */
    private function dueIds(): array
    {
        return collect($this->automation()->due(CarbonImmutable::now()))
            ->map(fn (AutomationCandidate $candidate): int => $candidate->subjectId)
            ->sort()
            ->values()
            ->all();
    }

    private function openShop(): void
    {
        config(['access.store_open' => true]);
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        RateLimiter::clear('cart');
    }

    private function asGuest(): void
    {
        Auth::guard('customer')->forgetUser();
        Auth::guard('web')->forgetUser();
    }

    public function test_a_customer_cart_gets_the_user_and_a_guest_or_staff_write_lets_go(): void
    {
        $this->openShop();
        $cookie = (string) config('shop.cart.cookie');
        $variant = Variant::factory()->create(['price_cents' => 1000]);
        $other = Variant::factory()->create(['price_cents' => 500]);
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $bruno = User::factory()->create(['email' => 'bruno@exemplo.pt']);
        $admin = User::factory()->admin()->create();
        $production = User::factory()->production()->create();

        // Sem sessao, o carrinho nao e de ninguem.
        $response = $this->post('/carrinho/itens', ['variant_id' => $variant->id, 'qty' => 1]);
        $token = (string) $response->getCookie($cookie)?->getValue();
        $cart = Cart::query()->where('token', $token)->sole();
        $this->assertNull($cart->user_id);

        // A primeira escrita de um cliente com sessao grava-o.
        $this->actingAs($ana, 'customer')->withCookie($cookie, $token)
            ->post('/carrinho/itens', ['variant_id' => $other->id, 'qty' => 1]);
        $this->assertSame($ana->id, $cart->refresh()->user_id);

        // Uma escrita sem sessao, mais tarde, larga-o: num computador
        // partilhado, o email do carrinho abandonado da Ana podia levar o
        // que outra pessoa la pos.
        $this->asGuest();
        $item = $cart->items()->where('variant_id', $other->id)->sole();
        $this->withCookie($cookie, $token)->patch("/carrinho/itens/{$item->id}/quantidade", ['qty' => 2]);
        $this->assertSame(2, $item->refresh()->qty);
        $this->assertNull($cart->refresh()->user_id);

        // A equipa nunca: nem pela guarda da equipa, nem pela do cliente. E
        // tambem larga o dono que la estava.
        $this->actingAs($ana, 'customer')->withCookie($cookie, $token)
            ->post('/carrinho/codigo', ['promo_code' => 'ANA']);
        $this->assertSame($ana->id, $cart->refresh()->user_id);
        $this->asGuest();
        $this->actingAs($admin, 'web')->withCookie($cookie, $token)
            ->post('/carrinho/codigo', ['promo_code' => 'NADA']);
        $this->assertNull($cart->refresh()->user_id);
        $this->asGuest();
        $this->actingAs($ana, 'customer')->withCookie($cookie, $token)
            ->post('/carrinho/codigo', ['promo_code' => 'ANA']);
        $this->assertSame($ana->id, $cart->refresh()->user_id);
        $this->asGuest();
        $this->actingAs($production, 'customer')->withCookie($cookie, $token)
            ->delete('/carrinho/codigo/remover');
        $this->assertNull($cart->refresh()->user_id);

        // Outro cliente que escreve no mesmo carrinho passa a ser o dono.
        $this->asGuest();
        $this->actingAs($bruno, 'customer')->withCookie($cookie, $token)
            ->delete("/carrinho/itens/{$item->id}/remover");
        $this->assertSame($bruno->id, $cart->refresh()->user_id);

        // Apagar o utilizador nao toca no carrinho: sem chave estrangeira, o
        // id fica la, pendurado (o carrinho abandonado ignora-o).
        $bruno->delete();
        $this->assertSame($bruno->id, $cart->refresh()->user_id);
        $this->assertSame(1, $cart->items()->count());

        // Um carrinho novo (sem cookie) de um cliente com sessao ja nasce dele.
        $this->defaultCookies = [];
        $fresh = $this->actingAs($ana, 'customer')->post('/carrinho/itens', ['variant_id' => $variant->id, 'qty' => 1]);
        $created = Cart::query()->where('token', (string) $fresh->getCookie($cookie)?->getValue())->sole();
        $this->assertFalse($created->is($cart));
        $this->assertSame($ana->id, $created->user_id);
    }

    public function test_due_window_and_exclusions(): void
    {
        $ana = $this->customer('Ana@Exemplo.pt');
        $inside = $this->cart($ana, 30);
        $nearStart = $this->cart(User::factory()->create(['email' => 'bruno@exemplo.pt']), 24.25);
        $nearEnd = $this->cart(User::factory()->create(['email' => 'carla@exemplo.pt']), 71.5);

        // Fora da janela, vazio, de ninguem, da equipa, sem email, desativado.
        $this->cart(User::factory()->create(['email' => 'cedo@exemplo.pt']), 23);
        $this->cart(User::factory()->create(['email' => 'tarde@exemplo.pt']), 73);
        $this->cart(User::factory()->create(['email' => 'vazio@exemplo.pt']), 30, withItems: false);
        $this->cart(null, 30);
        $this->cart(User::factory()->admin()->create(['email' => 'admin@exemplo.pt']), 30);
        $this->cart(User::factory()->production()->create(['email' => 'producao@exemplo.pt']), 30);
        $this->cart(User::factory()->withoutEmail()->create(), 30);
        $this->cart(User::factory()->disabled()->create(['email' => 'desativado@exemplo.pt']), 30);

        // Do mesmo cliente, so o carrinho mais recente.
        $dora = User::factory()->create(['email' => 'dora@exemplo.pt']);
        $this->cart($dora, 60);
        $newest = $this->cart($dora, 30);

        // Um checkout deste carrinho nas ultimas 72 h tira-o; um mais antigo nao.
        $withCheckout = $this->cart(User::factory()->create(['email' => 'eva@exemplo.pt']), 30);
        Checkout::factory()->create(['cart_id' => $withCheckout->id, 'created_at' => now()->subHours(40)]);
        $oldCheckout = $this->cart(User::factory()->create(['email' => 'filipa@exemplo.pt']), 30);
        Checkout::factory()->create(['cart_id' => $oldCheckout->id, 'created_at' => now()->subHours(80)]);

        // Uma compra paga (ou por pagar no Multibanco) depois da ultima escrita.
        $gil = User::factory()->create(['email' => 'gil@exemplo.pt']);
        $this->cart($gil, 30);
        Order::factory()->paid()->create(['user_id' => $gil->id, 'email' => 'gil@exemplo.pt', 'created_at' => now()->subHours(20)]);
        $hugo = User::factory()->create(['email' => 'hugo@exemplo.pt']);
        $this->cart($hugo, 30);
        Order::factory()->create(['user_id' => $hugo->id, 'email' => 'hugo@exemplo.pt', 'status' => 'pending_payment', 'payment_status' => 'pending', 'created_at' => now()->subHours(20)]);
        // Uma compra de antes da ultima escrita nao conta (a da Ana, ha um mes).

        // Um a cada 14 dias por email: ha 10 dias ja teve um, ha 15 ja pode.
        $this->cart(User::factory()->create(['email' => 'ines@exemplo.pt']), 30);
        AutomationRun::factory()->create(['automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => 999_001, 'email' => 'ines@exemplo.pt', 'created_at' => now()->subDays(10)]);
        $again = $this->cart(User::factory()->create(['email' => 'joana@exemplo.pt']), 30);
        AutomationRun::factory()->create(['automation' => AbandonedCartAutomation::KEY, 'subject_type' => 'cart', 'subject_id' => 999_002, 'email' => 'joana@exemplo.pt', 'created_at' => now()->subDays(15)]);
        // A corrida de outra automacao nao conta.
        $otherRun = $this->cart(User::factory()->create(['email' => 'luis@exemplo.pt']), 30);
        AutomationRun::factory()->create(['automation' => 'abandoned_payment', 'email' => 'luis@exemplo.pt', 'created_at' => now()->subDay()]);

        $expected = collect([$inside, $nearStart, $nearEnd, $newest, $oldCheckout, $again, $otherRun])
            ->map(fn (Cart $cart): int => $cart->id)->sort()->values()->all();
        $this->assertSame($expected, $this->dueIds());

        foreach ($this->automation()->due(CarbonImmutable::now()) as $candidate) {
            $this->assertSame('cart', $candidate->subjectType);
            $this->assertSame(1, $candidate->step);
            $this->assertSame(now()->toDateTimeString(), $candidate->runAt->toDateTimeString());

            if ($candidate->subjectId === $inside->id) {
                // O email da conta, normalizado, e a familia pela regra D1(a).
                $this->assertSame('ana@exemplo.pt', $candidate->email);
                $this->assertSame(EmailFamily::CUSTOMER, $candidate->family);
            }
        }

        // O varrimento agenda uma vez, corra as vezes que correr.
        $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now());
        $this->assertSame(7, AutomationRun::query()->where('automation', AbandonedCartAutomation::KEY)->whereIn('subject_id', $expected)->count());
        $runs = AutomationRun::query()->count();
        $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now());
        $this->assertSame($runs, AutomationRun::query()->count());

        $this->travel(1)->hours();
        $this->assertSame(0, $this->automations()->dueCount(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
    }

    public function test_a_deleted_user_leaves_a_dangling_cart_that_never_applies(): void
    {
        $user = $this->customer('cliente@exemplo.pt');
        $cart = $this->cart($user);
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->sole();

        // Sem chave estrangeira: o id fica no carrinho, sem utilizador.
        $user->delete();
        $this->assertSame($user->id, $cart->refresh()->user_id);

        $this->assertNotContains($cart->id, $this->dueIds());
        $this->assertFalse($this->automation()->stillApplies($run));
    }

    public function test_family_follows_d1a_and_without_base_no_email(): void
    {
        $client = $this->cart($this->customer('cliente@exemplo.pt'));
        $reader = $this->cart(User::factory()->create(['email' => 'leitor@exemplo.pt']));
        NewsletterSubscription::factory()->create(['email' => 'leitor@exemplo.pt', 'topics' => NewsletterTopics::ALL]);
        $nobody = $this->cart(User::factory()->create(['email' => 'ninguem@exemplo.pt']));

        $families = collect($this->automation()->due(CarbonImmutable::now()))
            ->mapWithKeys(fn (AutomationCandidate $candidate): array => [$candidate->subjectId => $candidate->family])
            ->sortKeys()->all();
        $this->assertSame([$client->id => EmailFamily::CUSTOMER, $reader->id => EmailFamily::MARKETING, $nobody->id => null], $families);

        $this->assertSame(2, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->where('subject_id', $nobody->id)->sole();
        $this->assertSame(GateDecision::REASON_NO_BASE, $run->skip_reason);
        $this->assertSame(0, OutboundEmail::query()->where('automation_run_id', $run->id)->count());

        $this->deliver();
        Mail::assertSent(AbandonedCartMail::class, 2);

        // So o de marketing leva "Escolher os temas", com o link assinado.
        $subscription = NewsletterSubscription::query()->where('email', 'leitor@exemplo.pt')->sole();
        $preferences = app(Subscriptions::class)->preferencesUrl($subscription);
        Mail::assertSent(AbandonedCartMail::class, function (AbandonedCartMail $sent) use ($preferences): bool {
            $html = $sent->render();

            return $sent->hasTo('leitor@exemplo.pt')
                && str_contains($html, 'Escolher os temas')
                && str_contains($html, e($preferences));
        });
        Mail::assertSent(AbandonedCartMail::class, fn (AbandonedCartMail $sent): bool => $sent->hasTo('cliente@exemplo.pt'));
        // Nenhum email do cliente (ofertas da conta, sem temas) leva o link.
        $this->assertSame([], Mail::sent(AbandonedCartMail::class, fn (AbandonedCartMail $sent): bool => $sent->hasTo('cliente@exemplo.pt')
            && str_contains($sent->render(), 'Escolher os temas'))->all());
    }

    public function test_v1_subscribers_get_no_abandoned_reminder(): void
    {
        // Uma inscricao v1 (sem temas) so aceitou o resumo mensal, e uma que
        // nao escolheu os lembretes tambem nao: nenhuma e base para o
        // carrinho como marketing. A corrida fica, sem email.
        $reader = $this->cart(User::factory()->create(['email' => 'antigo@exemplo.pt']));
        NewsletterSubscription::factory()->create(['email' => 'antigo@exemplo.pt', 'consent_version' => 1, 'topics' => null]);
        $chosen = $this->cart(User::factory()->create(['email' => 'escolheu@exemplo.pt']));
        NewsletterSubscription::factory()->create(['email' => 'escolheu@exemplo.pt', 'topics' => [NewsletterTopics::MONTHLY, NewsletterTopics::NEWS]]);

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));

        foreach ([$reader, $chosen] as $cart) {
            $run = AutomationRun::query()->where('subject_id', $cart->id)->sole();
            $this->assertNull($run->family);
            $this->assertSame(GateDecision::REASON_NO_BASE, $run->skip_reason);
        }
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_a_customer_who_unticked_the_reminders_gets_no_abandoned_cart(): void
    {
        // Clientes da base: a regra D1(a) dava `customer`, mas quem tem uma
        // inscricao v2 que tirou os lembretes disse que nao os quer.
        $unticked = $this->cart($this->customer('desmarcou@exemplo.pt'));
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::MONTHLY, NewsletterTopics::NEWS])->create(['email' => 'desmarcou@exemplo.pt']);
        // Com os lembretes, ou com uma v1 (sem temas), como ate aqui.
        $ticked = $this->cart($this->customer('quer@exemplo.pt'));
        NewsletterSubscription::factory()->withTopics([NewsletterTopics::REMINDERS])->create(['email' => 'quer@exemplo.pt']);
        $legacy = $this->cart($this->customer('antigo@exemplo.pt'));
        NewsletterSubscription::factory()->legacy()->create(['email' => 'antigo@exemplo.pt']);
        // Uma inscricao que saiu ou esta por confirmar nao conta: como ate aqui.
        $left = $this->cart($this->customer('saiu@exemplo.pt'));
        NewsletterSubscription::factory()->unsubscribed()->withTopics([NewsletterTopics::NEWS])->create(['email' => 'saiu@exemplo.pt']);

        $families = collect($this->automation()->due(CarbonImmutable::now()))
            ->mapWithKeys(fn (AutomationCandidate $candidate): array => [$candidate->subjectId => $candidate->family])
            ->all();
        $this->assertNull($families[$unticked->id]);
        $this->assertSame(EmailFamily::CUSTOMER, $families[$ticked->id]);
        $this->assertSame(EmailFamily::CUSTOMER, $families[$legacy->id]);
        $this->assertSame(EmailFamily::CUSTOMER, $families[$left->id]);

        $this->assertSame(3, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->where('subject_id', $unticked->id)->sole();
        $this->assertSame(GateDecision::REASON_NO_BASE, $run->skip_reason);
        $this->assertSame(0, OutboundEmail::query()->where('automation_run_id', $run->id)->count());

        $this->deliver();
        Mail::assertSent(AbandonedCartMail::class, 3);
        Mail::assertNotSent(AbandonedCartMail::class, fn (AbandonedCartMail $mail): bool => $mail->hasTo('desmarcou@exemplo.pt'));
    }

    public function test_unticking_the_reminders_after_scheduling_skips_at_send_time(): void
    {
        $this->cart($this->customer('cliente@exemplo.pt'));
        $subscription = NewsletterSubscription::factory()->create(['email' => 'cliente@exemplo.pt']);
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::CUSTOMER, AutomationRun::query()->sole()->family);

        // Entre o agendamento e a saida, tira os lembretes no centro de
        // preferencias.
        $this->travel(5)->minutes();
        app(Subscriptions::class)->updateTopics($subscription, [NewsletterTopics::MONTHLY]);
        $this->assertFalse($this->automation()->stillApplies(AutomationRun::query()->sole()));
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    /**
     * O que muda entre o agendamento e a saida.
     *
     * @return array<string, array{0: Closure(Cart): void, 1: string}>
     */
    public static function reasonsToSkip(): array
    {
        return [
            'a checkout of the cart' => [fn (Cart $cart) => Checkout::factory()->create(['cart_id' => $cart->id]), GateDecision::REASON_NO_LONGER_APPLIES],
            'a paid order' => [fn (Cart $cart) => Order::factory()->paid()->create(['user_id' => $cart->user_id, 'email' => 'outro@exemplo.pt']), GateDecision::REASON_NO_LONGER_APPLIES],
            'a paid order with the email' => [fn (Cart $cart) => Order::factory()->paid()->create(['email' => 'Cliente@Exemplo.pt']), GateDecision::REASON_NO_LONGER_APPLIES],
            'the cart was emptied' => [fn (Cart $cart) => $cart->items()->delete(), GateDecision::REASON_NO_LONGER_APPLIES],
            'the cart was pruned' => [fn (Cart $cart) => $cart->delete(), GateDecision::REASON_NO_LONGER_APPLIES],
            'the cart changed owner' => [fn (Cart $cart) => $cart->forceFill(['user_id' => User::factory()->create()->id])->save(), GateDecision::REASON_NO_LONGER_APPLIES],
            'the user was disabled' => [fn (Cart $cart) => User::query()->whereKey($cart->user_id)->update(['disabled_at' => now()]), GateDecision::REASON_NO_LONGER_APPLIES],
            'a newer cart with items elsewhere' => [fn (Cart $cart) => CartItem::factory()->for(Cart::factory()->create(['user_id' => $cart->user_id]))->create(), GateDecision::REASON_NO_LONGER_APPLIES],
            'the automation was turned off' => [fn (Cart $cart) => app(Automations::class)->disable(AbandonedCartAutomation::KEY, null), GateDecision::REASON_AUTOMATION_OFF],
        ];
    }

    /**
     * @param  Closure(Cart): void  $change
     */
    #[DataProvider('reasonsToSkip')]
    public function test_checkout_after_scheduling_skips(Closure $change, string $reason): void
    {
        $cart = $this->cart($this->customer('cliente@exemplo.pt'));
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertTrue($this->automation()->stillApplies(AutomationRun::query()->sole()));

        $this->travel(5)->minutes();
        $change($cart);
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame($reason, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_a_newer_active_cart_of_the_same_user_blocks_the_old_one(): void
    {
        // A Ana deixou um carrinho ha 30 h, mas tem outro com pecas, mexido
        // ha 2 h (noutro dispositivo): o antigo nao e um abandono.
        $ana = $this->customer('ana@exemplo.pt');
        $old = $this->cart($ana, 30);
        $this->cart($ana, 2);

        // Um carrinho mais recente mas vazio nao conta.
        $bruno = User::factory()->create(['email' => 'bruno@exemplo.pt']);
        $kept = $this->cart($bruno, 30);
        $this->cart($bruno, 2, withItems: false);

        // Um carrinho mais antigo, fora da janela, tambem nao.
        $carla = User::factory()->create(['email' => 'carla@exemplo.pt']);
        $alsoKept = $this->cart($carla, 30);
        $this->cart($carla, 100);

        // Nem o carrinho recente de outra pessoa.
        $this->cart(User::factory()->create(['email' => 'dora@exemplo.pt']), 2);

        $this->assertSame([$kept->id, $alsoKept->id], $this->dueIds());
        $this->assertNotContains($old->id, $this->dueIds());
    }

    public function test_a_cart_touched_after_scheduling_skips(): void
    {
        $cart = $this->cart($this->customer('cliente@exemplo.pt'));
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->sole();
        $this->assertTrue($this->automation()->stillApplies($run));

        // O cliente voltou ao carrinho: ja nao esta abandonado.
        $this->travel(5)->minutes();
        $cart->touch();
        $this->assertFalse($this->automation()->stillApplies($run));
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_the_mail_lists_items_has_the_link_and_the_opt_out(): void
    {
        $user = $this->customer('cliente@exemplo.pt', 'Ana Silva');
        $cart = $this->cart($user, 30, withItems: false);
        $vase = Product::factory()->create(['name' => 'Vaso Geométrico']);
        CartItem::factory()->for($cart)->create([
            'variant_id' => Variant::factory()->for($vase)->create([
                'size_label' => 'Grande',
                'color_id' => Color::factory()->create(['name' => 'Azul'])->id,
                'price_cents' => 1500,
            ])->id,
            'qty' => 2,
        ]);
        CartItem::factory()->for($cart)->create([
            'variant_id' => Variant::factory()->for(Product::factory()->create(['name' => 'Marcador de livro']))->create(['price_cents' => 1500])->id,
        ]);
        $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now());
        $this->deliver();

        $mail = null;
        Mail::assertSent(AbandonedCartMail::class, function (AbandonedCartMail $sent) use (&$mail): bool {
            $mail = $sent;

            return $sent->hasTo('cliente@exemplo.pt');
        });
        $this->assertInstanceOf(AbandonedCartMail::class, $mail);
        $mail->assertHasSubject('Deixaste peças no carrinho da 12studio');

        // O link: assinado sobre o caminho, com o host do APP_URL, 14 dias,
        // so o id do carrinho (nem o token nem o email).
        $url = $mail->recoverUrl;
        $this->assertStringStartsWith("https://loja.test/carrinho/retomar/{$cart->id}?", $url);
        $this->assertTrue(URL::hasValidRelativeSignature(Request::create($url)));
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame((string) now()->addDays(14)->getTimestamp(), $query['expires']);
        $this->assertStringNotContainsString($cart->token, $url);
        $this->assertStringNotContainsStringIgnoringCase('cliente', $url);

        ['html' => $html, 'text' => $text] = $this->renderMail($mail);

        foreach ([$html, $text] as $part) {
            $this->assertStringContainsString('Olá Ana Silva, guardámos o teu carrinho.', $part);
            $this->assertStringContainsString('Vaso Geométrico', $part);
            $this->assertStringContainsString('Azul · Grande', $part);
            $this->assertStringContainsString('× 2', $part);
            $this->assertStringContainsString('Marcador de livro', $part);
            $this->assertStringContainsString('Voltar ao carrinho', $part);
            $this->assertStringContainsString('/carrinho/retomar/'.$cart->id, $part);
            $this->assertStringNotContainsString($cart->token, $part);
            $this->assertStringContainsString('/ofertas/sair/', $part);
            // A saida e neutra: este email nao e uma oferta.
            $this->assertStringContainsString('Se não quiseres receber mais emails destes,', $part);
            $this->assertStringContainsString('sai aqui', $part);
            $this->assertStringNotContainsString('ofertas,', $part);
            // Sem precos (podem ter mudado).
            $this->assertStringNotContainsString('€', $part);
            $this->assertStringNotContainsString('15,00', $part);
        }

        $headers = $mail->headers()->text;
        $this->assertSame(EmailFamily::CUSTOMER, $headers[EmailFamily::HEADER]);
        $this->assertSame('abandoned_cart', $headers[EmailFamily::KIND_HEADER]);
        $this->assertStringContainsString('/ofertas/sair/', $headers['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
    }

    /**
     * Um carrinho de visitante (sem `user_id`) com uma linha, mexido ha
     * `$hoursAgo` horas, a que se deu o email ha `$emailHoursAgo` (por
     * omissao, no mesmo momento), com a caixa marcada ou nao.
     */
    private function guestCart(string $email = 'ana@exemplo.pt', bool $wantsReminder = true, float $hoursAgo = 30, ?float $emailHoursAgo = null, ?string $mode = null): Cart
    {
        $cart = $this->cart(null, $hoursAgo);
        // O modo que a pagina mostrou (R15); por omissao, a caixa de pedido.
        app(CartEmail::class)->remember($cart, $email, $wantsReminder, 'pt', mode: $mode ?? 'opt_in');

        // O remember grava `email_at` agora; recua-o (nao toca em `updated_at`).
        DB::table('carts')->where('id', $cart->id)->update([
            'email_at' => now()->subMinutes((int) round(($emailHoursAgo ?? $hoursAgo) * 60)),
        ]);

        return $cart->refresh();
    }

    private function runOf(Cart $cart): AutomationRun
    {
        return AutomationRun::query()->where('subject_type', 'cart')->where('subject_id', $cart->id)->sole();
    }

    private function assertNoRunFor(Cart $cart): void
    {
        $this->assertFalse(AutomationRun::query()->where('subject_type', 'cart')->where('subject_id', $cart->id)->exists());
    }

    public function test_visitante_que_marcou_a_caixa_recebe_um_lembrete(): void
    {
        $cart = $this->guestCart('Ana@Exemplo.pt');

        $this->assertSame([$cart->id], $this->dueIds());
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::REMINDER, $this->runOf($cart)->family);

        $this->deliver();

        Mail::assertSent(AbandonedCartMail::class, 1);
        Mail::assertSent(AbandonedCartMail::class, function (AbandonedCartMail $sent): bool {
            $headers = $sent->familyHeaders();

            return $sent->hasTo('ana@exemplo.pt')
                && $headers[EmailFamily::HEADER] === EmailFamily::REMINDER
                && str_contains($sent->render(), 'lembretes/sair/')
                && str_contains($sent->headers()->text['List-Unsubscribe'], 'lembretes/sair/');
        });
    }

    public function test_visitante_sem_caixa_fica_no_base(): void
    {
        $cart = $this->guestCart('ana@exemplo.pt', wantsReminder: false);

        // R16: sem familia, um carrinho de visitante nem e candidato, e nenhuma
        // corrida guarda o email (que pode ser de um estranho) 24 meses.
        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));

        $this->assertNoRunFor($cart);
        $this->assertSame(0, AutomationRun::query()->where('email', 'ana@exemplo.pt')->count());
        $this->deliver();
        Mail::assertNothingOutgoing();
    }

    public function test_o_email_de_um_cliente_num_carrinho_de_visitante_sem_caixa_nao_tira_o_lembrete_da_conta(): void
    {
        $user = $this->customer('cliente@exemplo.pt');
        // Alguem escreve o email do cliente num carrinho de visitante, sem a caixa.
        $guest = $this->guestCart('Cliente@Exemplo.pt', wantsReminder: false, hoursAgo: 30);

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertNoRunFor($guest);

        // Dias depois, o cliente deixa o carrinho da propria conta: dentro
        // dos 14 dias, o lembrete dele sai na mesma.
        $this->travel(4)->days();
        $account = $this->cart($user, 30);
        $this->assertSame([$account->id], $this->dueIds());
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::CUSTOMER, $this->runOf($account)->family);
    }

    public function test_visitante_sem_caixa_com_interruptor_recebe(): void
    {
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->guestCart('ana@exemplo.pt', wantsReminder: false, mode: 'opt_out');

        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::REMINDER, $this->runOf($cart)->family);

        $this->deliver();
        Mail::assertSent(AbandonedCartMail::class, fn (AbandonedCartMail $sent): bool => $sent->hasTo('ana@exemplo.pt') && str_contains($sent->render(), 'lembretes/sair/'));
    }

    public function test_visitante_que_deu_o_email_em_opt_in_nao_entra_na_rota_b(): void
    {
        // R15: a caixa que viu era a de pedido, e nao a marcou.
        $cart = $this->guestCart('ana@exemplo.pt', wantsReminder: false, mode: 'opt_in');
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);

        $this->assertSame([], $this->dueIds());
        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertNoRunFor($cart);
    }

    public function test_visitante_que_recusou_com_interruptor_nao_recebe(): void
    {
        app(SettingService::class)->set(CartReminderSwitch::KEY, true);
        $cart = $this->guestCart('ana@exemplo.pt', wantsReminder: false, mode: 'opt_out');
        app(CartEmail::class)->refuse($cart, 'ana@exemplo.pt', 'pt');

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertNoRunFor($cart);
        $this->deliver();
        Mail::assertNothingOutgoing();
    }

    public function test_email_de_cliente_da_base_num_carrinho_de_visitante_sem_caixa_nao_recebe(): void
    {
        $this->customer('Cliente@Exemplo.pt');
        $cart = $this->guestCart('cliente@exemplo.pt', wantsReminder: false);

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertNoRunFor($cart);
        $this->deliver();
        Mail::assertNothingOutgoing();
    }

    public function test_email_de_cliente_da_base_num_carrinho_de_visitante_com_caixa_sai_como_reminder(): void
    {
        $this->customer('cliente@exemplo.pt');
        NewsletterSubscription::factory()->create(['email' => 'cliente@exemplo.pt', 'topics' => NewsletterTopics::ALL]);
        $cart = $this->guestCart('cliente@exemplo.pt');

        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::REMINDER, $this->runOf($cart)->family);
    }

    public function test_um_carrinho_de_visitante_nao_esconde_o_da_conta_do_cliente(): void
    {
        $user = $this->customer('cliente@exemplo.pt');
        $account = $this->cart($user, 60);
        $this->guestCart('cliente@exemplo.pt', hoursAgo: 30);

        $this->assertSame([$account->id], $this->dueIds());
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $run = AutomationRun::query()->sole();
        $this->assertSame($account->id, $run->subject_id);
        $this->assertSame(EmailFamily::CUSTOMER, $run->family);
    }

    public function test_um_carrinho_mais_recente_da_conta_tira_o_do_visitante_ao_sair(): void
    {
        $guest = $this->guestCart('cliente@exemplo.pt', hoursAgo: 30);
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertTrue($this->automation()->stillApplies($this->runOf($guest)));

        $this->travel(5)->minutes();
        $this->cart(User::factory()->create(['email' => 'Cliente@exemplo.pt']), 0.05);

        $this->assertFalse($this->automation()->stillApplies($this->runOf($guest)));
    }

    public function test_o_email_da_equipa_com_a_caixa_nao_e_agendado(): void
    {
        User::factory()->admin()->create(['email' => 'chefe@exemplo.pt']);
        User::factory()->production()->create(['email' => 'oficina@exemplo.pt']);
        $admin = $this->guestCart('Chefe@Exemplo.pt');
        $production = $this->guestCart('oficina@exemplo.pt');

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertNoRunFor($admin);
        $this->assertNoRunFor($production);

        // Nem ao sair, se a pessoa passar a equipa depois de agendada.
        $late = $this->guestCart('tarde@exemplo.pt');
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        User::factory()->admin()->create(['email' => 'tarde@exemplo.pt']);
        $this->assertFalse($this->automation()->stillApplies($this->runOf($late)));
    }

    public function test_quem_pediu_nao_quero_mais_lembretes_nao_e_agendado(): void
    {
        ReminderOptOut::add('ana@exemplo.pt');
        $cart = $this->guestCart('ana@exemplo.pt');

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertNoRunFor($cart);
    }

    public function test_o_rodape_do_lembrete_diz_a_razao_certa_e_nao_a_de_cliente(): void
    {
        $this->guestCart('ana@exemplo.pt');
        $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now());
        $this->deliver();

        Mail::assertSent(AbandonedCartMail::class, function (AbandonedCartMail $sent): bool {
            $html = $sent->render();

            return str_contains($html, 'deixaste este endereço ao finalizar uma compra na loja')
                && str_contains($html, 'É o único lembrete desta compra')
                && str_contains($html, 'Não quero mais lembretes')
                && str_contains($html, 'lembretes/sair/')
                && ! str_contains($html, 'compraste');
        });
    }

    public function test_quem_recusou_as_ofertas_nao_recebe_nem_com_a_caixa(): void
    {
        $user = $this->customer('ana@exemplo.pt');
        $user->forceFill(['marketing_opt_out_at' => now()])->save();
        $this->guestCart('ana@exemplo.pt');

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(0, AutomationRun::query()->count());
    }

    public function test_um_so_lembrete_por_compra(): void
    {
        $older = $this->guestCart('ana@exemplo.pt', hoursAgo: 40);
        $newer = $this->guestCart('ana@exemplo.pt', hoursAgo: 30);
        // O mesmo email em maiusculas, guardado a mao (como um dado antigo).
        $upper = $this->guestCart('outra@exemplo.pt', hoursAgo: 50);
        DB::table('carts')->where('id', $upper->id)->update(['email' => 'ANA@Exemplo.pt']);

        $this->assertSame([$newer->id], $this->dueIds());
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(1, AutomationRun::query()->count());
        $this->assertNotSame($older->id, AutomationRun::query()->sole()->subject_id);
    }

    public function test_a_conta_tem_prioridade_entre_carrinho_de_cliente_e_de_visitante(): void
    {
        $user = $this->customer('ana@exemplo.pt');
        $account = $this->cart($user, 60);
        $this->guestCart('ana@exemplo.pt', hoursAgo: 30);

        // Os carrinhos de conta tem prioridade: o de visitante nao lhe tira o email.
        $this->assertSame([$account->id], $this->dueIds());
    }

    public function test_janela_do_visitante_conta_o_mais_tardio_entre_escrita_e_email(): void
    {
        // Criado ha 4 dias, mas o email deu-se ontem: esta na janela.
        $recent = $this->guestCart('ana@exemplo.pt', hoursAgo: 96, emailHoursAgo: 30);
        // Email ha 4 dias e sem atividade desde entao: fora.
        $this->guestCart('rui@exemplo.pt', hoursAgo: 96);
        // Email ainda agora (menos de 24 h), carrinho antigo: fora, ainda cedo.
        $this->guestCart('eva@exemplo.pt', hoursAgo: 30, emailHoursAgo: 2);
        // Sem email: nunca.
        $this->cart(null, 30);

        $this->assertSame([$recent->id], $this->dueIds());
    }

    public function test_pagou_depois_nao_recebe(): void
    {
        $this->guestCart('ana@exemplo.pt');
        Order::factory()->paid()->create(['email' => 'Ana@Exemplo.pt', 'created_at' => now()->subHours(5)]);

        $this->assertSame([], $this->dueIds());
    }

    public function test_ficou_a_pagar_no_multibanco_nao_recebe(): void
    {
        $this->guestCart('ana@exemplo.pt');
        Order::factory()->create(['email' => 'ana@exemplo.pt', 'status' => 'pending_payment', 'payment_status' => 'pending', 'created_at' => now()->subHours(5)]);

        $this->assertSame([], $this->dueIds());
    }

    public function test_houve_checkout_fica_para_o_pagamento_abandonado(): void
    {
        $cart = $this->guestCart('ana@exemplo.pt');
        Checkout::factory()->create(['cart_id' => $cart->id, 'created_at' => now()->subHours(40)]);

        $this->assertSame([], $this->dueIds());
    }

    public function test_desmarcou_depois_de_agendar_salta_ao_sair(): void
    {
        $cart = $this->guestCart('ana@exemplo.pt');
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));

        $this->travel(5)->minutes();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', false, 'pt');
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        // O stillApplies deixa o consentimento ao gate.
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_email_expirado_ao_fim_de_30_dias_nao_sai(): void
    {
        $cart = $this->guestCart('ana@exemplo.pt');
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));

        $this->travel(5)->minutes();
        // O que o carts:forget-emails faz ao carrinho.
        DB::table('carts')->where('id', $cart->id)->update(['email' => null, 'email_at' => null, 'reminder_consent_id' => null]);
        $this->assertFalse($this->automation()->stillApplies($this->runOf($cart)));
        $this->deliver();

        $this->assertSame(OutboundEmail::STATUS_SKIPPED, OutboundEmail::query()->sole()->status);
        Mail::assertNothingOutgoing();
    }

    public function test_carrinho_de_visitante_com_outro_email_agora_nao_sai(): void
    {
        $cart = $this->guestCart('ana@exemplo.pt');
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertTrue($this->automation()->stillApplies($this->runOf($cart)));

        DB::table('carts')->where('id', $cart->id)->update(['email' => 'rui@exemplo.pt']);
        $this->assertFalse($this->automation()->stillApplies($this->runOf($cart)));
    }

    public function test_o_visitante_leva_a_lingua_do_consentimento_e_saudacao_sem_nome(): void
    {
        $cart = $this->guestCart('ana@exemplo.pt');
        $cart->reminderConsent?->forceFill(['locale' => 'en'])->save();
        // A lingua gravada so vale com a loja a mudar de lingua; aqui basta a corrida.
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame('en', OutboundEmail::query()->sole()->locale);

        foreach (['pt' => 'cliente', 'es' => 'cliente', 'en' => 'there', 'fr' => 'à toi'] as $locale => $word) {
            $mail = new AbandonedCartMail(null, [], EmailFamily::REMINDER, 'https://loja.test/r', 'https://loja.test/sair');
            $mail->locale($locale);
            $this->assertStringNotContainsString('Ana', $mail->render());
            $this->assertStringContainsString($word, $mail->render(), $locale);
        }
    }

    public function test_uma_recusa_de_ofertas_antiga_vale_mesmo_com_um_checkout_mais_recente_sem_ela(): void
    {
        // Recusou as ofertas num "Pagar" antigo; um checkout mais recente sem
        // a caixa nao apaga essa recusa.
        Checkout::factory()->create([
            'customer' => ['name' => 'Ana', 'email' => 'Ana@Exemplo.pt', 'phone' => '912345678', 'nif' => null],
            'status' => 'expired', 'marketing_opt_out' => true, 'created_at' => now()->subDays(20),
        ]);
        Checkout::factory()->create([
            'customer' => ['name' => 'Ana', 'email' => 'ana@exemplo.pt', 'phone' => '912345678', 'nif' => null],
            'status' => 'expired', 'marketing_opt_out' => false, 'created_at' => now()->subDays(10),
        ]);
        $cart = $this->guestCart('ana@exemplo.pt');

        $this->assertSame(0, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertNoRunFor($cart);
    }

    public function test_nao_quero_mais_lembretes_depois_de_agendar_salta_ao_sair_em_qualquer_familia(): void
    {
        // Um carrinho da conta de um cliente (familia `customer`), em fila.
        $cart = $this->cart($this->customer('cliente@exemplo.pt'));
        $this->assertSame(1, $this->automations()->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        $this->assertSame(EmailFamily::CUSTOMER, $this->runOf($cart)->family);

        // Carrega em "Nao quero mais lembretes" (num lembrete de outra compra).
        $this->travel(5)->minutes();
        ReminderOptOut::add('Cliente@Exemplo.pt');
        $this->assertFalse($this->automation()->stillApplies($this->runOf($cart)));
        $this->deliver();

        $row = OutboundEmail::query()->sole();
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $row->status);
        $this->assertSame(GateDecision::REASON_NO_LONGER_APPLIES, $row->skip_reason);
        Mail::assertNothingOutgoing();
    }

    public function test_preview_with_sample_data(): void
    {
        $definition = TemplateCatalog::get('abandoned_cart');
        $this->assertSame(['nome', 'marca'], array_keys($definition->variables));
        $this->assertSame(['subject', 'intro', 'outro'], $definition->fieldNames());
        $this->assertSame(['default' => 'Normal'], TemplatePreview::variants('abandoned_cart'));
        $this->assertSame(['abandoned_cart'], $this->automation()->templateKeys());

        $admin = User::factory()->admin()->create();

        $html = (string) $this->actingAs($admin)->get(route('admin.marketing.templates.preview', ['key' => 'abandoned_cart']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('Deixaste peças no carrinho da 12studio'))
            ->getContent();

        $this->assertStringContainsString('Olá Ana Silva, guardámos o teu carrinho.', $html);
        $this->assertStringContainsString('Vaso Geométrico', $html);
        $this->assertStringContainsString('Voltar ao carrinho', $html);
        // Links inertes: so a loja.
        $this->assertStringNotContainsString('carrinho/retomar', $html);
        $this->assertStringNotContainsString('signature=', $html);
        $this->assertDatabaseCount('carts', 0);
    }
}
