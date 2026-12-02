<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterConfirmationMail;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use App\Newsletter\NewsletterTopics;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Aceitar a newsletter na conta e na pagina da compra. A conta prova o email
 * (inscreve logo); a pagina da compra nao (fica por confirmar).
 */
class JoinNewsletterTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
    }

    private function paidCheckout(string $email = 'ana@example.com'): Checkout
    {
        $order = Order::factory()->paid()->create(['email' => $email]);

        return Checkout::factory()->create(['order_id' => $order->id, 'status' => 'completed']);
    }

    public function test_the_account_switch_subscribes_and_unsubscribes(): void
    {
        $user = User::factory()->create(['email' => 'Ana@Exemplo.pt']);

        $this->actingAs($user, 'customer')->get('/conta')
            ->assertInertia(fn (Assert $page) => $page->where('account.newsletter', false));

        $this->actingAs($user, 'customer')->patch('/conta/newsletter', ['enabled' => true])->assertRedirect('/conta');

        $subscription = NewsletterSubscription::query()->firstOrFail();
        $this->assertSame('ana@exemplo.pt', $subscription->email);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_ACCOUNT, $subscription->source);
        $this->assertSame($user->id, $subscription->user_id);

        $this->actingAs($user, 'customer')->get('/conta')
            ->assertInertia(fn (Assert $page) => $page->where('account.newsletter', true));

        $this->actingAs($user, 'customer')->patch('/conta/newsletter', ['enabled' => false])->assertRedirect('/conta');

        $this->assertSame(NewsletterSubscription::STATUS_UNSUBSCRIBED, $subscription->fresh()->status);
    }

    public function test_the_offers_switch_does_not_touch_the_newsletter(): void
    {
        $user = User::factory()->create(['email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->actingAs($user, 'customer')->patch('/conta/ofertas', ['enabled' => false]);

        $this->assertNotNull($user->fresh()->marketing_opt_out_at);
        $this->assertSame(NewsletterSubscription::STATUS_CONFIRMED, NewsletterSubscription::query()->firstOrFail()->status);
    }

    public function test_the_newsletter_switch_does_not_touch_the_offers(): void
    {
        $user = User::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->actingAs($user, 'customer')->patch('/conta/newsletter', ['enabled' => true]);

        $this->assertNull($user->fresh()->marketing_opt_out_at);

        $this->actingAs($user, 'customer')->patch('/conta/newsletter', ['enabled' => false]);

        $this->assertNull($user->fresh()->marketing_opt_out_at);
    }

    public function test_the_account_switch_needs_a_customer(): void
    {
        $this->patch('/conta/newsletter', ['enabled' => true])->assertRedirect();

        $this->assertSame(0, NewsletterSubscription::query()->count());
    }

    public function test_the_purchase_page_offers_the_newsletter_after_paying(): void
    {
        $this->get('/compra/'.$this->paidCheckout()->token)
            ->assertInertia(fn (Assert $page) => $page->where('purchase.canJoinNewsletter', true));
    }

    public function test_the_purchase_page_does_not_offer_it_to_a_subscriber_a_closed_or_a_confirming_purchase(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@example.com']);

        $this->get('/compra/'.$this->paidCheckout('Ana@example.com')->token)
            ->assertInertia(fn (Assert $page) => $page->where('purchase.canJoinNewsletter', false));

        $closed = Order::factory()->create(['email' => 'rui@example.com', 'status' => 'cancelled']);
        $closedCheckout = Checkout::factory()->create(['order_id' => $closed->id, 'status' => 'completed']);

        $this->get('/compra/'.$closedCheckout->token)
            ->assertInertia(fn (Assert $page) => $page->where('purchase.canJoinNewsletter', false));

        $this->get('/compra/'.Checkout::factory()->create()->token)
            ->assertInertia(fn (Assert $page) => $page->where('purchase.canJoinNewsletter', false));
    }

    public function test_joining_from_the_purchase_page_mails_a_confirmation(): void
    {
        $checkout = $this->paidCheckout('Ana@Example.com');

        $this->post('/compra/'.$checkout->token.'/newsletter')
            ->assertRedirect('/compra/'.$checkout->token)
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $subscription = NewsletterSubscription::query()->firstOrFail();
        $this->assertSame('ana@example.com', $subscription->email);
        $this->assertSame(NewsletterSubscription::STATUS_PENDING, $subscription->status);
        $this->assertSame(NewsletterSubscription::SOURCE_PURCHASE, $subscription->source);
        // Pela compra, todos os temas (os lembretes tambem), ao contrario da
        // lista de espera.
        $this->assertSame(NewsletterTopics::ALL, $subscription->topics);
        Mail::assertQueued(NewsletterConfirmationMail::class, fn ($mail) => $mail->hasTo('ana@example.com'));
    }

    public function test_joining_twice_answers_the_same(): void
    {
        $checkout = $this->paidCheckout();

        $first = $this->post('/compra/'.$checkout->token.'/newsletter');
        $toast = session('inertia.flash_data.toast');
        $second = $this->post('/compra/'.$checkout->token.'/newsletter');

        $this->assertSame($first->headers->get('Location'), $second->headers->get('Location'));
        $this->assertSame($toast, session('inertia.flash_data.toast'));
        $this->assertSame(1, NewsletterSubscription::query()->count());
    }

    public function test_joining_sends_nothing_to_someone_already_subscribed(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@example.com']);
        $checkout = $this->paidCheckout();

        $this->post('/compra/'.$checkout->token.'/newsletter')->assertRedirect('/compra/'.$checkout->token);

        Mail::assertNothingQueued();
    }

    public function test_joining_needs_an_order(): void
    {
        $this->post('/compra/'.Checkout::factory()->create()->token.'/newsletter')->assertNotFound();
    }
}
