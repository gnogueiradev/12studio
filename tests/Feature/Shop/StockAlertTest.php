<?php

namespace Tests\Feature\Shop;

use App\Automations\Automations;
use App\Automations\BackInStockAutomation;
use App\Email\Suppressions;
use App\Marketing\ContactPrivacy;
use App\Models\EmailSuppression;
use App\Models\Product;
use App\Models\StockAlert;
use App\Models\Variant;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * O "Avisa-me quando voltar" na pagina do produto: o formulario so aparece
 * numa variante esgotada de um produto de stock (sem encomenda), e o pedido
 * responde sempre o mesmo, seja novo, repetido ou de uma variante que nao
 * conta (nada diz quem pediu o que).
 */
class StockAlertTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        app(Automations::class)->enable(BackInStockAutomation::KEY, null);
    }

    /** O vaso com uma variante em stock e outra esgotada. */
    private function vaso(array $attributes = []): Product
    {
        $product = Product::factory()->create(['name' => 'Vaso', 'slug' => 'vaso'] + $attributes);
        Variant::factory()->for($product)->isDefault()->create(['stock' => 3, 'color_id' => null]);
        Variant::factory()->for($product)->create(['stock' => 0, 'color_id' => null]);

        return $product;
    }

    private function sentMessage(): string
    {
        return trans('store.stock_alert.sent');
    }

    /** Cada pedido de outro IP, menos quando se testa o limite. */
    private int $ip = 0;

    private function ask(Variant|int $variant, array $data = ['email' => 'ana@exemplo.pt'], ?string $ip = null): TestResponse
    {
        $id = $variant instanceof Variant ? $variant->id : $variant;
        $ip ??= '10.0.0.'.(++$this->ip);

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->from('/produtos/vaso')
            ->post("/avisar-stock/{$id}", $data);
    }

    private function assertSameAnswer(TestResponse $response): void
    {
        $response->assertRedirect('/produtos/vaso');
        $this->assertSame(['type' => 'success', 'message' => $this->sentMessage()], session('inertia.flash_data.toast'));
    }

    public function test_form_only_for_out_of_stock_in_stock_variants(): void
    {
        $product = $this->vaso();
        [$ready, $soldOut] = $product->variants()->orderBy('id')->get()->all();

        $this->get('/produtos/vaso')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.notifyWhenBack', false)
            ->where('product.variants.1.notifyWhenBack', true));

        $this->assertSameAnswer($this->ask($soldOut));
        $this->assertSame(1, StockAlert::query()->count());

        // Com encomenda, feito por encomenda ou por medida: nunca.
        foreach ([['allow_backorder' => true], ['fulfillment_mode' => 'made_to_order'], ['fulfillment_mode' => 'custom']] as $change) {
            $product->update(['allow_backorder' => false, 'fulfillment_mode' => 'in_stock', ...$change]);

            $this->get('/produtos/vaso')->assertInertia(fn (Assert $page) => $page
                ->where('product.variants.1.notifyWhenBack', false));

            $this->assertSameAnswer($this->ask($soldOut, ['email' => 'rui@exemplo.pt']));
        }

        // Em stock, escondida, de um produto arquivado ou que nao existe: a
        // mesma resposta, sem gravar nada.
        $product->update(['allow_backorder' => false, 'fulfillment_mode' => 'in_stock']);
        $this->assertSameAnswer($this->ask($ready, ['email' => 'rui@exemplo.pt']));
        $this->assertSameAnswer($this->ask(999999, ['email' => 'rui@exemplo.pt']));
        $soldOut->update(['active' => false]);
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'rui@exemplo.pt']));
        $soldOut->update(['active' => true]);
        $product->update(['status' => 'archived']);
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'rui@exemplo.pt']));

        $this->assertSame(['ana@exemplo.pt'], StockAlert::query()->pluck('email')->all());

        // Com as compras desligadas, nem o formulario nem a rota.
        $product->update(['status' => 'active']);
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'off');

        $this->get('/produtos/vaso')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.1.notifyWhenBack', false));
        $this->ask($soldOut)->assertNotFound();
    }

    public function test_with_the_automation_off_there_is_no_form_and_nothing_is_stored(): void
    {
        $soldOut = $this->vaso()->variants()->where('stock', 0)->sole();
        app(Automations::class)->disable(BackInStockAutomation::KEY, null);

        $this->get('/produtos/vaso')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.0.notifyWhenBack', false)
            ->where('product.variants.1.notifyWhenBack', false));

        // Quem ainda tinha a pagina aberta: a mesma resposta, sem gravar.
        $this->assertSameAnswer($this->ask($soldOut));
        $this->assertSame(0, StockAlert::query()->count());

        // Um email invalido continua a dar o erro do campo, como ligada.
        $this->ask($soldOut, ['email' => 'nao-e-email'])->assertSessionHasErrors('email');

        app(Automations::class)->enable(BackInStockAutomation::KEY, null);

        $this->get('/produtos/vaso')->assertInertia(fn (Assert $page) => $page
            ->where('product.variants.1.notifyWhenBack', true));
        $this->assertSameAnswer($this->ask($soldOut));
        $this->assertSame(['ana@exemplo.pt'], StockAlert::query()->pluck('email')->all());
    }

    public function test_same_answer_whether_new_or_repeated(): void
    {
        $soldOut = $this->vaso()->variants()->where('stock', 0)->sole();

        $this->assertSameAnswer($this->ask($soldOut, ['email' => ' Ana@Exemplo.PT ']));
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'ana@exemplo.pt']));

        $alert = StockAlert::query()->sole();
        $this->assertSame('ana@exemplo.pt', $alert->email);
        $this->assertSame($soldOut->id, $alert->variant_id);
        $this->assertNull($alert->notified_at);

        // Ja avisado e esgotado outra vez: pedir de novo volta a armar o
        // aviso (um aviso novo, com outra corrida).
        $alert->update(['notified_at' => now()]);
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'ana@exemplo.pt']));

        $again = StockAlert::query()->sole();
        $this->assertNull($again->notified_at);
        $this->assertNotSame($alert->id, $again->id);

        // Na montra noutro idioma, a resposta e a dele.
        $this->withServerVariables(['REMOTE_ADDR' => '10.1.1.1'])
            ->from('/en/produtos/vaso')
            ->post("/en/avisar-stock/{$soldOut->id}", ['email' => 'ana@exemplo.pt'])
            ->assertRedirect('/en/produtos/vaso');
        $this->assertSame(trans('store.stock_alert.sent', [], 'en'), session('inertia.flash_data.toast')['message'] ?? null);

        // Um email que nao e um email: o erro do campo.
        $this->ask($soldOut, ['email' => 'nao-e-email'])->assertSessionHasErrors('email');
        $this->assertSame(1, StockAlert::query()->count());
    }

    public function test_a_suppressed_or_erased_address_is_not_stored(): void
    {
        $soldOut = $this->vaso()->variants()->where('stock', 0)->sole();
        $reasons = [
            'bounce@exemplo.pt' => EmailSuppression::REASON_HARD_BOUNCE,
            'queixa@exemplo.pt' => EmailSuppression::REASON_COMPLAINT,
            'apagada@exemplo.pt' => EmailSuppression::REASON_ERASURE,
            'manual@exemplo.pt' => EmailSuppression::REASON_MANUAL,
        ];

        foreach ($reasons as $email => $reason) {
            app(Suppressions::class)->suppress($email, $reason);
        }

        // A mesma resposta de sempre, sem gravar: nada diz quem esta na lista.
        foreach (array_keys($reasons) as $email) {
            $this->assertSameAnswer($this->ask($soldOut, ['email' => ' '.strtoupper($email).' ']));
        }

        $this->assertSame(0, StockAlert::query()->count());

        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'ana@exemplo.pt']));
        $this->assertSame(['ana@exemplo.pt'], StockAlert::query()->pluck('email')->all());
    }

    public function test_at_most_five_pending_alerts_per_email(): void
    {
        $variants = [];
        for ($i = 1; $i <= 7; $i++) {
            $product = Product::factory()->create(['name' => "Peca {$i}", 'slug' => "peca-{$i}"]);
            $variants[$i] = Variant::factory()->for($product)->isDefault()->create(['stock' => 0, 'color_id' => null]);
        }

        $pending = fn (string $email): int => StockAlert::query()->pending()->where('email', $email)->count();

        for ($i = 1; $i <= 5; $i++) {
            $this->assertSameAnswer($this->ask($variants[$i], ['email' => 'ana@exemplo.pt']));
        }
        $this->assertSame(5, $pending('ana@exemplo.pt'));

        // O sexto (com o email escrito de outra maneira): a mesma resposta,
        // sem gravar. Outro email nao conta para o limite da Ana.
        $this->assertSameAnswer($this->ask($variants[6], ['email' => ' ANA@Exemplo.pt ']));
        $this->assertSame(5, $pending('ana@exemplo.pt'));
        $this->assertSameAnswer($this->ask($variants[6], ['email' => 'bia@exemplo.pt']));
        $this->assertSame(1, $pending('bia@exemplo.pt'));

        // Um aviso servido deixa de contar e abre uma vaga.
        $served = StockAlert::query()->where('email', 'ana@exemplo.pt')->where('variant_id', $variants[1]->id)->sole();
        $served->update(['notified_at' => now()]);
        $this->assertSameAnswer($this->ask($variants[6], ['email' => 'ana@exemplo.pt']));
        $this->assertSame(5, $pending('ana@exemplo.pt'));

        // Voltar a armar um aviso servido conta para o limite: sem vaga, o
        // servido fica como estava.
        $this->assertSameAnswer($this->ask($variants[1], ['email' => 'ana@exemplo.pt']));
        $this->assertSame(5, $pending('ana@exemplo.pt'));
        $this->assertNotNull($served->refresh()->notified_at);

        $this->assertSameAnswer($this->ask($variants[7], ['email' => 'ana@exemplo.pt']));
        $this->assertSame(5, $pending('ana@exemplo.pt'));
        $this->assertSame(7, StockAlert::query()->count());
    }

    public function test_requests_for_the_same_address_are_serialized(): void
    {
        $soldOut = $this->vaso()->variants()->where('stock', 0)->sole();

        // Outro pedido do mesmo endereco esta a meio (o cadeado e pelo hash,
        // do email ja normalizado): este nao espera, nao grava nada e
        // responde o mesmo.
        $lock = Cache::lock('stock-alert:'.hash('sha256', 'ana@exemplo.pt'), 30);
        $this->assertTrue($lock->get());

        $this->assertSameAnswer($this->ask($soldOut, ['email' => ' Ana@Exemplo.PT ']));
        $this->assertSame(0, StockAlert::query()->count());

        // Outro endereco nao espera pelo da Ana.
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'bia@exemplo.pt']));
        $this->assertSame(['bia@exemplo.pt'], StockAlert::query()->pluck('email')->all());

        // Livre o cadeado, grava-se como sempre, e o cadeado nao fica preso.
        $lock->release();
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'ana@exemplo.pt']));
        $this->assertSame(1, StockAlert::query()->where('email', 'ana@exemplo.pt')->count());
        $this->assertTrue(Cache::lock('stock-alert:'.hash('sha256', 'ana@exemplo.pt'), 30)->get());
    }

    public function test_honeypot_and_throttle(): void
    {
        $soldOut = $this->vaso()->variants()->where('stock', 0)->sole();

        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'robo@exemplo.pt', 'website' => 'https://spam.test'], '10.9.9.9'));
        $this->assertSame(0, StockAlert::query()->count());

        // Cinco por minuto por IP (o do robo tambem conta).
        for ($i = 1; $i <= 4; $i++) {
            $this->assertSameAnswer($this->ask($soldOut, ['email' => "pessoa{$i}@exemplo.pt"], '10.9.9.9'));
        }

        $this->ask($soldOut, ['email' => 'sexta@exemplo.pt'], '10.9.9.9')->assertTooManyRequests();
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'sexta@exemplo.pt'], '10.9.9.10'));
        $this->assertSame(5, StockAlert::query()->count());

        $this->travel(61)->seconds();
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'setima@exemplo.pt'], '10.9.9.9'));

        // E 20 por dia por IP: 6 ja foram, mais 14 (a 5 por minuto).
        for ($i = 1; $i <= 14; $i++) {
            if ($i % 5 === 0) {
                $this->travel(61)->seconds();
            }

            $this->assertSameAnswer($this->ask($soldOut, ['email' => "dia{$i}@exemplo.pt"], '10.9.9.9'));
        }

        $this->travel(61)->seconds();
        $this->ask($soldOut, ['email' => 'vigesima-primeira@exemplo.pt'], '10.9.9.9')->assertTooManyRequests();
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'vigesima-primeira@exemplo.pt'], '10.9.9.10'));

        $this->travel(1)->days();
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'outro-dia@exemplo.pt'], '10.9.9.9'));
    }

    public function test_the_throttle_counts_aliases_as_one_inbox(): void
    {
        $soldOut = $this->vaso()->variants()->where('stock', 0)->sole();

        // Dez por dia por caixa de correio, de IPs diferentes (ask() muda de
        // IP a cada pedido): "ana+N@" nao abre uma quota nova.
        for ($i = 1; $i <= 10; $i++) {
            $this->assertSameAnswer($this->ask($soldOut, ['email' => "ana+{$i}@gmail.com"]));
        }

        $this->ask($soldOut, ['email' => 'a.n.a+11@gmail.com'])->assertTooManyRequests();
        $this->assertSameAnswer($this->ask($soldOut, ['email' => 'bia@gmail.com']));
    }

    public function test_privacy_export_and_erase_include_alerts(): void
    {
        $product = $this->vaso();
        $soldOut = $product->variants()->where('stock', 0)->sole();
        $soldOut->update(['size_label' => 'Grande']);

        StockAlert::query()->forceCreate(['variant_id' => $soldOut->id, 'email' => 'ana@exemplo.pt', 'notified_at' => '2026-11-20 10:00:00', 'created_at' => '2026-11-01 09:00:00']);
        $others = StockAlert::query()->create(['variant_id' => $soldOut->id, 'email' => 'bia@exemplo.pt']);

        $export = app(ContactPrivacy::class)->export('Ana@Exemplo.pt');

        $this->assertCount(1, $export['stock_alerts']);
        $this->assertSame('Vaso', $export['stock_alerts'][0]['product']);
        $this->assertSame('Grande', $export['stock_alerts'][0]['variant']);
        $this->assertStringStartsWith('2026-11-01T09:00:00', (string) $export['stock_alerts'][0]['created_at']);
        $this->assertStringStartsWith('2026-11-20T10:00:00', (string) $export['stock_alerts'][0]['notified_at']);

        app(ContactPrivacy::class)->erase('ana@exemplo.pt');

        $this->assertDatabaseMissing('stock_alerts', ['email' => 'ana@exemplo.pt']);
        $this->assertModelExists($others);
    }

    public function test_old_alerts_are_pruned(): void
    {
        $soldOut = $this->vaso()->variants()->where('stock', 0)->sole();
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00'));

        $notifiedOld = StockAlert::query()->create(['variant_id' => $soldOut->id, 'email' => 'a@exemplo.pt', 'notified_at' => now()->subDays(31)]);
        $notifiedRecent = StockAlert::query()->create(['variant_id' => $soldOut->id, 'email' => 'b@exemplo.pt', 'notified_at' => now()->subDays(29)]);
        $pendingOld = StockAlert::query()->forceCreate(['variant_id' => $soldOut->id, 'email' => 'c@exemplo.pt', 'created_at' => now()->subMonths(13)]);
        $pendingRecent = StockAlert::query()->forceCreate(['variant_id' => $soldOut->id, 'email' => 'd@exemplo.pt', 'created_at' => now()->subMonths(11)]);

        Artisan::call('model:prune', ['--model' => [StockAlert::class]]);

        $this->assertModelMissing($notifiedOld);
        $this->assertModelExists($notifiedRecent);
        $this->assertModelMissing($pendingOld);
        $this->assertModelExists($pendingRecent);
    }
}
