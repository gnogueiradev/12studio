<?php

namespace Tests\Feature\Admin;

use App\Email\Locale\LocalizedEmails;
use App\Mail\InvoiceAvailableMail;
use App\Marketing\ContactKey;
use App\Models\Checkout;
use App\Models\Order;
use App\Models\User;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use RuntimeException;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O PDF da fatura emitida no Portal das Financas: carrega-se no painel
 * "Faturacao" da encomenda, fica no disco privado, e o cliente descarrega-o
 * pelo link com o guest_access_token (a conta, a pagina da compra e o email).
 */
class InvoicePdfTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const PDF = "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Mail::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function reference(array $overrides = []): array
    {
        return [
            'invoice_provider' => 'Portal das Finanças',
            'invoice_number' => 'FR 2026/42',
            'invoiced_on' => today()->toDateString(),
            ...$overrides,
        ];
    }

    /**
     * Um ficheiro verdadeiro (e nao um fake): o tipo sai do conteudo, como
     * num envio do browser.
     */
    private function file(string $name, string $content): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'fatura');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return new UploadedFile($path, $name, 'application/pdf', null, true);
    }

    private function pdf(string $name = 'Fatura Ana Silva.pdf'): UploadedFile
    {
        return $this->file($name, self::PDF);
    }

    /**
     * Como o browser manda: multipart num POST com `_method=patch`.
     *
     * @param  array<string, mixed>  $data
     */
    private function upload(Order $order, array $data): TestResponse
    {
        return $this->post(route('admin.encomendas.faturacao', $order), ['_method' => 'patch', ...$this->reference(), ...$data]);
    }

    private function admin(): User
    {
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin);

        return $admin;
    }

    /** @return list<string> */
    private function storedFiles(Order $order): array
    {
        return Storage::disk('local')->files('invoices/'.$order->id);
    }

    public function test_the_pdf_is_stored_privately_with_a_generated_name(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();

        $this->upload($order, ['invoice_pdf' => $this->pdf()])->assertSessionHasNoErrors()->assertRedirect();

        $order->refresh();
        $this->assertNotNull($order->invoice_path);
        $this->assertMatchesRegularExpression('#^invoices/'.$order->id.'/[A-Za-z0-9]{40}\.pdf$#', $order->invoice_path);
        $this->assertStringNotContainsString('Ana', $order->invoice_path);
        Storage::disk('local')->assertExists($order->invoice_path);
        $this->assertSame(self::PDF, Storage::disk('local')->get($order->invoice_path));
        $this->assertSame('FR 2026/42', $order->invoice_number);
        // Nunca vai para o cliente (nem nas props nem num toArray).
        $this->assertArrayNotHasKey('invoice_path', $order->toArray());
    }

    public function test_only_pdfs_up_to_5_mb_are_accepted(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();

        $this->upload($order, ['invoice_pdf' => UploadedFile::fake()->image('fatura.png')])->assertSessionHasErrors('invoice_pdf');
        // O conteudo conta, nao o nome nem o tipo que o browser diz.
        $this->upload($order, ['invoice_pdf' => $this->file('fatura.pdf', 'ola, nao sou um pdf')])->assertSessionHasErrors('invoice_pdf');
        $this->upload($order, ['invoice_pdf' => UploadedFile::fake()->create('fatura.pdf', 5121, 'application/pdf')])
            ->assertSessionHasErrors('invoice_pdf');

        $this->assertNull($order->fresh()->invoice_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_replacing_the_pdf_deletes_the_old_file(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();

        $this->upload($order, ['invoice_pdf' => $this->pdf()])->assertSessionHasNoErrors();
        $old = (string) $order->fresh()->invoice_path;
        $this->upload($order, ['invoice_pdf' => $this->pdf('outra.pdf')])->assertSessionHasNoErrors();
        $new = (string) $order->fresh()->invoice_path;

        $this->assertNotSame($old, $new);
        Storage::disk('local')->assertMissing($old);
        Storage::disk('local')->assertExists($new);
        $this->assertSame([$new], $this->storedFiles($order));
    }

    public function test_a_refused_reference_does_not_keep_the_uploaded_file(): void
    {
        $this->admin();
        $order = Order::factory()->create();

        $this->upload($order, ['invoice_pdf' => $this->pdf()])->assertSessionHasErrors('invoice_number');

        $this->assertNull($order->fresh()->invoice_path);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_the_old_json_patch_without_a_file_still_works_and_keeps_the_pdf(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $path = $order->fresh()->invoice_path;

        $this->patchJson(route('admin.encomendas.faturacao', $order), $this->reference([
            'invoice_provider' => 'Outro programa',
            'invoice_external_id' => 'abc-1',
            'invoice_url' => 'https://issuer.test/42',
        ]))->assertRedirect();

        $order->refresh();
        $this->assertSame('Outro programa', $order->invoice_provider);
        $this->assertSame('https://issuer.test/42', $order->invoice_url);
        $this->assertSame($path, $order->invoice_path);
        Mail::assertNothingQueued();
    }

    public function test_the_admin_sees_and_removes_the_pdf(): void
    {
        $order = Order::factory()->paid()->create(['order_number' => '2026-0042']);
        $show = route('admin.encomendas.fatura-pdf.show', $order);
        $destroy = route('admin.encomendas.fatura-pdf.destroy', $order);

        $this->get($show)->assertRedirect();
        $this->actingAs(User::factory()->production()->create())->get($show)->assertForbidden();

        $this->admin();
        $this->get($show)->assertNotFound();
        $this->upload($order, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '1']);
        $path = (string) $order->fresh()->invoice_path;
        // O worker enviou o email (InvoiceAvailableMail::send grava a data).
        Order::query()->whereKey($order->id)->update(['invoice_emailed_at' => now()]);

        $response = $this->get($show)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $response->streamedContent());

        $this->delete($destroy)->assertRedirect();

        $fresh = $order->fresh();
        $this->assertNull($fresh->invoice_path);
        // Uma fatura nova volta a sugerir o envio.
        $this->assertNull($fresh->invoice_emailed_at);
        Storage::disk('local')->assertMissing($path);
        $this->assertSame(['type' => 'success', 'message' => 'PDF da fatura removido.'], session('inertia.flash_data.toast'));
        $this->get($show)->assertNotFound();
    }

    public function test_removing_when_there_is_no_pdf_says_so(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();

        $this->delete(route('admin.encomendas.fatura-pdf.destroy', $order))->assertRedirect();

        $this->assertSame(['type' => 'info', 'message' => 'Não havia PDF para remover.'], session('inertia.flash_data.toast'));
        $this->assertNull($order->fresh()->invoice_path);
    }

    public function test_a_failed_file_delete_is_logged_with_the_order_only(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create(['invoice_path' => 'invoices/1/'.str_repeat('d', 40).'.pdf']);
        $disk = Mockery::mock(Filesystem::class);
        $disk->shouldReceive('delete')->once()->andReturnFalse();
        Storage::set('local', $disk);
        Log::spy();

        $this->delete(route('admin.encomendas.fatura-pdf.destroy', $order))->assertRedirect();

        $this->assertNull($order->fresh()->invoice_path);
        Log::shouldHaveReceived('warning')->once()->with(Mockery::type('string'), ['order_id' => $order->id]);
    }

    public function test_the_order_page_tells_the_admin_about_the_pdf(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();
        $etsy = Order::factory()->paid()->channel('etsy')->create();
        $noEmail = Order::factory()->paid()->create(['email' => null]);

        $this->get(route('admin.encomendas.show', $order))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.hasPdf', false)
            ->where('operations.billing.emailedAt', null)
            ->where('operations.billing.canNotify', true));
        $this->get(route('admin.encomendas.show', $etsy))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.canNotify', false));
        $this->get(route('admin.encomendas.show', $noEmail))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.canNotify', false));

        $this->upload($order, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '1']);
        // So depois de o email sair de facto (no worker) ha data para mostrar.
        $this->get(route('admin.encomendas.show', $order))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.emailedAt', null));
        Order::query()->whereKey($order->id)->update(['invoice_emailed_at' => now()]);

        $this->get(route('admin.encomendas.show', $order))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.hasPdf', true)
            ->where('operations.billing.emailedAt', now()->timezone('Europe/Lisbon')->format('d/m/Y'))
            ->missing('operations.billing.path'));
    }

    public function test_the_customer_downloads_the_pdf_with_the_signed_link(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create(['order_number' => '2026-0042']);
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $url = (string) $order->fresh()->invoiceDownloadUrl();
        Auth::logout();
        // Com a montra fechada tambem: o link vai num email.
        config(['access.store_open' => false]);

        $this->assertMatchesRegularExpression('#/fatura/'.$order->id.'/[a-f0-9]{64}$#', $url);
        $response = $this->get($url)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertDownload('fatura-2026-0042.pdf');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(self::PDF, $response->streamedContent());
    }

    public function test_the_payment_link_token_never_opens_the_invoice(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);

        // O token do /pagar anda por DMs: com ele nao se chega a fatura.
        $this->get('/fatura/'.$order->guest_access_token)->assertNotFound();
        $this->get('/fatura/'.$order->id.'/'.$order->guest_access_token)->assertNotFound();
        $this->get('/fatura/'.$order->id.'/'.hash_hmac('sha256', 'invoice:'.$order->id.':'.$order->guest_access_token, (string) config('app.key')))->assertNotFound();
        $this->get((string) $order->fresh()->invoiceDownloadUrl())->assertOk();
    }

    public function test_the_download_is_404_with_a_wrong_signature_or_without_a_pdf(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();
        $other = Order::factory()->paid()->create();
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $this->upload($other, ['invoice_pdf' => $this->pdf()]);
        $signature = (string) Str::afterLast((string) $order->fresh()->invoiceDownloadUrl(), '/');

        $this->get('/fatura/'.$order->id.'/'.substr($signature, 0, 63).($signature[63] === 'a' ? 'b' : 'a'))->assertNotFound();
        $this->get('/fatura/'.$order->id.'/'.str_repeat('a', 64))->assertNotFound();
        // A assinatura de uma encomenda nao abre outra.
        $this->get('/fatura/'.$other->id.'/'.$signature)->assertNotFound();
        $this->get('/fatura/99999999/'.$signature)->assertNotFound();
        $this->get('/fatura/'.$order->id.'/curta')->assertNotFound();
        $this->get('/fatura/99999999999999999999999999/'.$signature)->assertNotFound();

        // Sem PDF nao ha link; e um caminho gravado sem o ficheiro no disco e 404.
        $this->assertNull(Order::factory()->paid()->create()->invoiceDownloadUrl());
        $missing = Order::factory()->paid()->create(['invoice_path' => 'invoices/1/'.str_repeat('b', 40).'.pdf']);
        $this->get((string) $missing->invoiceDownloadUrl())->assertNotFound();
    }

    public function test_the_old_link_dies_when_the_pdf_is_replaced_or_removed(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $first = (string) $order->fresh()->invoiceDownloadUrl();

        $this->upload($order, ['invoice_pdf' => $this->pdf('outra.pdf')]);
        $second = (string) $order->fresh()->invoiceDownloadUrl();

        $this->assertNotSame($first, $second);
        $this->get($first)->assertNotFound();
        $this->get($second)->assertOk();

        $this->delete(route('admin.encomendas.fatura-pdf.destroy', $order));

        $this->get($second)->assertNotFound();
    }

    public function test_the_customer_is_emailed_once_when_asked(): void
    {
        $this->admin();
        // Na lingua da compra, como o aviso de expedicao.
        app(LocalizedEmails::class)->enable();
        $order = Order::factory()->paid()->channel('website')->create(['email' => 'ana@exemplo.pt', 'locale' => 'en']);

        $this->upload($order, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '1'])->assertSessionHasNoErrors();

        Mail::assertQueued(InvoiceAvailableMail::class, 1);
        Mail::assertQueued(InvoiceAvailableMail::class, fn (InvoiceAvailableMail $mail): bool => $mail->hasTo('ana@exemplo.pt')
            && $mail->order->is($order)
            && $mail->locale === 'en');
        // Na fila ainda nao saiu: a data so se grava no envio real.
        $this->assertNull($order->fresh()->invoice_emailed_at);
    }

    public function test_the_email_can_be_sent_again_for_the_pdf_already_there(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt']);
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $path = $order->fresh()->invoice_path;
        Mail::assertNothingQueued();

        $this->upload($order, ['notify_customer' => '1'])->assertSessionHasNoErrors();

        Mail::assertQueued(InvoiceAvailableMail::class, 1);
        $this->assertSame($path, $order->fresh()->invoice_path);
        $this->assertNull($order->fresh()->invoice_emailed_at);
        $this->assertSame(['type' => 'success', 'message' => 'Fatura guardada. O email ao cliente vai seguir dentro de momentos.'], session('inertia.flash_data.toast'));
    }

    public function test_a_failed_email_keeps_the_invoice_and_says_so(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt']);
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp em baixo'));

        $this->upload($order, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '1'])->assertRedirect();

        $fresh = $order->fresh();
        $this->assertNotNull($fresh->invoice_path);
        Storage::disk('local')->assertExists((string) $fresh->invoice_path);
        $this->assertNull($fresh->invoice_emailed_at);
        $this->assertSame(
            ['type' => 'error', 'message' => 'Fatura guardada, mas o email não seguiu — tenta outra vez.'],
            session('inertia.flash_data.toast'),
        );
    }

    public function test_no_email_without_the_box_ticked(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();

        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $this->upload($order, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '0']);

        Mail::assertNothingQueued();
        $this->assertNull($order->fresh()->invoice_emailed_at);
    }

    public function test_no_email_for_etsy_without_an_email_or_without_a_pdf(): void
    {
        $this->admin();
        $etsy = Order::factory()->paid()->channel('etsy')->create(['email' => 'comprador@exemplo.pt']);
        $noEmail = Order::factory()->paid()->create(['email' => null]);
        $noPdf = Order::factory()->paid()->create();

        $this->upload($etsy, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '1'])->assertSessionHasNoErrors();
        $this->upload($noEmail, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '1'])->assertSessionHasNoErrors();
        $this->upload($noPdf, ['notify_customer' => '1'])->assertSessionHasNoErrors();

        Mail::assertNothingQueued();
        $this->assertNull($etsy->fresh()->invoice_emailed_at);
        $this->assertNull($noEmail->fresh()->invoice_emailed_at);
        $this->assertNull($noPdf->fresh()->invoice_emailed_at);
    }

    public function test_the_email_links_straight_to_the_download(): void
    {
        $order = Order::factory()->paid()->create(['order_number' => '2026-0042', 'customer_name' => 'Ana Silva', 'invoice_path' => 'invoices/1/x.pdf']);

        $html = (new InvoiceAvailableMail($order))->render();

        $this->assertStringContainsString(e((string) $order->invoiceDownloadUrl()), $html);
        $this->assertStringNotContainsString($order->guest_access_token, $html);
        $this->assertStringNotContainsString('/e/', $html);
        $this->assertStringContainsString('2026-0042', $html);
    }

    public function test_a_queued_email_is_dropped_if_the_pdf_is_gone_when_it_goes_out(): void
    {
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'invoice_path' => 'invoices/1/x.pdf']);
        $mail = (new InvoiceAvailableMail($order))->to('ana@exemplo.pt');
        // O mailer verdadeiro (array), como o worker o usa: fora do Mail::fake.
        $mailer = (new MailManager($this->app))->mailer('array');
        $transport = $mailer->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        Order::query()->whereKey($order->id)->update(['invoice_path' => null]);
        $this->assertNull($mail->send($mailer));
        $this->assertCount(0, $transport->messages());
        $this->assertNull($order->fresh()->invoice_emailed_at);

        // Com o PDF trocado entretanto, sai com o link do PDF de agora.
        Order::query()->whereKey($order->id)->update(['invoice_path' => 'invoices/1/y.pdf']);
        $this->assertNotNull($mail->send($mailer));
        $this->assertCount(1, $transport->messages());
        // So o envio real marca a data que o backoffice mostra.
        $this->assertNotNull($order->fresh()->invoice_emailed_at);
        $this->assertStringContainsString(
            e((string) $order->fresh()->invoiceDownloadUrl()),
            (string) $transport->messages()->first()?->getOriginalMessage()->getHtmlBody(),
        );
    }

    public function test_the_preview_never_shows_a_real_link(): void
    {
        $admin = User::factory()->admin()->create();
        $order = Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'invoice_path' => 'invoices/1/x.pdf']);

        $html = (string) $this->actingAs($admin)
            ->get(route('admin.marketing.templates.preview', ['key' => 'invoice_available']))
            ->assertOk()
            ->assertHeader('X-Template-Sample', '1')
            ->assertHeader('X-Template-Subject', rawurlencode('A fatura da encomenda 2026-0042'))
            ->getContent();
        $this->assertStringNotContainsString('/fatura/', $html);

        // "Ver como" um cliente com encomendas: o link continua inerte.
        $html = (string) $this->get(route('admin.marketing.templates.preview', ['key' => 'invoice_available', 'contacto' => ContactKey::encode('ana@exemplo.pt')]))
            ->assertOk()
            ->getContent();
        $this->assertStringNotContainsString((string) Str::afterLast((string) $order->invoiceDownloadUrl(), '/'), $html);
        $this->assertStringNotContainsString('/fatura/', $html);
    }

    public function test_the_account_order_page_offers_the_download_only_with_a_pdf(): void
    {
        $this->fakeStripe();
        config(['access.store_open' => true]);
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        $user = User::factory()->create();
        $with = Order::factory()->paid()->create(['user_id' => $user->id, 'order_number' => '2026-0100', 'invoice_path' => 'invoices/1/x.pdf']);
        $without = Order::factory()->paid()->create(['user_id' => $user->id, 'order_number' => '2026-0101']);
        $theirs = Order::factory()->paid()->create(['user_id' => User::factory()->create()->id, 'order_number' => '2026-0102', 'invoice_path' => 'invoices/2/x.pdf']);

        $this->actingAs($user, 'customer');
        Auth::shouldUse('web');

        $this->get('/conta/encomendas/'.$with->order_number)->assertInertia(fn (Assert $page) => $page
            ->where('order.invoiceUrl', $with->invoiceDownloadUrl()));
        $this->get('/conta/encomendas/'.$without->order_number)->assertInertia(fn (Assert $page) => $page
            ->where('order.invoiceUrl', null));
        $this->get('/conta/encomendas/'.$theirs->order_number)->assertNotFound();
    }

    public function test_the_purchase_page_never_offers_the_invoice(): void
    {
        $this->fakeStripe();
        config(['access.store_open' => true]);
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        $with = Order::factory()->paid()->create(['invoice_path' => 'invoices/1/x.pdf']);
        $checkout = Checkout::factory()->create(['order_id' => $with->id, 'status' => 'completed']);

        // O link da compra tambem se partilha: a fatura so na conta e no email.
        $page = $this->get('/compra/'.$checkout->token)->assertInertia(fn (Assert $page) => $page
            ->missing('purchase.invoiceUrl'));
        $this->assertStringNotContainsString('/fatura/', (string) $page->getContent());
    }
}
