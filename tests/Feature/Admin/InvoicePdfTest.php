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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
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
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $path = (string) $order->fresh()->invoice_path;

        $response = $this->get($show)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringStartsWith('inline', (string) $response->headers->get('Content-Disposition'));
        $this->assertSame(self::PDF, $response->streamedContent());

        $this->delete($destroy)->assertRedirect();

        $this->assertNull($order->fresh()->invoice_path);
        Storage::disk('local')->assertMissing($path);
        $this->get($show)->assertNotFound();
    }

    public function test_the_order_page_tells_the_admin_about_the_pdf(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create();
        $etsy = Order::factory()->paid()->channel('etsy')->create();

        $this->get(route('admin.encomendas.show', $order))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.hasPdf', false)
            ->where('operations.billing.emailedAt', null)
            ->where('operations.billing.canNotify', true));
        $this->get(route('admin.encomendas.show', $etsy))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.canNotify', false));

        $this->upload($order, ['invoice_pdf' => $this->pdf(), 'notify_customer' => '1']);

        $this->get(route('admin.encomendas.show', $order))->assertInertia(fn (Assert $page) => $page
            ->where('operations.billing.hasPdf', true)
            ->where('operations.billing.emailedAt', now()->timezone('Europe/Lisbon')->format('d/m/Y'))
            ->missing('operations.billing.path'));
    }

    public function test_the_customer_downloads_the_pdf_with_the_order_token(): void
    {
        $this->admin();
        $order = Order::factory()->paid()->create(['order_number' => '2026-0042']);
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        Auth::logout();
        // Com a montra fechada tambem: o link vai num email.
        config(['access.store_open' => false]);

        $response = $this->get('/fatura/'.$order->guest_access_token)->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Robots-Tag', 'noindex')
            ->assertDownload('fatura-2026-0042.pdf');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(self::PDF, $response->streamedContent());
    }

    public function test_the_download_is_404_without_a_matching_token_or_a_pdf(): void
    {
        $withoutPdf = Order::factory()->paid()->create();
        $this->get('/fatura/'.$withoutPdf->guest_access_token)->assertNotFound();
        $this->get('/fatura/'.str_repeat('a', 64))->assertNotFound();
        $this->get('/fatura/curto')->assertNotFound();

        // O caminho gravado sem o ficheiro no disco.
        $missing = Order::factory()->paid()->create(['invoice_path' => 'invoices/1/'.str_repeat('b', 40).'.pdf']);
        $this->get('/fatura/'.$missing->guest_access_token)->assertNotFound();

        // O token de outra encomenda nao abre esta.
        $this->admin();
        $order = Order::factory()->paid()->create();
        $this->upload($order, ['invoice_pdf' => $this->pdf()]);
        $token = $order->guest_access_token;
        $this->get('/fatura/'.substr($token, 0, 63).($token[63] === 'a' ? 'b' : 'a'))->assertNotFound();
        $this->get('/fatura/'.$token)->assertOk();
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
        $this->assertNotNull($order->fresh()->invoice_emailed_at);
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

        $this->assertStringContainsString(e(route('invoice.download', $order->guest_access_token)), $html);
        $this->assertStringNotContainsString('/e/', $html);
        $this->assertStringContainsString('2026-0042', $html);
    }

    public function test_the_preview_never_shows_a_real_token(): void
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
        $this->assertStringNotContainsString($order->guest_access_token, $html);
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
            ->where('order.invoiceUrl', route('invoice.download', $with->guest_access_token)));
        $this->get('/conta/encomendas/'.$without->order_number)->assertInertia(fn (Assert $page) => $page
            ->where('order.invoiceUrl', null));
        $this->get('/conta/encomendas/'.$theirs->order_number)->assertNotFound();
    }

    public function test_the_purchase_page_offers_the_download_only_with_a_pdf(): void
    {
        $this->fakeStripe();
        config(['access.store_open' => true]);
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        $with = Order::factory()->paid()->create(['invoice_path' => 'invoices/1/x.pdf']);
        $without = Order::factory()->paid()->create();
        $withCheckout = Checkout::factory()->create(['order_id' => $with->id, 'status' => 'completed']);
        $withoutCheckout = Checkout::factory()->create(['order_id' => $without->id, 'status' => 'completed']);

        $this->get('/compra/'.$withCheckout->token)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.invoiceUrl', route('invoice.download', $with->guest_access_token)));
        $this->get('/compra/'.$withoutCheckout->token)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.invoiceUrl', null));
        $this->get('/compra/'.Checkout::factory()->create()->token)->assertInertia(fn (Assert $page) => $page
            ->where('purchase.invoiceUrl', null));
    }
}
