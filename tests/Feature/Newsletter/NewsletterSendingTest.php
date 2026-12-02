<?php

namespace Tests\Feature\Newsletter;

use App\Alerts\AlertChannel;
use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxGate;
use App\Email\Suppressions;
use App\Models\EmailSuppression;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterSender;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\Feature\Alerts\FakesDiscord;
use Tests\TestCase;

/**
 * O envio a serio: o conteudo e a lista congelam ao carregar em "Enviar", os
 * emails saem ao ritmo do servidor, um de cada vez, e o mesmo email nunca sai
 * duas vezes. Antes um perdido do que um repetido.
 *
 * O servidor de email e o ScriptedTransport, montado no Mailer verdadeiro:
 * as recusas chegam ao NewsletterSender como chegariam de um SMTP.
 */
class NewsletterSendingTest extends TestCase
{
    use FakesDiscord;
    use RefreshDatabase;

    private ScriptedTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro): dentro das horas de
        // envio. Os travel() dos testes partem daqui.
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $this->transport);
        config([
            'mail.mailers.scripted' => ['transport' => 'scripted'],
            'mail.default' => 'scripted',
        ]);

        $this->fakeDiscord();
    }

    private function sender(): NewsletterSender
    {
        return app(NewsletterSender::class);
    }

    private function subscriber(string $email): NewsletterSubscription
    {
        return NewsletterSubscription::factory()->create(['email' => $email]);
    }

    private function started(?Newsletter $newsletter = null): Newsletter
    {
        $newsletter ??= Newsletter::factory()->create(['subject' => 'Novidades de novembro']);
        $this->sender()->start($newsletter);

        return $newsletter->refresh();
    }

    private function delivery(NewsletterSubscription $subscription): OutboundEmail
    {
        return OutboundEmail::query()
            ->where('newsletter_subscription_id', $subscription->id)
            ->sole();
    }

    private function smtpRefusal(int $code, string $email = 'ana@exemplo.pt'): UnexpectedResponseException
    {
        // A mensagem traz o email, como os SMTP a serio.
        return new UnexpectedResponseException(
            "Expected response code \"250/251/252\" but got code \"{$code}\", with message \"{$code} 5.1.1 <{$email}>: Recipient address rejected\".",
            $code,
        );
    }

    /**
     * Um erro sem codigo SMTP com a conversa que o SmtpTransport lhe junta no
     * getDebug(), no formato do AbstractStream: "[data] > comando" e
     * "[data] < resposta".
     *
     * @param  list<string>  $conversation  linhas "> ..." (nossas) e "< ..." (do servidor)
     */
    private function transportError(string $message, array $conversation, ?TransportException $exception = null): TransportException
    {
        $exception ??= new TransportException($message);
        $exception->appendDebug(implode('', array_map(
            fn (string $line): string => '[2026-11-19T10:00:00.000000+00:00] '.$line.(str_starts_with($line, '<') ? "\r\n" : "\n"),
            $conversation,
        )));

        return $exception;
    }

    /** @return list<string> a conversa ate o servidor aceitar o DATA */
    private function conversationUntilData(string $email): array
    {
        return [
            '> MAIL FROM:<loja@12studio.pt>',
            '< 250 2.1.0 Ok',
            "> RCPT TO:<{$email}>",
            '< 250 2.1.5 Ok',
            '> DATA',
            '< 354 End data with <CR><LF>.<CR><LF>',
        ];
    }

    public function test_start_freezes_content_and_recipients(): void
    {
        $product = Product::factory()->create(['name' => 'Porta-chaves Lua']);
        Variant::factory()->for($product)->isDefault()->create(['price_cents' => 1290]);
        $ana = $this->subscriber('ana@exemplo.pt');
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@exemplo.pt']);
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'saiu@exemplo.pt']);

        $newsletter = $this->started(Newsletter::factory()->create([
            'subject' => 'Chegou a Lua',
            'sections' => [['type' => 'products', 'product_ids' => [$product->id]]],
        ]));

        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->status);
        $this->assertNotNull($newsletter->started_at);
        $this->assertSame(1, $newsletter->recipients_count);
        $this->assertStringContainsString('Porta-chaves Lua', (string) $newsletter->html);
        $this->assertStringContainsString('12,90', (string) $newsletter->html);
        $this->assertStringContainsString('Porta-chaves Lua', (string) $newsletter->text);
        $this->assertSame([$ana->id], OutboundEmail::query()->pluck('newsletter_subscription_id')->all());
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($ana)->status);
        $this->assertSame(0, $this->delivery($ana)->attempts);
        $row = $this->delivery($ana);
        $this->assertSame('ana@exemplo.pt', $row->email);
        $this->assertSame(EmailFamily::MARKETING, $row->family);
        $this->assertSame(OutboundEmail::KIND_NEWSLETTER, $row->kind);
        $this->assertSame(OutboundEmail::SOURCE_NEWSLETTER, $row->source_type);
        $this->assertSame($newsletter->id, $row->source_id);

        $html = $newsletter->html;
        $product->update(['name' => 'Outro nome']);
        $product->variants()->update(['price_cents' => 9999]);
        // Quem se inscreve depois de carregar em "Enviar" fica para a proxima.
        $this->subscriber('tarde@exemplo.pt');

        $this->sender()->sendBatch();

        $this->assertSame($html, $newsletter->fresh()->html);
        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $sentHtml = (string) $this->transport->sent[0]->getHtmlBody();
        $this->assertStringContainsString('Porta-chaves Lua', $sentHtml);
        $this->assertStringNotContainsString('Outro nome', $sentHtml);
        $this->assertStringNotContainsString('99,99', $sentHtml);
    }

    public function test_a_batch_sends_at_most_per_minute(): void
    {
        config(['newsletter.per_minute' => 2]);
        foreach (['a@exemplo.pt', 'b@exemplo.pt', 'c@exemplo.pt'] as $email) {
            $this->subscriber($email);
        }
        $newsletter = $this->started();

        $this->sender()->sendBatch();

        $this->assertCount(2, $this->transport->sent);
        $this->assertSame(2, $newsletter->deliveries()->where('status', OutboundEmail::STATUS_SENT)->count());
        $this->assertSame(1, $newsletter->deliveries()->where('status', OutboundEmail::STATUS_QUEUED)->count());
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);

        $this->sender()->sendBatch();

        $this->assertCount(3, $this->transport->sent);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
    }

    public function test_each_email_has_its_own_unsubscribe_link_and_headers(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $rui = $this->subscriber('rui@exemplo.pt');
        $this->started();

        $this->sender()->sendBatch();

        $this->assertCount(2, $this->transport->sent);
        foreach ([$ana, $rui] as $subscription) {
            $email = collect($this->transport->sent)
                ->sole(fn ($email): bool => $email->getTo()[0]->getAddress() === $subscription->email);
            $url = app(Subscriptions::class)->unsubscribeUrl($subscription);

            $this->assertSame('Novidades de novembro', $email->getSubject());
            $this->assertStringContainsString(e($url), (string) $email->getHtmlBody());
            $this->assertStringContainsString($url, (string) $email->getTextBody());
            $this->assertStringNotContainsString('__UNSUBSCRIBE_URL__', (string) $email->getHtmlBody());
            $preferences = app(Subscriptions::class)->preferencesUrl($subscription);
            $this->assertStringContainsString(e($preferences), (string) $email->getHtmlBody());
            $this->assertStringContainsString($preferences, (string) $email->getTextBody());
            $this->assertStringNotContainsString('__PREFERENCES_URL__', (string) $email->getHtmlBody());
            $this->assertStringNotContainsString('__PREFERENCES_URL__', (string) $email->getTextBody());
            $this->assertStringNotContainsString('__UNSUBSCRIBE_URL__', (string) $email->getTextBody());
            $this->assertSame("<{$url}>", $email->getHeaders()->get('List-Unsubscribe')?->getBodyAsString());
            $this->assertSame('List-Unsubscribe=One-Click', $email->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());
            $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($subscription)->status);
            $this->assertNotNull($this->delivery($subscription)->sent_at);
        }
    }

    public function test_unsubscribing_mid_send_skips_the_row(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $rui = $this->subscriber('rui@exemplo.pt');
        $this->started();

        app(Subscriptions::class)->unsubscribe($rui);
        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($ana)->status);
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->delivery($rui)->status);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->delivery($rui)->skip_reason);
        $this->assertNull($this->delivery($rui)->sent_at);
    }

    public function test_a_deferred_row_spends_no_attempt_and_goes_out_after_9h(): void
    {
        $this->subscriber('ana@exemplo.pt');
        $rui = $this->subscriber('rui@exemplo.pt');
        // Ao Rui ja saiu hoje outro email de marketing: espera pelo limite.
        OutboundEmail::factory()->create([
            'email' => 'rui@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'kind' => 'oferta',
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => now()->subHour(),
        ]);
        $newsletter = $this->started();

        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($rui)->status);
        $this->assertSame(0, $this->delivery($rui)->attempts);
        $this->assertNull($this->delivery($rui)->reserved_at);
        $this->assertSame('2026-12-03 09:00:00', $this->delivery($rui)->next_attempt_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);

        // A noite toda: a linha nem chega a ser reservada.
        foreach (['2026-12-02 21:30:00', '2026-12-03 08:59:00'] as $moment) {
            CarbonImmutable::setTestNow($moment);
            $this->sender()->sendBatch();

            $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
            $this->assertSame(0, $this->delivery($rui)->attempts);
        }

        CarbonImmutable::setTestNow('2026-12-03 09:00:00');
        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt', 'rui@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($rui)->status);
        $this->assertSame(1, $this->delivery($rui)->attempts);
        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->status);
        $this->assertSame(2, $newsletter->sent_count);
    }

    public function test_someone_who_unsubscribes_after_send_is_pressed_is_skipped(): void
    {
        // Carregou-se em "Enviar" as 21:30: nada sai antes das 09:00.
        CarbonImmutable::setTestNow('2026-12-02 21:30:00');
        $ana = $this->subscriber('ana@exemplo.pt');
        $rui = $this->subscriber('rui@exemplo.pt');
        $newsletter = $this->started();

        $this->sender()->sendBatch();

        $this->assertSame([], $this->transport->recipients());
        $this->assertSame([0, 0], $newsletter->deliveries()->orderBy('id')->pluck('attempts')->all());
        $this->assertSame(2, $newsletter->deliveries()->where('status', OutboundEmail::STATUS_QUEUED)->count());

        // Durante a noite, o Rui sai da newsletter.
        app(Subscriptions::class)->unsubscribe($rui);

        CarbonImmutable::setTestNow('2026-12-03 09:01:00');
        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($ana)->status);
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->delivery($rui)->status);
        $this->assertSame(GateDecision::REASON_NO_CONSENT, $this->delivery($rui)->skip_reason);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
    }

    public function test_the_email_goes_to_the_address_the_gate_checked(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $this->started();
        // A inscricao muda de endereco depois do "Enviar": sai para o da
        // linha, o que o gate viu (e a supressao verificou).
        NewsletterSubscription::query()->whereKey($ana->id)->update(['email' => 'outra@exemplo.pt']);

        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($ana)->status);
    }

    public function test_a_suppressed_subscriber_is_skipped_as_suppressed(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $this->started();
        app(Suppressions::class)->suppress('ana@exemplo.pt', EmailSuppression::REASON_COMPLAINT);

        $this->sender()->sendBatch();

        $this->assertSame([], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->delivery($ana)->status);
        $this->assertSame(GateDecision::REASON_SUPPRESSED, $this->delivery($ana)->skip_reason);
    }

    public function test_a_stale_sending_row_becomes_unknown_and_is_never_resent(): void
    {
        $crashed = $this->subscriber('crash@exemplo.pt');
        $running = $this->subscriber('agora@exemplo.pt');
        $newsletter = $this->started();

        // Um crash a meio: reservada ha 16 minutos e nunca marcada.
        $this->delivery($crashed)->forceFill([
            'status' => OutboundEmail::STATUS_SENDING,
            'reserved_at' => now()->subMinutes(16),
            'attempts' => 1,
        ])->save();
        // Outra corrida ainda a meio deste email: fica como esta.
        $this->delivery($running)->forceFill([
            'status' => OutboundEmail::STATUS_SENDING,
            'reserved_at' => now()->subMinutes(5),
            'attempts' => 1,
        ])->save();

        $this->sender()->sendBatch();

        $this->assertSame([], $this->transport->sent);
        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $this->delivery($crashed)->status);
        $this->assertSame(OutboundEmail::STATUS_SENDING, $this->delivery($running)->status);
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);

        // Nem o "tentar outra vez os falhados" a repoe.
        $this->assertSame(0, $this->sender()->retryFailed($newsletter->fresh()));

        $this->travel(11)->minutes();
        $this->sender()->sendBatch();
        $this->sender()->sendBatch();

        $this->assertSame([], $this->transport->sent);
        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $this->delivery($crashed)->status);
        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $this->delivery($running)->status);
        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->status);
        $this->assertSame(2, $newsletter->unknown_count);
        $this->assertSame(0, $newsletter->sent_count);
    }

    public function test_a_reserved_row_is_not_claimed_twice(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $rui = $this->subscriber('rui@exemplo.pt');
        $this->started();

        // Uma segunda corrida comeca enquanto a primeira esta a mandar o
        // primeiro email: ja leu a lista, mas a linha da Ana ja esta reservada.
        $this->transport->beforeSend = fn () => $this->sender()->sendBatch();

        $this->sender()->sendBatch();

        // A segunda corrida mandou o do Rui (antes de o da Ana chegar ao
        // servidor); a primeira ja nao o conseguiu reservar.
        $this->assertSame(['rui@exemplo.pt', 'ana@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(1, $this->delivery($ana)->attempts);
        $this->assertSame(1, $this->delivery($rui)->attempts);

        // Uma linha ja reservada por outra corrida nao volta a sair.
        $carla = $this->subscriber('carla@exemplo.pt');
        $other = $this->started(Newsletter::factory()->create());
        OutboundEmail::query()->whereKey($this->deliveryOf($other, $carla)->id)->update([
            'status' => OutboundEmail::STATUS_SENDING,
            'reserved_at' => now(),
        ]);

        $this->sender()->sendBatch();

        $this->assertNotContains('carla@exemplo.pt', $this->transport->recipients());
    }

    private function deliveryOf(Newsletter $newsletter, NewsletterSubscription $subscription): OutboundEmail
    {
        return $newsletter->deliveries()->where('newsletter_subscription_id', $subscription->id)->sole();
    }

    public function test_a_4xx_is_retried_and_a_5xx_fails(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $newsletter = $this->started();
        $this->transport->script = [$this->smtpRefusal(450), $this->smtpRefusal(550)];

        $this->sender()->sendBatch();

        $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($ana)->status);
        $this->assertSame(1, $this->delivery($ana)->attempts);

        $this->sender()->sendBatch();

        $this->assertSame(OutboundEmail::STATUS_FAILED, $this->delivery($ana)->status);
        $this->assertSame(2, $this->delivery($ana)->attempts);
        $this->assertSame([], $this->transport->sent);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
        $this->assertSame(1, $newsletter->fresh()->failed_count);
    }

    public function test_a_temporary_failure_gives_up_after_5_attempts(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $this->started();
        // Um 4xx deste destinatario (caixa cheia): conta para as 5.
        $this->transport->script = array_fill(0, 6, $this->smtpRefusal(452));

        foreach (range(1, 4) as $attempt) {
            $this->sender()->sendBatch();
            $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($ana)->status);
            $this->assertSame($attempt, $this->delivery($ana)->attempts);
        }

        $this->sender()->sendBatch();

        $this->assertSame(OutboundEmail::STATUS_FAILED, $this->delivery($ana)->status);
        $this->assertSame(5, $this->delivery($ana)->attempts);
    }

    public function test_a_temporary_failure_stops_the_batch_until_the_next_minute(): void
    {
        $this->subscriber('a@exemplo.pt');
        $this->subscriber('b@exemplo.pt');
        $newsletter = $this->started();
        $this->transport->script = [$this->smtpRefusal(451)];

        $this->sender()->sendBatch();

        // Nao se gastam tentativas dos outros.
        $this->assertSame([0, 1], $newsletter->deliveries()->orderBy('attempts')->pluck('attempts')->all());
        $this->assertSame([], $this->transport->recipients());
    }

    public function test_a_long_session_outage_never_burns_attempts_or_the_list(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $rui = $this->subscriber('rui@exemplo.pt');
        $newsletter = $this->started();
        // 535: a password do SMTP esta errada durante 10 minutos; depois o
        // servidor nem atende, ou cai antes do DATA. Nada disto diz respeito
        // a Ana, e nada chegou a ser entregue: volta a fila.
        $this->transport->script = [
            ...array_fill(0, 10, new UnexpectedResponseException('Expected response code "235" but got code "535", with message "535 5.7.8 Authentication failed".', 535)),
            new UnexpectedResponseException('Expected response code "250" but got code "421", with message "421 4.3.2 Service not available".', 421),
            // Sem ligacao, nem ha conversa.
            new TransportException('Connection could not be established with host "smtp.exemplo.pt:587"'),
            $this->transportError('Connection to "smtp.exemplo.pt:587" timed out.', ['< 220 smtp.exemplo.pt ESMTP', '> EHLO 12studio.pt']),
            // O TLS e a autenticacao, antes de qualquer email.
            $this->transportError('Unable to connect with STARTTLS.', ['< 220 smtp.exemplo.pt ESMTP', '> EHLO 12studio.pt', '< 250-smtp.exemplo.pt', '< 250 STARTTLS', '> STARTTLS', '< 220 2.0.0 Ready to start TLS']),
            $this->transportError('Connection to "smtp.exemplo.pt:587" has been closed unexpectedly.', ['> AUTH LOGIN', '< 334 VXNlcm5hbWU6', '> YW5h']),
            // Ja com o destinatario, mas o servidor ainda nao aceitou o DATA.
            $this->transportError('Connection to "smtp.exemplo.pt:587" timed out.', ['> MAIL FROM:<loja@12studio.pt>', '< 250 2.1.0 Ok', '> RCPT TO:<ana@exemplo.pt>', '< 250 2.1.5 Ok', '> DATA']),
        ];

        foreach (range(1, 16) as $minute) {
            $this->sender()->sendBatch();

            $this->assertSame([], $this->transport->recipients());
            $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($ana)->status);
            $this->assertSame(0, $this->delivery($ana)->attempts, "minuto {$minute}");
            $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($rui)->status);
            $this->assertSame(0, $this->delivery($rui)->attempts);
        }

        // Corrigido: o minuto seguinte manda toda a gente.
        $this->sender()->sendBatch();

        $this->assertSame(['ana@exemplo.pt', 'rui@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
        $this->assertSame(2, $newsletter->fresh()->sent_count);
        $this->assertSame(0, $newsletter->fresh()->failed_count);
    }

    public function test_an_error_after_the_server_accepted_data_is_unknown_and_never_resent(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $carla = $this->subscriber('carla@exemplo.pt');
        $rui = $this->subscriber('rui@exemplo.pt');
        $newsletter = $this->started();
        // O servidor aceitou o DATA e recebeu o email; a resposta ao "." e
        // que nao chegou (timeout) ou chegou vazia. Pode ter sido entregue.
        $this->transport->script = [
            $this->transportError('Connection to "smtp.exemplo.pt:587" timed out.', $this->conversationUntilData('ana@exemplo.pt')),
            $this->transportError('', [...$this->conversationUntilData('carla@exemplo.pt'), '> .'], new UnexpectedResponseException('Expected response code "250" but got empty code.', 0)),
        ];

        $this->sender()->sendBatch();

        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $this->delivery($ana)->status);
        $this->assertSame(1, $this->delivery($ana)->attempts);
        // Um servidor que nao responde: os outros esperam pelo minuto seguinte.
        $this->assertSame(['ana@exemplo.pt'], $this->transport->handedOver);

        foreach (range(1, 5) as $ignored) {
            $this->sender()->sendBatch();
        }

        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $this->delivery($carla)->status);
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($rui)->status);
        // Cada um chegou ao servidor uma so vez.
        $this->assertSame(['ana@exemplo.pt', 'carla@exemplo.pt', 'rui@exemplo.pt'], $this->transport->handedOver);

        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->status);
        $this->assertSame(1, $newsletter->sent_count);
        $this->assertSame(2, $newsletter->unknown_count);
        $this->assertSame(0, $newsletter->failed_count);
        // Nem o "tentar outra vez os falhados" as repoe.
        $this->assertSame(0, $this->sender()->retryFailed($newsletter));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function mailersThatNeverSendOnce(): array
    {
        return [
            'o registo' => ['log'],
            'a memoria' => ['array'],
            // Um timeout depois do DATA faz o Laravel tentar o seguinte: o mesmo email outra vez.
            'com alternativa' => ['failover'],
            'as voltas' => ['roundrobin'],
        ];
    }

    #[DataProvider('mailersThatNeverSendOnce')]
    public function test_production_refuses_to_send_without_a_real_mail_service(string $mailer): void
    {
        $this->subscriber('ana@exemplo.pt');
        $newsletter = Newsletter::factory()->create();
        $this->app['env'] = 'production';
        config(['mail.default' => $mailer]);

        foreach ([fn () => $this->sender()->ensureCanStart($newsletter), fn () => $this->sender()->start($newsletter)] as $call) {
            try {
                $call();
                $this->fail("Comecou com o MAIL_MAILER={$mailer}.");
            } catch (ValidationException $exception) {
                $this->assertStringContainsString('serviço de email', $exception->errors()['send'][0] ?? '');
            }
        }

        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->fresh()->status);
        $this->assertSame(0, $newsletter->deliveries()->count());
    }

    public function test_production_sends_through_a_real_mail_service(): void
    {
        $this->subscriber('ana@exemplo.pt');
        $this->app['env'] = 'production';

        $newsletter = $this->started();

        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->status);
        $this->assertSame(1, $newsletter->recipients_count);
    }

    public function test_a_retry_racing_the_finish_never_strands_queued_rows(): void
    {
        $failed = $this->subscriber('falhado@exemplo.pt');
        $this->subscriber('ultimo@exemplo.pt');
        $newsletter = $this->started();
        $this->delivery($failed)->forceFill(['status' => OutboundEmail::STATUS_FAILED, 'attempts' => 1])->save();
        // O pedido do admin leu a newsletter quando ainda estava a sair.
        $seenByTheAdmin = $newsletter->fresh();

        // O admin carrega em "Tentar outra vez os falhados" no instante em
        // que a ultima leva confirma que ja nao ha nada por enviar.
        $fired = false;
        DB::listen(function (QueryExecuted $query) use (&$fired, $seenByTheAdmin): void {
            $sql = strtolower($query->sql);
            if (! $fired && str_contains($sql, 'exists') && str_contains($sql, 'outbound_emails')) {
                $fired = true;
                $this->sender()->retryFailed($seenByTheAdmin);
            }
        });

        $this->sender()->sendBatch();

        $this->assertTrue($fired);
        $this->assertSame(['ultimo@exemplo.pt'], $this->transport->recipients());
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($failed)->status);
        // Linhas na fila: a newsletter continua (ou volta) a sair.
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);
        $this->assertNull($newsletter->fresh()->finished_at);
        $this->assertSame([], $this->alertTitles(AlertChannel::SYSTEM));

        $this->sender()->sendBatch();

        $this->assertSame(['ultimo@exemplo.pt', 'falhado@exemplo.pt'], $this->transport->recipients());
        $this->assertCount(1, $this->alertTitles(AlertChannel::SYSTEM));
        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->status);
        $this->assertSame(2, $newsletter->sent_count);
        $this->assertSame(0, $newsletter->failed_count);
    }

    public function test_failures_never_reach_the_log_or_discord_with_the_email(): void
    {
        Log::spy();
        Exceptions::fake();
        $refused = $this->subscriber('recusado@exemplo.pt');
        $flaky = $this->subscriber('instavel@exemplo.pt');
        $newsletter = $this->started();
        $this->transport->script = [
            $this->smtpRefusal(550, 'recusado@exemplo.pt'),
            new TransportException('Connection to smtp lost while sending to instavel@exemplo.pt', 0),
        ];

        $this->sender()->sendBatch();
        $this->sender()->sendBatch();

        $this->assertSame(OutboundEmail::STATUS_FAILED, $this->delivery($refused)->status);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);

        Exceptions::assertNothingReported();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context = []): bool => ($context['newsletter_id'] ?? null) === $newsletter->id
            && ($context['delivery_id'] ?? null) === $this->delivery($refused)->id
            && ($context['exception'] ?? null) === UnexpectedResponseException::class
            && ($context['code'] ?? null) === 550);
        foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'log'] as $level) {
            Log::shouldNotHaveReceived($level, fn (...$arguments): bool => str_contains((string) json_encode($arguments), 'exemplo.pt')
                || str_contains((string) json_encode($arguments), 'Recipient'));
        }

        $this->assertAlerted(AlertChannel::SYSTEM, 'Newsletter');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->body(), 'exemplo.pt'));
    }

    public function test_finishing_counts_and_alerts(): void
    {
        $sent = $this->subscriber('enviado@exemplo.pt');
        $failed = $this->subscriber('falhado@exemplo.pt');
        $skipped = $this->subscriber('saltado@exemplo.pt');
        $unknown = $this->subscriber('incerto@exemplo.pt');
        $newsletter = $this->started(Newsletter::factory()->create(['subject' => 'Novidades de novembro']));

        app(Subscriptions::class)->unsubscribe($skipped);
        $this->delivery($unknown)->forceFill([
            'status' => OutboundEmail::STATUS_SENDING,
            'reserved_at' => now()->subMinutes(20),
        ])->save();
        $this->transport->beforeSend = null;
        $this->transport->script = [null, $this->smtpRefusal(550, 'falhado@exemplo.pt')];

        $this->artisan('newsletter:send')
            ->expectsOutputToContain('1 enviados')
            ->doesntExpectOutputToContain('exemplo.pt')
            ->assertExitCode(0);

        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->status);
        $this->assertNotNull($newsletter->finished_at);
        $this->assertSame(4, $newsletter->recipients_count);
        $this->assertSame(1, $newsletter->sent_count);
        $this->assertSame(1, $newsletter->failed_count);
        $this->assertSame(1, $newsletter->unknown_count);
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($sent)->status);
        $this->assertSame(OutboundEmail::STATUS_FAILED, $this->delivery($failed)->status);

        $embed = $this->alertEmbed(AlertChannel::SYSTEM, 'Newsletter');
        $text = $this->embedText($embed);
        $this->assertStringContainsString('Novidades de novembro', $text);
        $this->assertStringContainsString('1 enviados, 1 falhados', $text);
        $this->assertStringNotContainsString('exemplo.pt', $text);

        // Acabou: as corridas seguintes nao fazem nada nem voltam a avisar.
        $this->artisan('newsletter:send')->assertExitCode(0);
        $this->assertCount(1, $this->alertTitles(AlertChannel::SYSTEM));
    }

    public function test_retry_failed_requeues_only_failed_rows(): void
    {
        $failed = $this->subscriber('falhado@exemplo.pt');
        $unknown = $this->subscriber('incerto@exemplo.pt');
        $skipped = $this->subscriber('saltado@exemplo.pt');
        $sent = $this->subscriber('enviado@exemplo.pt');
        $newsletter = $this->started();

        foreach ([
            [$failed, OutboundEmail::STATUS_FAILED],
            [$unknown, OutboundEmail::STATUS_UNKNOWN],
            [$skipped, OutboundEmail::STATUS_SKIPPED],
            [$sent, OutboundEmail::STATUS_SENT],
        ] as [$subscription, $status]) {
            $this->delivery($subscription)->forceFill(['status' => $status, 'attempts' => 5])->save();
        }
        $newsletter->forceFill(['status' => Newsletter::STATUS_SENT, 'finished_at' => now(), 'failed_count' => 1])->save();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.newsletter.retry', $newsletter))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(OutboundEmail::STATUS_QUEUED, $this->delivery($failed)->status);
        $this->assertSame(0, $this->delivery($failed)->attempts);
        $this->assertSame(OutboundEmail::STATUS_UNKNOWN, $this->delivery($unknown)->status);
        $this->assertSame(OutboundEmail::STATUS_SKIPPED, $this->delivery($skipped)->status);
        $this->assertSame(OutboundEmail::STATUS_SENT, $this->delivery($sent)->status);
        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->status);
        $this->assertNull($newsletter->finished_at);

        $this->sender()->sendBatch();

        $this->assertSame(['falhado@exemplo.pt'], $this->transport->recipients());
        $newsletter->refresh();
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->status);
        $this->assertSame(2, $newsletter->sent_count);
        $this->assertSame(0, $newsletter->failed_count);
        $this->assertSame(1, $newsletter->unknown_count);

        // Sem falhados, nada muda.
        $this->assertSame(0, $this->sender()->retryFailed($newsletter));
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->fresh()->status);
    }

    public function test_a_second_newsletter_cannot_start_while_one_is_sending(): void
    {
        $this->subscriber('ana@exemplo.pt');
        $first = $this->started();
        $second = Newsletter::factory()->create();

        try {
            $this->sender()->start($second);
            $this->fail('Comecou uma segunda newsletter.');
        } catch (ValidationException) {
        }

        // Recusa logo, sem pedir antes a confirmacao dos 25 dias.
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.newsletter.send', $second))
            ->assertSessionHasErrors('newsletter')
            ->assertSessionDoesntHaveErrors('confirm_recent');
        // Nem a repor os falhados de outra.
        $this->post(route('admin.newsletter.retry', Newsletter::factory()->create(['status' => Newsletter::STATUS_SENT])))
            ->assertSessionHasErrors('newsletter');

        $this->assertSame(Newsletter::STATUS_DRAFT, $second->fresh()->status);
        $this->assertNull($second->fresh()->html);
        $this->assertSame(0, $second->deliveries()->count());

        // A que ja saiu tambem nao volta a comecar.
        $this->expectException(ValidationException::class);
        $this->sender()->start($first->fresh());
    }

    public function test_sending_within_25_days_needs_confirmation(): void
    {
        $this->subscriber('ana@exemplo.pt');
        Newsletter::factory()->create([
            'status' => Newsletter::STATUS_SENT,
            'started_at' => now()->subDays(10)->subHours(3),
            'finished_at' => now()->subDays(10),
        ]);
        $newsletter = Newsletter::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $this->postJson(route('admin.newsletter.send', $newsletter))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['confirm_recent' => 'A caixa promete 1 email por mês; a última saiu há 10 dias.']);
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->fresh()->status);

        $this->post(route('admin.newsletter.send', $newsletter), ['confirm_recent' => true])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);
        $this->assertSame(1, $newsletter->fresh()->recipients_count);
    }

    public function test_only_the_newsletter_type_asks_to_confirm_a_recent_send(): void
    {
        NewsletterSubscription::factory()->withTopics(NewsletterTopics::ALL)->create(['email' => 'ana@exemplo.pt']);
        $this->actingAs(User::factory()->admin()->create());

        // Uma promocao ha 10 dias nao conta para o "1 por mes" da newsletter.
        Newsletter::factory()->create([
            'type' => CampaignType::PROMO,
            'status' => Newsletter::STATUS_SENT,
            'started_at' => now()->subDays(10),
            'finished_at' => now()->subDays(10),
        ]);
        $newsletter = Newsletter::factory()->create(['type' => CampaignType::NEWSLETTER]);

        $this->assertNull($this->sender()->monthlyWarning($newsletter));
        $this->post(route('admin.newsletter.send', $newsletter))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);
        $this->sender()->sendBatch();

        // E uma promocao nao pede a confirmacao, mesmo com a newsletter de agora.
        $promo = Newsletter::factory()->create(['type' => CampaignType::PROMO]);

        $this->assertNull($this->sender()->monthlyWarning($promo));
        $this->post(route('admin.newsletter.send', $promo))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertSame(Newsletter::STATUS_SENDING, $promo->fresh()->status);

        // Uma newsletter nova volta a pedir: a ultima newsletter saiu hoje.
        $this->assertSame(0, $this->sender()->monthlyWarning(Newsletter::factory()->create()));
    }

    public function test_after_25_days_it_sends_without_asking(): void
    {
        $this->subscriber('ana@exemplo.pt');
        Newsletter::factory()->create([
            'status' => Newsletter::STATUS_SENT,
            'started_at' => now()->subDays(26),
            'finished_at' => now()->subDays(26),
        ]);
        $newsletter = Newsletter::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.newsletter.send', $newsletter))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->fresh()->status);
    }

    public function test_only_admins_send_or_retry(): void
    {
        $this->subscriber('ana@exemplo.pt');
        $newsletter = Newsletter::factory()->create();

        $this->post(route('admin.newsletter.send', $newsletter))->assertRedirect('/login');
        foreach ([User::factory()->production()->create(), User::factory()->create()] as $user) {
            $this->assertContains($this->actingAs($user)->post(route('admin.newsletter.send', $newsletter))->getStatusCode(), [302, 403]);
            $this->assertContains($this->actingAs($user)->post(route('admin.newsletter.retry', $newsletter))->getStatusCode(), [302, 403]);
        }

        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->fresh()->status);
    }

    public function test_the_edit_page_shows_the_counts(): void
    {
        $this->subscriber('ana@exemplo.pt');
        $this->subscriber('rui@exemplo.pt');
        $newsletter = $this->started();
        $this->transport->script = [null, $this->smtpRefusal(550)];
        $this->sender()->sendBatch();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.newsletter.edit', $newsletter))
            ->assertInertia(fn ($page) => $page
                // O numero de inscritos so vai para a lista, que o mostra.
                ->missing('confirmedCount')
                ->where('delivery.recipients', 2)
                ->where('delivery.sent', 1)
                ->where('delivery.failed', 1)
                ->where('delivery.pending', 0)
                ->where('delivery.waiting', 0));
    }

    public function test_the_admin_sees_how_many_are_waiting(): void
    {
        $this->subscriber('ana@exemplo.pt');
        $this->subscriber('rui@exemplo.pt');
        $newsletter = $this->started();
        CarbonImmutable::setTestNow('2026-12-02 22:00:00');
        $this->sender()->sendBatch();

        $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.newsletter.edit', $newsletter))
            ->assertInertia(fn ($page) => $page
                ->where('campaign.status', Newsletter::STATUS_SENDING)
                ->where('delivery.pending', 2)
                ->where('delivery.waiting', 2));

        // Chegou a hora: deixam de estar a espera, mesmo antes de sairem.
        CarbonImmutable::setTestNow('2026-12-03 09:00:00');

        $this->get(route('admin.newsletter.edit', $newsletter))
            ->assertInertia(fn ($page) => $page
                ->where('delivery.pending', 2)
                ->where('delivery.waiting', 0));
    }

    public function test_the_command_is_scheduled_every_minute_in_the_background_without_overlapping(): void
    {
        // O `emails:send` manda as automacoes e depois a newsletter.
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'emails:send'));

        $this->assertNotNull($event);
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
        // Um SMTP lento nao pode atrasar o resto do minuto (o batimento incluido).
        $this->assertTrue($event->runInBackground);
    }

    public function test_the_pace_and_limits_are_configurable(): void
    {
        $this->assertSame(20, config('newsletter.per_minute'));
        $this->assertSame(5, config('newsletter.max_attempts'));
        $this->assertSame(15, config('newsletter.stale_minutes'));
        $this->assertSame(25, config('newsletter.warn_days'));
    }

    public function test_an_error_building_the_mail_goes_through_failed_and_never_leaves_the_row_reserved(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $bruno = $this->subscriber('bruno@exemplo.pt');
        $newsletter = $this->started();

        // O link de saida (assinado) rebenta antes de o email existir.
        $subscriptions = Mockery::mock(Subscriptions::class);
        $subscriptions->shouldReceive('unsubscribeUrl')->andThrow(new RuntimeException('Sem APP_KEY'));
        $this->app->instance(Subscriptions::class, $subscriptions);

        $this->sender()->sendBatch();

        // Um erro de cada linha, nao do servidor: a corrida segue, e cada
        // uma volta daqui a 5 minutos com a tentativa gasta.
        foreach ([$ana, $bruno] as $subscription) {
            $delivery = $this->delivery($subscription)->refresh();
            $this->assertSame(OutboundEmail::STATUS_QUEUED, $delivery->status);
            $this->assertSame(1, $delivery->attempts);
            $this->assertNull($delivery->reserved_at);
            $this->assertSame('2026-12-02 10:05:00', $delivery->next_attempt_at?->utc()->format('Y-m-d H:i:s'));
        }
        $this->assertSame([], $this->transport->handedOver);
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->refresh()->status);

        // Antes da hora nao se tenta; a repetir-se, acaba em `failed`, e a
        // newsletter acaba.
        $this->assertSame(0, $this->sender()->sendBatch());

        for ($attempt = 2; $attempt <= 5; $attempt++) {
            CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(5));
            $this->sender()->sendBatch();
        }

        $this->assertSame(OutboundEmail::STATUS_FAILED, $this->delivery($ana)->status);
        $this->assertSame(OutboundEmail::STATUS_FAILED, $this->delivery($bruno)->status);
        $this->assertSame(Newsletter::STATUS_SENT, $newsletter->refresh()->status);
        $this->assertSame(2, $newsletter->failed_count);
    }

    public function test_a_gate_that_throws_backs_the_row_off_and_stops_the_batch(): void
    {
        $ana = $this->subscriber('ana@exemplo.pt');
        $bruno = $this->subscriber('bruno@exemplo.pt');
        $newsletter = $this->started();

        // A BD bloqueada (ou outro erro) a meio da decisao: nada saiu, por
        // isso a linha nao pode ficar em `sending` e acabar `unknown`. Volta
        // a fila daqui a 5 minutos com a tentativa gasta: um erro que se
        // repete acaba em `failed`, em vez de ser sempre a primeira.
        $gate = Mockery::mock(OutboxGate::class);
        $gate->shouldReceive('check')->once()->andThrow(new RuntimeException('database is locked'));
        $this->app->instance(OutboxGate::class, $gate);
        Log::spy();

        $this->sender()->sendBatch();

        $delivery = $this->delivery($ana)->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $delivery->status);
        $this->assertSame(1, $delivery->attempts);
        $this->assertNull($delivery->reserved_at);
        $this->assertSame('2026-12-02 10:05:00', $delivery->next_attempt_at?->utc()->format('Y-m-d H:i:s'));

        $untouched = $this->delivery($bruno)->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $untouched->status);
        $this->assertSame(0, $untouched->attempts);
        $this->assertNull($untouched->next_attempt_at);
        $this->assertSame([], $this->transport->handedOver);
        $this->assertSame(Newsletter::STATUS_SENDING, $newsletter->refresh()->status);

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => ! str_contains((string) json_encode($context), '@')
            && $context['exception'] === RuntimeException::class
            && $context['delivery_id'] === $this->delivery($ana)->id);
    }
}
