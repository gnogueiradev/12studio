<?php

namespace Tests\Feature\Email;

use App\Automations\AbandonedCartAutomation;
use App\Automations\Automations;
use App\Automations\AutomationSender;
use App\Email\EmailFamily;
use App\Email\Suppressions;
use App\Jobs\IssueWelcomePromoCode;
use App\Mail\AbandonedCartMail;
use App\Mail\ApiKeyCreatedMail;
use App\Mail\Concerns\DeclaresEmailFamily;
use App\Mail\CustomerLoginLinkMail;
use App\Mail\NewsletterMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\RepeatOfferMail;
use App\Mail\RepeatOfferReminderMail;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\EmailSuppression;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\User;
use App\Newsletter\NewsletterSender;
use App\Shop\CartEmail;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Mail\Factory as MailFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Tests\TestCase;

/**
 * Os emails que nao passam pela caixa de saida (saem pela fila, a partir do
 * codigo que os dispara): declaram a familia, a supressao cancela-os na hora
 * de sair e ficam registados em `outbound_emails`, sem nunca arriscar um
 * envio repetido.
 *
 * Com o mailer `array` e nao com o Mail::fake: o fake nao dispara os eventos.
 */
class DirectMailTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 em Lisboa: dentro das horas de envio.
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');
    }

    /** @return Collection<int, SentMessage> */
    private function sentMessages(): Collection
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        assert($transport instanceof ArrayTransport);

        return $transport->messages();
    }

    /** @return list<string> */
    private function sentTo(): array
    {
        return $this->sentMessages()
            ->map(fn (SentMessage $message): string => $message->getEnvelope()->getRecipients()[0]->getAddress())
            ->values()
            ->all();
    }

    private function order(string $email): Order
    {
        return Order::factory()->paid()->create(['email' => $email, 'order_number' => '2026-0042']);
    }

    private function suppress(string $email, string $reason): void
    {
        app(Suppressions::class)->suppress($email, $reason);
    }

    /** @return list<class-string<Mailable>> */
    private function mailables(): array
    {
        $classes = [];
        foreach (glob(app_path('Mail/*.php')) ?: [] as $file) {
            $class = 'App\\Mail\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, Mailable::class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    public function test_every_mailable_declares_a_family(): void
    {
        $concrete = 0;

        foreach ($this->mailables() as $class) {
            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            $concrete++;
            $this->assertContains(DeclaresEmailFamily::class, class_uses_recursive($class), "{$class} nao declara a familia.");

            $mail = $reflection->newInstanceWithoutConstructor();
            $headers = $mail->familyHeaders();

            $this->assertContains($headers['X-Email-Family'], EmailFamily::ALL, "{$class}: familia desconhecida.");
            $this->assertSame(
                Str::snake(Str::beforeLast(class_basename($class), 'Mail')),
                $headers['X-Email-Kind'],
                "{$class}: o kind e o nome da classe em snake_case, sem _mail.",
            );
        }

        $this->assertGreaterThanOrEqual(14, $concrete);
    }

    public function test_the_families_are_the_ones_the_plan_says(): void
    {
        $expected = [
            'ApiKeyCreatedMail' => EmailFamily::INTERNAL,
            'StaffAccountChangedMail' => EmailFamily::INTERNAL,
            'ConversationOpenedMail' => EmailFamily::TRANSACTIONAL,
            'ConversationRepliedMail' => EmailFamily::TRANSACTIONAL,
            'CustomerLoginLinkMail' => EmailFamily::TRANSACTIONAL,
            'OrderConfirmationMail' => EmailFamily::TRANSACTIONAL,
            'OrderPaymentReceivedMail' => EmailFamily::TRANSACTIONAL,
            'OrderShippedMail' => EmailFamily::TRANSACTIONAL,
            'NewsletterConfirmationMail' => EmailFamily::TRANSACTIONAL,
            'RepeatOfferMail' => EmailFamily::CUSTOMER,
            'RepeatOfferReminderMail' => EmailFamily::CUSTOMER,
            'WelcomePromoCodeMail' => EmailFamily::REQUEST,
            'NewsletterInviteMail' => EmailFamily::REQUEST,
            'NewsletterMail' => EmailFamily::MARKETING,
        ];

        foreach ($expected as $basename => $family) {
            $class = 'App\\Mail\\'.$basename;
            $mail = (new ReflectionClass($class))->newInstanceWithoutConstructor();

            $this->assertSame($family, $mail->familyHeaders()['X-Email-Family'], $basename);
        }
    }

    public function test_mailables_with_their_own_headers_keep_the_family_header(): void
    {
        $promo = PromoCode::factory()->make(['value' => 10]);

        $mails = [
            new NewsletterMail('Assunto', 'Pre', '<p>Ola</p>', 'Ola', 'https://loja.test/sair/1'),
            new RepeatOfferMail($promo, '2026-0042', 'https://loja.test/sair/2'),
            new RepeatOfferReminderMail($promo, '2026-0042', 'https://loja.test/sair/3'),
        ];

        foreach ($mails as $mail) {
            $text = $mail->headers()->text;

            $this->assertArrayHasKey('X-Email-Family', $text, $mail::class);
            $this->assertArrayHasKey('X-Email-Kind', $text, $mail::class);
            $this->assertArrayHasKey('List-Unsubscribe', $text, $mail::class);
            $this->assertArrayHasKey('List-Unsubscribe-Post', $text, $mail::class);
        }
    }

    public function test_an_order_confirmation_is_recorded_as_transactional(): void
    {
        $order = $this->order('ana@exemplo.pt');

        Mail::to($order->email)->send(new OrderConfirmationMail($order));

        $this->assertSame(['ana@exemplo.pt'], $this->sentTo());
        $message = $this->sentMessages()->sole();
        $this->assertSame(EmailFamily::TRANSACTIONAL, $message->getOriginalMessage()->getHeaders()->get('X-Email-Family')?->getBodyAsString());

        $row = OutboundEmail::query()->sole();
        $this->assertSame('ana@exemplo.pt', $row->email);
        $this->assertSame(EmailFamily::TRANSACTIONAL, $row->family);
        $this->assertSame('order_confirmation', $row->kind);
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->status);
        $this->assertNull($row->source_type);
        $this->assertNull($row->source_id);
        $this->assertNotNull($row->sent_at);
        $this->assertSame($message->getMessageId(), $row->provider_message_id);
        $this->assertStringNotContainsString('<', (string) $row->provider_message_id);
    }

    public function test_the_message_id_is_stored_without_the_angle_brackets(): void
    {
        $this->assertSame('abc.123@smtp-relay.brevo.com', OutboundEmail::normalizeMessageId(' <abc.123@smtp-relay.brevo.com> '));
        $this->assertSame('abc.123@smtp-relay.brevo.com', OutboundEmail::normalizeMessageId('abc.123@smtp-relay.brevo.com'));
        $this->assertNull(OutboundEmail::normalizeMessageId('  '));
        $this->assertNull(OutboundEmail::normalizeMessageId(null));
    }

    public function test_a_hard_bounced_address_gets_no_order_email_but_a_complaint_still_does(): void
    {
        Log::spy();
        $this->suppress('ana@exemplo.pt', EmailSuppression::REASON_HARD_BOUNCE);
        $this->suppress('rui@exemplo.pt', EmailSuppression::REASON_COMPLAINT);

        $bounced = $this->order('ana@exemplo.pt');
        Mail::to($bounced->email)->send(new OrderConfirmationMail($bounced));

        $complained = Order::factory()->paid()->create(['email' => 'rui@exemplo.pt']);
        Mail::to($complained->email)->send(new OrderConfirmationMail($complained));

        $this->assertSame(['rui@exemplo.pt'], $this->sentTo());
        $this->assertSame(['rui@exemplo.pt'], OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->pluck('email')->all());

        // O cancelamento fica no log, so com a classe e o hash.
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => ($context['mailable'] ?? null) === OrderConfirmationMail::class
            && ($context['email_hash'] ?? null) === Suppressions::hash('ana@exemplo.pt')
            && ! str_contains((string) json_encode($context), 'ana@'))->once();
    }

    public function test_a_queued_repeat_offer_to_a_complained_address_is_cancelled_at_send_time(): void
    {
        Queue::fake();
        $promo = PromoCode::factory()->create(['value' => 10, 'email' => 'ana@exemplo.pt']);

        Mail::to('ana@exemplo.pt')->queue(new RepeatOfferMail($promo, '2026-0042', 'https://loja.test/sair/1'));

        // Queixou-se entre a fila e o envio.
        $this->suppress('ana@exemplo.pt', EmailSuppression::REASON_COMPLAINT);

        $jobs = Queue::pushed(SendQueuedMailable::class);
        $this->assertCount(1, $jobs);
        $jobs->sole()->handle(app(MailFactory::class));

        $this->assertSame([], $this->sentTo());
        $this->assertFalse(OutboundEmail::query()->where('status', OutboundEmail::STATUS_SENT)->exists());
    }

    public function test_staff_and_unlabelled_mail_is_neither_recorded_nor_blocked(): void
    {
        $owner = User::factory()->create(['email' => 'dona@exemplo.pt']);
        $admin = User::factory()->admin()->create(['email' => 'admin@exemplo.pt']);
        $production = User::factory()->production()->create(['email' => 'producao@exemplo.pt']);

        $this->suppress('dona@exemplo.pt', EmailSuppression::REASON_HARD_BOUNCE);
        $this->suppress('admin@exemplo.pt', EmailSuppression::REASON_HARD_BOUNCE);
        $this->suppress('producao@exemplo.pt', EmailSuppression::REASON_MANUAL);
        $this->suppress('cliente@exemplo.pt', EmailSuppression::REASON_COMPLAINT);

        // Interno: nunca se bloqueia nem se regista.
        Mail::to($owner->email)->send(new ApiKeyCreatedMail($owner, 'Claude', 'read', null));

        // Um email de cliente para uma conta da equipa (o teste de uma
        // encomenda, um link de entrada): nem se bloqueia nem se regista.
        Mail::to('Admin@Exemplo.pt')->send(new CustomerLoginLinkMail('https://loja.test/entrar/x'));
        Mail::to($production->email)->send(new RepeatOfferMail(PromoCode::factory()->create(), '2026-0042', 'https://loja.test/sair/1'));

        // Sem cabecalho de familia: o reset da password (so a equipa) e um
        // email avulso. Contam como transacionais e nao se registam.
        $admin->sendPasswordResetNotification('token');
        Mail::raw('Ola', fn ($message) => $message->to('cliente@exemplo.pt')->subject('Avulso'));

        $this->assertEqualsCanonicalizing(
            ['dona@exemplo.pt', 'Admin@Exemplo.pt', 'producao@exemplo.pt', 'admin@exemplo.pt', 'cliente@exemplo.pt'],
            $this->sentTo(),
        );
        $this->assertSame(0, OutboundEmail::query()->count());
    }

    public function test_unlabelled_mail_to_a_hard_bounced_address_is_blocked(): void
    {
        $this->suppress('cliente@exemplo.pt', EmailSuppression::REASON_HARD_BOUNCE);

        Mail::raw('Ola', fn ($message) => $message->to('cliente@exemplo.pt')->subject('Avulso'));

        $this->assertSame([], $this->sentTo());
    }

    public function test_outbox_sends_are_not_recorded_twice(): void
    {
        // Uma linha antes, para a da newsletter nao ter o id 1.
        $earlier = OutboundEmail::factory()->create(['email' => 'rui@exemplo.pt', 'family' => EmailFamily::TRANSACTIONAL, 'kind' => 'teste']);
        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $newsletter = Newsletter::factory()->create(['subject' => 'Novidades']);

        $sender = app(NewsletterSender::class);
        $sender->start($newsletter);
        $sender->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->sentTo());
        $row = OutboundEmail::query()->whereKeyNot($earlier->id)->sole();
        $this->assertNotSame(1, $row->id);
        $this->assertSame($subscription->id, $row->newsletter_subscription_id);
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->status);

        $message = $this->sentMessages()->sole();
        // So conta a presenca: o valor nao diz o id da linha (sequencial) a quem recebe.
        $this->assertSame('1', $message->getOriginalMessage()->getHeaders()->get('X-Outbox-Id')?->getBodyAsString());
        $this->assertSame(EmailFamily::MARKETING, $message->getOriginalMessage()->getHeaders()->get('X-Email-Family')?->getBodyAsString());
        $this->assertSame($message->getMessageId(), $row->provider_message_id);

        // O teste da newsletter, para o admin: nao fica registado.
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.newsletter.test', $newsletter))
            ->assertRedirect();

        $this->assertCount(2, $this->sentMessages());
        $this->assertSame(2, OutboundEmail::query()->count());
    }

    public function test_the_recorded_email_is_normalized(): void
    {
        $order = $this->order(' Ana@X.pt');

        Mail::to($order->email)->send(new OrderConfirmationMail($order));

        $this->assertCount(1, $this->sentMessages());
        $this->assertSame('ana@x.pt', OutboundEmail::query()->sole()->email);
    }

    public function test_a_failure_to_record_never_fails_the_send(): void
    {
        Log::spy();
        OutboundEmail::creating(function (): void {
            throw new RuntimeException('Nao gravou ana@exemplo.pt');
        });

        Queue::fake();
        $order = $this->order('ana@exemplo.pt');
        Mail::to($order->email)->queue(new OrderConfirmationMail($order));

        // O job corre sem lancar: se lancasse, o worker repetia o email.
        Queue::pushed(SendQueuedMailable::class)->sole()->handle(app(MailFactory::class));

        $this->assertSame(['ana@exemplo.pt'], $this->sentTo());
        $this->assertSame(0, OutboundEmail::query()->count());

        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ($context['mailable'] ?? null) === OrderConfirmationMail::class
            && ($context['exception'] ?? null) === RuntimeException::class
            && ! str_contains((string) json_encode($context), 'ana@'))->once();
    }

    public function test_a_welcome_code_cancelled_by_the_suppression_is_not_marked_as_sent(): void
    {
        $log = Log::spy();
        $log->shouldReceive('channel')->with('queue')->andReturnSelf();
        $this->suppress('ana@exemplo.pt', EmailSuppression::REASON_COMPLAINT);

        (new IssueWelcomePromoCode(7, 'ana@exemplo.pt'))->handle();

        $this->assertSame([], $this->sentTo());
        $this->assertNull(PromoCode::query()->sole()->notified_at);
        $this->assertSame(0, OutboundEmail::query()->count());

        $log->shouldHaveReceived('log')->withArgs(fn (string $level, string $message, array $context): bool => $message === 'Boas-vindas: email cancelado (supressao).'
            && ! str_contains((string) json_encode($context), 'ana@exemplo.pt'))->once();
        $log->shouldNotHaveReceived('log', ['info', 'Boas-vindas: codigo enviado.', Mockery::any()]);
    }

    public function test_a_reminder_only_leaves_through_the_outbox(): void
    {
        Log::spy();

        // Direto, fora da caixa de saida: um `reminder` nunca sai (so o
        // aval da corrida o deixa sair, e esse so existe na caixa de saida).
        Mail::to('ana@exemplo.pt')->send(new AbandonedCartMail(null, [], EmailFamily::REMINDER, 'https://loja.test/r', 'https://loja.test/sair'));

        $this->assertSame([], $this->sentTo());
        Log::shouldHaveReceived('info')->withArgs(fn (string $message, array $context = []): bool => ($context['family'] ?? null) === EmailFamily::REMINDER
            && ($context['email_hash'] ?? null) === Suppressions::hash('ana@exemplo.pt')
            && ! str_contains((string) json_encode($context), 'ana@'))->once();

        // Pela caixa de saida, com a caixa marcada no carrinho, sai.
        app(Automations::class)->enable(AbandonedCartAutomation::KEY, null);
        $cart = Cart::factory()->create();
        CartItem::factory()->for($cart)->create();
        app(CartEmail::class)->remember($cart, 'ana@exemplo.pt', true, 'pt', mode: 'opt_in');
        DB::table('carts')->where('id', $cart->id)->update(['updated_at' => now()->subHours(30), 'email_at' => now()->subHours(30)]);

        $this->assertSame(1, app(Automations::class)->scanOne(AbandonedCartAutomation::KEY, CarbonImmutable::now()));
        app(AutomationSender::class)->sendBatch(100);

        $this->assertSame(['ana@exemplo.pt'], $this->sentTo());
        $this->assertSame(EmailFamily::REMINDER, $this->sentMessages()->sole()->getOriginalMessage()->getHeaders()->get(EmailFamily::HEADER)?->getBodyAsString());
    }
}
