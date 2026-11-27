<?php

namespace Tests\Feature\PromoCodes;

use App\Models\Cart;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Services\PromoCodeValidator;
use App\Support\PromoCodeValidation as Validation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PromoCodeValidatorTest extends TestCase
{
    use RefreshDatabase;

    private function validate(string $code, int $subtotal = 3000, ?string $email = 'ana@example.com'): Validation
    {
        return app(PromoCodeValidator::class)->validate($code, $subtotal, $email);
    }

    public function test_a_valid_code_returns_the_discount(): void
    {
        PromoCode::factory()->create(['code' => 'OLA5', 'value' => 500]);

        $result = $this->validate('  ola5 ');

        $this->assertTrue($result->valid);
        $this->assertSame(500, $result->discountCents);
        $this->assertNull($result->reason);
    }

    public function test_an_unknown_code_is_refused(): void
    {
        $this->assertSame(Validation::NOT_FOUND, $this->validate('NADA')->reason);
    }

    public function test_an_expired_code_is_refused(): void
    {
        PromoCode::factory()->create(['code' => 'VELHO', 'expires_at' => now()->subMinute()]);

        $this->assertSame(Validation::EXPIRED, $this->validate('VELHO')->reason);
    }

    public function test_a_code_that_has_not_started_is_refused(): void
    {
        PromoCode::factory()->create(['code' => 'CEDO', 'starts_at' => now()->addDay()]);

        $this->assertSame(Validation::NOT_STARTED, $this->validate('CEDO')->reason);
    }

    public function test_an_inactive_code_is_refused(): void
    {
        PromoCode::factory()->create(['code' => 'DESLIGADO', 'is_active' => false]);

        $this->assertSame(Validation::INACTIVE, $this->validate('DESLIGADO')->reason);
    }

    public function test_a_subtotal_below_the_minimum_is_refused(): void
    {
        PromoCode::factory()->create(['code' => 'MIN20', 'min_subtotal_cents' => 2000]);

        $this->assertSame(Validation::BELOW_MINIMUM, $this->validate('MIN20', 1999)->reason);
        $this->assertTrue($this->validate('MIN20', 2000)->valid);
    }

    public function test_an_exhausted_code_is_refused(): void
    {
        $promoCode = PromoCode::factory()->create(['code' => 'ACABOU', 'max_uses' => 2]);
        $promoCode->forceFill(['uses_count' => 2])->save();

        $this->assertSame(Validation::EXHAUSTED, $this->validate('ACABOU')->reason);
    }

    public function test_a_code_already_used_by_the_email_is_refused(): void
    {
        $promoCode = PromoCode::factory()->create(['code' => 'UMAVEZ', 'single_use_per_email' => true]);
        PromoCodeRedemption::query()->create([
            'promo_code_id' => $promoCode->id,
            'order_id' => Order::factory()->create()->id,
            'email' => 'ana@example.com',
            'unique_email' => 'ana@example.com',
            'discount_cents' => 500,
        ]);

        $this->assertSame(Validation::ALREADY_USED, $this->validate('UMAVEZ', email: 'ANA@example.com')->reason);
        $this->assertTrue($this->validate('UMAVEZ', email: 'rui@example.com')->valid);
    }

    /*
     * Usos em curso. O uso so se regista quando a encomenda fica paga, e ate
     * la cada checkout aberto ou referencia Multibanco por pagar passava a
     * validacao: no pen testing de 2026-11-27, os 5 EUR de boas-vindas
     * davam para N referencias, todas pagas com desconto. Contam agora como
     * usos as compras abertas noutro carrinho e as encomendas por pagar.
     */

    public function test_an_unpaid_order_with_the_code_counts_as_a_use_of_the_email(): void
    {
        $promoCode = PromoCode::factory()->create(['code' => 'BEMVINDO', 'single_use_per_email' => true]);
        Order::factory()->create(['promo_code_id' => $promoCode->id, 'promo_code' => 'BEMVINDO', 'email' => 'Ana@Example.com']);

        $this->assertSame(Validation::ALREADY_USED, $this->validate('BEMVINDO')->reason);
        $this->assertTrue($this->validate('BEMVINDO', email: 'rui@example.com')->valid);
    }

    public function test_an_unpaid_order_counts_whatever_the_case_of_accented_letters(): void
    {
        // O lower() do SQLite so baixa ASCII: "ÁNA" e "ána" eram dois emails.
        $promoCode = PromoCode::factory()->create(['code' => 'BEMVINDO', 'single_use_per_email' => true]);
        Order::factory()->create(['promo_code_id' => $promoCode->id, 'email' => ' ÁNA@example.com ']);
        $checkout = Checkout::factory()->create(['promo_code_id' => $promoCode->id, 'cart_id' => Cart::factory()->create()->id]);
        $checkout->forceFill(['customer' => [...$checkout->customer, 'email' => 'JOÃO@example.com']])->save();

        $this->assertSame(Validation::ALREADY_USED, $this->validate('BEMVINDO', email: 'ána@example.com')->reason);
        $this->assertSame(Validation::ALREADY_USED, $this->validate('BEMVINDO', email: 'joão@example.com')->reason);

        // O mesmo "á" escrito decomposto (a + acento combinado, NFD).
        $this->assertSame(Validation::ALREADY_USED, $this->validate('BEMVINDO', email: "a\u{0301}na@example.com")->reason);
    }

    public function test_emails_are_compared_in_one_unicode_form(): void
    {
        $this->assertSame(PromoCode::normalizeEmail('ána@example.com'), PromoCode::normalizeEmail("A\u{0301}NA@example.com"));
        $this->assertSame('ana@example.com', PromoCode::normalizeEmail(' ANA@example.com '));
    }

    public function test_an_open_checkout_in_another_cart_counts_as_a_use_of_the_email(): void
    {
        $promoCode = PromoCode::factory()->create(['code' => 'BEMVINDO', 'single_use_per_email' => true]);
        $checkout = Checkout::factory()->create(['promo_code_id' => $promoCode->id, 'promo_code' => 'BEMVINDO', 'cart_id' => Cart::factory()->create()->id]);
        $checkout->forceFill(['customer' => [...$checkout->customer, 'email' => 'ANA@example.com']])->save();

        $this->assertSame(Validation::ALREADY_USED, $this->validate('BEMVINDO')->reason);
    }

    public function test_the_open_checkout_of_the_same_cart_does_not_count(): void
    {
        // O cliente que carrega em "Pagar" outra vez no mesmo carrinho: a
        // compra anterior expira-se a seguir, nao e um segundo uso.
        $promoCode = PromoCode::factory()->create(['code' => 'BEMVINDO', 'single_use_per_email' => true, 'max_uses' => 1]);
        $cart = Cart::factory()->create();
        $checkout = Checkout::factory()->create(['promo_code_id' => $promoCode->id, 'promo_code' => 'BEMVINDO', 'cart_id' => $cart->id]);
        $checkout->forceFill(['customer' => [...$checkout->customer, 'email' => 'ana@example.com']])->save();

        $result = app(PromoCodeValidator::class)->validate('BEMVINDO', 3000, 'ana@example.com', ['cart_id' => $cart->id], ignoreCartId: $cart->id);

        $this->assertTrue($result->valid);
    }

    public function test_unpaid_orders_and_open_checkouts_count_towards_the_maximum_uses(): void
    {
        $promoCode = PromoCode::factory()->create(['code' => 'DEZ', 'max_uses' => 3]);
        $promoCode->forceFill(['uses_count' => 1])->save();
        Order::factory()->create(['promo_code_id' => $promoCode->id, 'promo_code' => 'DEZ']);

        $this->assertTrue($this->validate('DEZ')->valid);

        Checkout::factory()->create(['promo_code_id' => $promoCode->id, 'promo_code' => 'DEZ', 'cart_id' => Cart::factory()->create()->id]);

        $this->assertSame(Validation::EXHAUSTED, $this->validate('DEZ')->reason);
    }

    public function test_an_open_checkout_whose_stripe_session_has_ended_does_not_count(): void
    {
        // Nada passa a compra a "expired" quando a sessao do Stripe caduca:
        // fica "open" ate ao prune (30 dias). Quem fechou a pagina do Stripe
        // nao pode perder o codigo, nem um codigo publico esgotar-se com
        // carrinhos abandonados.
        $promoCode = PromoCode::factory()->create(['code' => 'BEMVINDO', 'single_use_per_email' => true, 'max_uses' => 1]);
        $checkout = Checkout::factory()->create([
            'promo_code_id' => $promoCode->id,
            'cart_id' => Cart::factory()->create()->id,
            'expires_at' => now()->subMinute(),
        ]);
        $checkout->forceFill(['customer' => [...$checkout->customer, 'email' => 'ana@example.com']])->save();

        $this->assertTrue($this->validate('BEMVINDO')->valid);
    }

    public function test_an_open_checkout_holds_the_code_while_its_session_can_be_paid(): void
    {
        // Enquanto a sessao do Stripe se pode pagar, conta: tira-la antes
        // deixava um pagamento tardio passar o limite. O que encurta a
        // espera e a sessao mais curta nos codigos limitados (CheckoutTest).
        $promoCode = PromoCode::factory()->create(['code' => 'VINTE', 'max_uses' => 1]);
        Checkout::factory()->create([
            'promo_code_id' => $promoCode->id,
            'cart_id' => Cart::factory()->create()->id,
            'created_at' => now()->subMinutes(25),
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->assertSame(Validation::EXHAUSTED, $this->validate('VINTE')->reason);
    }

    public function test_paid_cancelled_and_expired_uses_do_not_count_twice(): void
    {
        // A paga ja esta no uses_count; a cancelada e a compra expirada ja nao
        // se podem pagar.
        $promoCode = PromoCode::factory()->create(['code' => 'DOIS', 'max_uses' => 2, 'single_use_per_email' => true]);
        $promoCode->forceFill(['uses_count' => 1])->save();
        Order::factory()->paid()->create(['promo_code_id' => $promoCode->id, 'email' => 'rui@example.com']);
        Order::factory()->create(['promo_code_id' => $promoCode->id, 'email' => 'ana@example.com', 'status' => 'cancelled']);
        $expired = Checkout::factory()->create(['promo_code_id' => $promoCode->id, 'status' => 'expired', 'cart_id' => Cart::factory()->create()->id]);
        $expired->forceFill(['customer' => [...$expired->customer, 'email' => 'ana@example.com']])->save();

        $this->assertTrue($this->validate('DOIS')->valid);
    }

    public function test_a_single_use_code_counts_per_inbox_not_per_alias(): void
    {
        // Reverificacao de 2026-11-28: "ana+1@" e "a.n.a@gmail.com" chegam a
        // mesma caixa e cada um levava o desconto "um por email" outra vez.
        $promoCode = PromoCode::factory()->create(['code' => 'UMAVEZ', 'single_use_per_email' => true]);
        PromoCodeRedemption::query()->create([
            'promo_code_id' => $promoCode->id,
            'order_id' => Order::factory()->create()->id,
            'email' => 'ana@gmail.com',
            'unique_email' => 'ana@gmail.com',
            'discount_cents' => 500,
        ]);
        Order::factory()->create(['promo_code_id' => $promoCode->id, 'email' => 'rui+loja@example.com']);

        $this->assertSame(Validation::ALREADY_USED, $this->validate('UMAVEZ', email: 'a.n.a+2@gmail.com')->reason);
        $this->assertSame(Validation::ALREADY_USED, $this->validate('UMAVEZ', email: 'rui@example.com')->reason);
        $this->assertTrue($this->validate('UMAVEZ', email: 'maria@example.com')->valid);
    }

    public function test_a_personal_code_only_works_for_its_email(): void
    {
        PromoCode::factory()->create(['code' => 'PESSOAL', 'email' => 'ana@example.com']);

        $this->assertSame(Validation::WRONG_EMAIL, $this->validate('PESSOAL', email: 'rui@example.com')->reason);
        $this->assertSame(Validation::EMAIL_REQUIRED, $this->validate('PESSOAL', email: null)->reason);
        $this->assertTrue($this->validate('PESSOAL', email: 'Ana@Example.com')->valid);
    }

    public function test_a_fixed_discount_is_never_more_than_the_subtotal(): void
    {
        PromoCode::factory()->create(['code' => 'GRANDE', 'value' => 5000]);

        $this->assertSame(1200, $this->validate('GRANDE', 1200)->discountCents);
    }

    public function test_a_percent_discount_rounds_to_the_cent(): void
    {
        PromoCode::factory()->percent(15)->create(['code' => 'QUINZE']);

        // 15 % de 9,99 € = 1,4985 €; 15 % de 10,10 € = 1,515 €.
        $this->assertSame(150, $this->validate('QUINZE', 999)->discountCents);
        $this->assertSame(152, $this->validate('QUINZE', 1010)->discountCents);
    }

    public function test_the_log_says_the_result_and_the_reason(): void
    {
        $log = Log::spy();
        $log->shouldReceive('channel')->with('api')->andReturnSelf();

        app(PromoCodeValidator::class)->validate('NADA', 100, 'ana@example.com', ['order_id' => 7]);

        $log->shouldHaveReceived('info')->withArgs(fn (string $message, array $context): bool => $context['code'] === 'NADA'
            && $context['order_id'] === 7
            && $context['result'] === 'refused'
            && $context['reason'] === Validation::NOT_FOUND
            && ! in_array('ana@example.com', $context, true));
    }
}
