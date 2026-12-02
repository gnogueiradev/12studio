<?php

namespace Tests\Feature\Email;

use App\Email\Locale\LocalizedEmails;
use App\Email\Locale\MailLocale;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Onde se decide a lingua de um email: a guardada, a que a loja tem ligada, e
 * o interruptor que a deixa valer.
 */
class MailLocaleTest extends TestCase
{
    use RefreshDatabase;

    public function test_pick_returns_the_first_enabled_known_locale_or_the_default(): void
    {
        $this->assertSame('fr', MailLocale::pick(null, 'xx', 'fr'));
        $this->assertSame('pt', MailLocale::pick());
        $this->assertSame('es', MailLocale::pick('es', 'fr'));

        // `fr` desligado na loja: cai no que vem a seguir e, no fim, no default.
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);

        $this->assertSame('pt', MailLocale::pick(null, 'xx', 'fr'));
        $this->assertSame('en', MailLocale::pick('fr', 'en'));
    }

    public function test_pick_ignores_the_switch(): void
    {
        $this->assertFalse(app(LocalizedEmails::class)->enabled());
        $this->assertSame('en', MailLocale::pick('en'));
    }

    public function test_effective_is_always_the_default_while_the_switch_is_off(): void
    {
        $switch = app(LocalizedEmails::class);

        $this->assertFalse($switch->enabled());
        $this->assertSame('pt', MailLocale::effective('en'));
        $this->assertSame('pt', MailLocale::effective(null));

        $switch->enable();
        $this->assertTrue($switch->enabled());
        $this->assertSame('en', MailLocale::effective('en'));
        $this->assertSame('pt', MailLocale::effective(null));
        $this->assertSame('pt', MailLocale::effective('xx'));

        // Ligado, mas a loja sem `fr`: sai em portugues.
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt', 'en']);
        $this->assertSame('pt', MailLocale::effective('fr'));

        $switch->disable();
        $this->assertFalse($switch->enabled());
        $this->assertSame('pt', MailLocale::effective('en'));
    }

    public function test_the_switch_is_stored_under_a_fixed_key_and_starts_off(): void
    {
        $this->assertSame('emails.localized', LocalizedEmails::KEY);
        $this->assertFalse(app(SettingService::class)->get(LocalizedEmails::KEY, false));
    }

    public function test_is_default(): void
    {
        $this->assertTrue(MailLocale::isDefault('pt'));
        $this->assertFalse(MailLocale::isDefault('en'));
    }

    public function test_for_order_falls_back_from_order_to_checkout_to_user(): void
    {
        $user = User::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'fr']);

        // 1. A da propria encomenda.
        $order = Order::factory()->channel('website')->create(['email' => 'ana@exemplo.pt', 'locale' => 'es']);
        Checkout::factory()->create(['order_id' => $order->id, 'locale' => 'en']);
        $this->assertSame('es', MailLocale::forOrder($order));

        // 2. Sem a da encomenda, a do checkout que a criou.
        $order->forceFill(['locale' => null])->save();
        $this->assertSame('en', MailLocale::forOrder($order->refresh()));

        // 3. Sem checkout, a da conta com o mesmo email normalizado.
        Checkout::query()->delete();
        $this->assertSame('fr', MailLocale::forOrder($order->refresh()));

        // 4. Nada.
        $user->forceFill(['locale' => null])->save();
        $this->assertNull(MailLocale::forOrder($order->refresh()));
    }

    public function test_for_order_does_not_apply_the_switch_or_the_shop_locales(): void
    {
        $order = Order::factory()->channel('website')->create(['locale' => 'fr']);
        app(SettingService::class)->set(StoreSettings::KEY_LOCALES, ['pt']);

        // Devolve o que esta guardado; quem manda passa-o por `effective()`.
        $this->assertSame('fr', MailLocale::forOrder($order));
        $this->assertSame('pt', MailLocale::effective(MailLocale::forOrder($order)));
    }

    public function test_for_checkout_and_for_user(): void
    {
        $checkout = Checkout::factory()->create(['locale' => 'es']);
        $this->assertSame('es', MailLocale::forCheckout($checkout));

        $user = User::factory()->create(['locale' => 'fr']);
        $this->assertSame('fr', MailLocale::forUser($user));
        $this->assertNull(MailLocale::forUser(User::factory()->create()));
    }

    public function test_for_subscription_prefers_its_own_then_the_users(): void
    {
        $user = User::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'fr']);
        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt', 'user_id' => $user->id, 'locale' => 'es']);

        $this->assertSame('es', MailLocale::forSubscription($subscription));

        $subscription->forceFill(['locale' => null])->save();
        $this->assertSame('fr', MailLocale::forSubscription($subscription->refresh()));

        // Sem `user_id` na inscricao, procura a conta pelo email.
        $subscription->forceFill(['user_id' => null])->save();
        $this->assertSame('fr', MailLocale::forSubscription($subscription->refresh()));

        $user->forceFill(['locale' => null])->save();
        $this->assertNull(MailLocale::forSubscription($subscription->refresh()));
    }

    public function test_for_email_matches_a_non_normalised_stored_email(): void
    {
        User::factory()->create(['email' => ' Ana@Exemplo.PT ', 'locale' => 'en']);

        $this->assertSame('en', MailLocale::forEmail('ana@exemplo.pt'));
        $this->assertSame('en', MailLocale::forEmail('  ANA@exemplo.pt'));
        $this->assertNull(MailLocale::forEmail('outra@exemplo.pt'));
    }

    public function test_for_email_falls_back_to_the_subscription(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt', 'locale' => 'es']);

        $this->assertSame('es', MailLocale::forEmail('Rui@Exemplo.pt'));

        // A conta ganha a inscricao.
        User::factory()->create(['email' => 'rui@exemplo.pt', 'locale' => 'fr']);
        $this->assertSame('fr', MailLocale::forEmail('rui@exemplo.pt'));
    }
}
