<?php

namespace Tests\Feature\Email;

use App\Email\EmailFamily;
use App\Email\OutboxDelivery;
use App\Email\Tracking\ClickTracking;
use App\Email\Tracking\TrackedLinks;
use App\Mail\NewsletterMail;
use App\Models\EmailLink;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\Subscriptions;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mime\Email;
use Tests\Feature\Newsletter\ScriptedTransport;
use Tests\TestCase;

/**
 * Os links com token na caixa de saida: so os links para o proprio site, so
 * nas familias marketing e cliente, nunca os de saida e de preferencias, e
 * nada muda com a medicao desligada.
 */
class TrackedLinksTest extends TestCase
{
    use RefreshDatabase;

    private const SHOP = 'https://12studio.test';

    private ScriptedTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();

        // Uma quarta as 10:00 (Lisboa = UTC em dezembro): dentro das horas.
        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->transport = new ScriptedTransport;
        Mail::extend('scripted', fn (): ScriptedTransport => $this->transport);
        config([
            'mail.mailers.scripted' => ['transport' => 'scripted'],
            'mail.default' => 'scripted',
            'app.url' => self::SHOP,
        ]);
    }

    private function tracking(): ClickTracking
    {
        return app(ClickTracking::class);
    }

    /** Uma linha de uma campanha, com inscricao confirmada: passa o gate. */
    private function marketingRow(string $email = 'ana@exemplo.pt'): OutboundEmail
    {
        $subscription = NewsletterSubscription::factory()->create(['email' => $email]);

        return OutboundEmail::factory()->create([
            'email' => $email,
            'family' => EmailFamily::MARKETING,
            'kind' => OutboundEmail::KIND_NEWSLETTER,
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => 1,
            'newsletter_subscription_id' => $subscription->id,
        ]);
    }

    private function mail(string $html, string $text, string $family = EmailFamily::MARKETING, ?string $email = null): NewsletterMail
    {
        $subscription = $email === null ? null : NewsletterSubscription::query()->where('email', $email)->first();
        $subscriptions = app(Subscriptions::class);

        return new NewsletterMail(
            'Campanha',
            'Novidades',
            $html,
            $text,
            $subscription === null ? null : $subscriptions->unsubscribeUrl($subscription),
            $subscription === null ? null : $subscriptions->preferencesUrl($subscription),
            $family,
        );
    }

    private function deliver(OutboundEmail $row, Mailable $mail): bool
    {
        return app(OutboxDelivery::class)->deliver(
            $row->id,
            fn (): ?string => null,
            fn (): Mailable => $mail,
            'Teste',
        );
    }

    private function html(int $index = 0): string
    {
        return (string) $this->transport->sent[$index]->getHtmlBody();
    }

    private function text(int $index = 0): string
    {
        return (string) $this->transport->sent[$index]->getTextBody();
    }

    /** A parte de texto como o NewsletterMail a monta (a vista acrescenta o fim de linha). */
    private function plain(string $body): string
    {
        return view('mail.newsletter.plain', ['body' => $body])->render();
    }

    private function trackedUrl(OutboundEmail $row, string $url): string
    {
        $link = EmailLink::query()
            ->where('outbound_email_id', $row->id)
            ->where('url_hash', hash('sha256', $url))
            ->sole();

        return app(TrackedLinks::class)->url($link);
    }

    public function test_marketing_links_to_the_shop_go_through_e_tokens_in_html_and_text(): void
    {
        $this->tracking()->enable();
        $row = $this->marketingRow();
        $product = self::SHOP.'/produtos/vaso-espiral';
        $home = self::SHOP.'/';

        $this->assertTrue($this->deliver($row, $this->mail(
            "<p><a href=\"{$product}\">Vaso</a> e a <a href=\"{$home}\">loja</a>.</p>",
            "Vaso: {$product}\nLoja: {$home}\n",
            email: 'ana@exemplo.pt',
        )));

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
        $links = EmailLink::query()->where('outbound_email_id', $row->id)->orderBy('id')->get();
        $this->assertSame([$product, $home], $links->pluck('url')->all());
        $this->assertSame(0, $links[0]->clicks);

        $trackedProduct = $this->trackedUrl($row, $product);
        $trackedHome = $this->trackedUrl($row, $home);
        $this->assertSame(self::SHOP.'/e/'.$links[0]->token, $trackedProduct);

        $html = $this->html();
        $this->assertStringContainsString("<a href=\"{$trackedProduct}\">Vaso</a>", $html);
        $this->assertStringContainsString("<a href=\"{$trackedHome}\">loja</a>", $html);
        $this->assertStringNotContainsString('produtos/vaso-espiral', $html);

        $text = $this->text();
        $this->assertStringContainsString("Vaso: {$trackedProduct}\n", $text);
        $this->assertStringContainsString("Loja: {$trackedHome}\n", $text);
        $this->assertStringNotContainsString('produtos/vaso-espiral', $text);

        // A marca da caixa de saida continua la.
        $this->assertSame('1', $this->transport->sent[0]->getHeaders()->get(EmailFamily::OUTBOX_HEADER)?->getBodyAsString());
    }

    public function test_opt_out_and_preferences_links_are_never_rewritten(): void
    {
        $this->tracking()->enable();
        $row = $this->marketingRow();
        $subscription = NewsletterSubscription::query()->where('email', 'ana@exemplo.pt')->sole();
        $unsubscribe = app(Subscriptions::class)->unsubscribeUrl($subscription);
        $preferences = app(Subscriptions::class)->preferencesUrl($subscription);
        $home = self::SHOP.'/';
        // Com e sem prefixo de lingua, e os da conta de cliente.
        $kept = [
            self::SHOP.'/en/newsletter/sair/'.$subscription->id.'?signature=abc',
            self::SHOP.'/fr/email/preferencias/'.$subscription->id.'?signature=def',
            self::SHOP.'/ofertas/sair/7?signature=ghi',
            self::SHOP.'/es/ofertas/sair/7?signature=jkl',
            self::SHOP.'/e/'.str_repeat('a', 32),
        ];
        $anchors = implode(' ', array_map(fn (string $url): string => "<a href=\"{$url}\">x</a>", $kept));
        $lines = implode("\n", $kept);

        $this->deliver($row, $this->mail(
            "<p><a href=\"{$home}\">Loja</a> {$anchors}</p><p><a href=\"".NewsletterRenderer::UNSUBSCRIBE_MARKER.'">Sair</a> <a href="'.NewsletterRenderer::PREFERENCES_MARKER.'">Preferencias</a></p>',
            "Loja: {$home}\n{$lines}\nSair: ".NewsletterRenderer::UNSUBSCRIBE_MARKER."\nPreferencias: ".NewsletterRenderer::PREFERENCES_MARKER."\n",
            email: 'ana@exemplo.pt',
        ));

        $html = $this->html();
        $text = $this->text();
        foreach ([$unsubscribe, $preferences, ...$kept] as $url) {
            $this->assertStringContainsString("href=\"{$url}\"", $html);
            $this->assertStringContainsString($url."\n", $text);
        }

        // So a loja ganhou token: a saida comeca pela loja e ficou inteira.
        $this->assertSame([$home], EmailLink::query()->pluck('url')->all());
        $this->assertStringContainsString('href="'.$this->trackedUrl($row, $home).'"', $html);

        $headers = $this->transport->sent[0]->getHeaders();
        $this->assertSame("<{$unsubscribe}>", $headers->get('List-Unsubscribe')?->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $headers->get('List-Unsubscribe-Post')?->getBodyAsString());
    }

    public function test_the_invoice_download_link_is_never_rewritten(): void
    {
        $this->tracking()->enable();
        $row = $this->marketingRow();
        $home = self::SHOP.'/';
        // O link assinado do PDF da fatura: nunca vai para `email_links`.
        $invoice = self::SHOP.'/fatura/42/'.str_repeat('ab', 32);

        $this->deliver($row, $this->mail(
            "<p><a href=\"{$home}\">Loja</a> <a href=\"{$invoice}\">Fatura</a></p>",
            "Loja: {$home}\nFatura: {$invoice}\n",
        ));

        $this->assertStringContainsString("href=\"{$invoice}\"", $this->html());
        $this->assertStringContainsString($invoice."\n", $this->text());
        $this->assertSame([$home], EmailLink::query()->pluck('url')->all());
    }

    public function test_external_and_mailto_links_are_kept(): void
    {
        $this->tracking()->enable();
        $row = $this->marketingRow();
        $html = '<p><a href="https://www.google.com/search?q=12studio&amp;hl=pt">Opinioes</a>'
            .' <a href="mailto:ola@12studio.test">Email</a>'
            .' <a href="http://outro.pt/'.self::SHOP.'">Outro</a>'
            .' <a href="https://12studio.test.outro.pt/promo">Parecido</a>'
            .' <a href="ftp://12studio.test/ficheiro">FTP</a>'
            // O parse_url ve o host da loja; o browser vai para evil.example.
            .' <a href="https://evil.example\@12studio.test/x">Barra</a>'
            .' <a href="https://evil.example@12studio.test/x">Arroba</a>'
            .' <a href="/produtos">Relativo</a></p>';
        $text = "Opinioes: https://www.google.com/search?q=12studio&hl=pt\nEmail: mailto:ola@12studio.test\n";

        $this->deliver($row, $this->mail($html, $text, email: 'ana@exemplo.pt'));

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
        $this->assertSame($html, $this->html());
        $this->assertSame($this->plain($text), $this->text());
        $this->assertSame(0, EmailLink::query()->count());
    }

    public function test_transactional_and_request_rows_are_not_rewritten(): void
    {
        $this->tracking()->enable();
        $links = app(TrackedLinks::class);
        $html = '<p><a href="'.self::SHOP.'/encomenda/123">A tua encomenda</a></p>';
        $text = 'A tua encomenda: '.self::SHOP."/encomenda/123\n";

        foreach ([EmailFamily::TRANSACTIONAL, EmailFamily::REQUEST] as $index => $family) {
            $row = OutboundEmail::factory()->create([
                'email' => "pessoa{$index}@exemplo.pt",
                'family' => $family,
                'kind' => 'outbox_test',
                'source_type' => OutboundEmail::SOURCE_AUTOMATION,
                'source_id' => $index + 1,
            ]);
            $this->assertFalse($links->applies($row));

            $this->deliver($row, $this->mail($html, $text, $family));

            $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
            $this->assertSame($html, $this->html($index));
            $this->assertSame($this->plain($text), $this->text($index));
        }

        $this->assertSame(0, EmailLink::query()->count());

        // Cliente e marketing da caixa de saida medem; um email direto (sem
        // origem) nao, mesmo de marketing.
        $this->assertTrue($links->applies(OutboundEmail::factory()->make(['family' => EmailFamily::CUSTOMER, 'source_type' => OutboundEmail::SOURCE_AUTOMATION])));
        $this->assertTrue($links->applies(OutboundEmail::factory()->make(['family' => EmailFamily::MARKETING, 'source_type' => OutboundEmail::SOURCE_NEWSLETTER])));
        $this->assertFalse($links->applies(OutboundEmail::factory()->make(['family' => EmailFamily::MARKETING, 'source_type' => null])));
        $this->assertFalse($links->applies(OutboundEmail::factory()->make(['family' => EmailFamily::INTERNAL, 'source_type' => OutboundEmail::SOURCE_AUTOMATION])));
    }

    public function test_tracking_off_sends_the_same_bytes_and_writes_no_links(): void
    {
        // Desligada por omissao, e desligada outra vez depois de ligada.
        $this->assertFalse($this->tracking()->enabled());
        $this->tracking()->enable();
        $this->assertTrue($this->tracking()->enabled());
        $this->tracking()->disable();
        $this->assertFalse($this->tracking()->enabled());

        $row = $this->marketingRow();
        $subscription = NewsletterSubscription::query()->where('email', 'ana@exemplo.pt')->sole();
        $unsubscribe = app(Subscriptions::class)->unsubscribeUrl($subscription);
        $html = '<p><a href="'.self::SHOP.'/produtos/vaso">Vaso</a> <a href="'.NewsletterRenderer::UNSUBSCRIBE_MARKER.'">Sair</a></p>';
        $text = 'Vaso: '.self::SHOP."/produtos/vaso\nSair: ".NewsletterRenderer::UNSUBSCRIBE_MARKER."\n";

        $this->deliver($row, $this->mail($html, $text, email: 'ana@exemplo.pt'));

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
        $this->assertSame(str_replace(NewsletterRenderer::UNSUBSCRIBE_MARKER, $unsubscribe, $html), $this->html());
        $this->assertSame($this->plain(str_replace(NewsletterRenderer::UNSUBSCRIBE_MARKER, $unsubscribe, $text)), $this->text());
        $this->assertSame(0, EmailLink::query()->count());
    }

    public function test_the_same_url_twice_gets_one_link_and_a_retry_reuses_it(): void
    {
        $this->tracking()->enable();
        $row = $this->marketingRow();
        $product = self::SHOP.'/produtos/vaso';
        $mail = fn (): NewsletterMail => $this->mail(
            "<p><a href=\"{$product}\">Vaso</a> <a href=\"{$product}\"><img src=\"".self::SHOP.'/storage/vaso.jpg" alt=""></a></p>'
                ."<div style=\"background-image:url({$product})\"></div>",
            "Vaso: {$product}\nOutra vez: {$product}\n",
            email: 'ana@exemplo.pt',
        );
        // A primeira tentativa: o servidor recusa por agora, e o email volta a fila.
        $this->transport->script = [new UnexpectedResponseException('450 Mailbox busy', 450)];

        $this->assertFalse($this->deliver($row, $mail()));
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->refresh()->status);
        $this->assertSame(1, EmailLink::query()->count());
        $first = EmailLink::query()->sole();

        $this->assertTrue($this->deliver($row, $mail()));

        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
        $this->assertSame(1, EmailLink::query()->count());
        $this->assertSame($first->token, EmailLink::query()->sole()->token);
        $tracked = app(TrackedLinks::class)->url($first);
        $this->assertSame(2, substr_count($this->html(), "href=\"{$tracked}\""));
        $this->assertSame(2, substr_count($this->text(), $tracked));
        // Uma imagem ou um estilo nao sao links: nunca passam pelo /e/.
        $this->assertStringContainsString('src="'.self::SHOP.'/storage/vaso.jpg"', $this->html());
        $this->assertStringContainsString("style=\"background-image:url({$product})\"", $this->html());
    }

    public function test_signed_urls_with_amp_entities_are_stored_decoded(): void
    {
        $this->tracking()->enable();
        $row = $this->marketingRow();
        // Como o link do carrinho abandonado: assinado, com prazo, e com `&`.
        $recover = rtrim((string) config('app.url'), '/').URL::temporarySignedRoute(
            'store.cart.recover-cart',
            now()->addDays(7),
            ['cart' => 5],
            absolute: false,
        );
        $this->assertStringContainsString('&signature=', $recover);
        $encoded = e($recover);

        $this->deliver($row, $this->mail(
            "<p><a href=\"{$encoded}\">Voltar ao carrinho</a></p><p>Ou copia: {$encoded}</p>",
            "Voltar ao carrinho: {$recover}\n",
            email: 'ana@exemplo.pt',
        ));

        $link = EmailLink::query()->sole();
        $this->assertSame($recover, $link->url);
        $this->assertSame(hash('sha256', $recover), $link->url_hash);

        $tracked = app(TrackedLinks::class)->url($link);
        $this->assertSame("<p><a href=\"{$tracked}\">Voltar ao carrinho</a></p><p>Ou copia: {$tracked}</p>", $this->html());
        $this->assertSame($this->plain("Voltar ao carrinho: {$tracked}\n"), $this->text());
    }

    public function test_tokens_are_random_32_chars_and_carry_no_row_id(): void
    {
        $this->tracking()->enable();
        $product = self::SHOP.'/produtos/vaso';
        $home = self::SHOP.'/';
        $rows = [$this->marketingRow('ana@exemplo.pt'), $this->marketingRow('rui@exemplo.pt')];

        foreach ($rows as $row) {
            $this->deliver($row, $this->mail(
                "<a href=\"{$product}\">Vaso</a> <a href=\"{$home}\">Loja</a>",
                "{$product}\n{$home}\n",
                email: $row->email,
            ));
        }

        $tokens = EmailLink::query()->pluck('token')->all();
        $this->assertCount(4, $tokens);
        $this->assertCount(4, array_unique($tokens));
        foreach (EmailLink::query()->get() as $link) {
            $this->assertMatchesRegularExpression('/\A[A-Za-z0-9]{32}\z/', $link->token);
            // So o token: nem o id da linha, nem o URL, nem uma query.
            $this->assertSame(self::SHOP.'/e/'.$link->token, app(TrackedLinks::class)->url($link));
            $this->assertNotSame(hash('sha256', $link->url), $link->token);
        }
    }

    public function test_email_links_are_pruned_after_24_months(): void
    {
        $old = EmailLink::factory()->create(['created_at' => now()->subMonths(OutboundEmail::RETENTION_MONTHS)->subDay()]);
        $recent = EmailLink::factory()->create(['created_at' => now()->subMonths(OutboundEmail::RETENTION_MONTHS - 1)]);

        $this->artisan('model:prune', ['--model' => [EmailLink::class]])->assertExitCode(0);

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);

        // E o agendador das 04:45 leva-as.
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));
        $this->assertStringContainsString('EmailLink', (string) $event?->command);

        $this->assertTrue($recent->outboundEmail()->is(OutboundEmail::query()->find($recent->outbound_email_id)));
        $this->assertSame([$recent->id], OutboundEmail::query()->findOrFail($recent->outbound_email_id)->links()->pluck('id')->all());
    }

    public function test_a_rewrite_that_fails_sends_nothing_and_requeues_the_row(): void
    {
        $this->tracking()->enable();
        // As escritas em `email_links` falham (a BD bloqueada so nesta tabela).
        DB::statement("CREATE TRIGGER email_links_locked BEFORE INSERT ON email_links BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
        $row = $this->marketingRow();

        // Um erro deste email: a corrida segue, e nada saiu sem medicao.
        $this->assertTrue($this->deliver($row, $this->mail(
            '<a href="'.self::SHOP.'/produtos/vaso">Vaso</a>',
            self::SHOP."/produtos/vaso\n",
            email: 'ana@exemplo.pt',
        )));

        $this->assertSame([], $this->transport->handedOver);
        $row->refresh();
        $this->assertSame(OutboundEmail::STATUS_QUEUED, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertNull($row->sent_at);
        $this->assertSame('2026-12-02 10:05:00', $row->next_attempt_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(0, EmailLink::query()->count());

        // Com a BD de volta, sai medido.
        DB::statement('DROP TRIGGER email_links_locked');
        $this->assertTrue($this->deliver($row, $this->mail(
            '<a href="'.self::SHOP.'/produtos/vaso">Vaso</a>',
            self::SHOP."/produtos/vaso\n",
            email: 'ana@exemplo.pt',
        )));
        $this->assertSame(OutboundEmail::STATUS_SENT, $row->refresh()->status);
        $this->assertStringContainsString('/e/'.EmailLink::query()->sole()->token, $this->html());
    }

    /** O HTML e o texto reescritos continuam em UTF-8, com os acentos inteiros. */
    public function test_the_rewritten_message_keeps_its_charset(): void
    {
        $this->tracking()->enable();
        $row = $this->marketingRow();

        $this->deliver($row, $this->mail(
            '<p>Peças <a href="'.self::SHOP.'/produtos/vaso">à mão</a></p>',
            'Peças à mão: '.self::SHOP."/produtos/vaso\n",
            email: 'ana@exemplo.pt',
        ));

        $sent = $this->transport->sent[0];
        $this->assertInstanceOf(Email::class, $sent);
        $this->assertSame('utf-8', $sent->getHtmlCharset());
        $this->assertSame('utf-8', $sent->getTextCharset());
        $this->assertStringContainsString('Peças <a href="'.app(TrackedLinks::class)->url(EmailLink::query()->sole()).'">à mão</a>', $this->html());
    }
}
