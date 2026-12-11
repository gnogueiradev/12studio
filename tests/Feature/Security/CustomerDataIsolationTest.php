<?php

namespace Tests\Feature\Security;

use App\Models\Address;
use App\Models\Order;
use App\Models\User;
use App\Services\ConversationService;
use App\Services\SettingService;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Stripe\FakesStripe;
use Tests\TestCase;

/**
 * Os dados de uma cliente nunca chegam a outra pessoa pela montra.
 *
 * Os dados da vitima levam marcas (CANARIO-*); cada resposta que um visitante
 * ou outra cliente consegue pedir — paginas, JSON do Inertia, erros — e
 * procurada por elas. Uma rota nova que devolva dados de mais, ou um
 * identificador trocado no URL que passe, falha aqui (revisao de seguranca de
 * 2026-12-10, no lugar do pen testing de caixa preta).
 */
class CustomerDataIsolationTest extends TestCase
{
    use FakesStripe;
    use RefreshDatabase;

    private const CANARIES = ['CANARIO-NOME', 'CANARIO-MORADA', '919000731', 'vitima@exemplo.test', 'CANARIO-CONVERSA', '123456789'];

    private User $victim;

    /** @var list<Order> */
    private array $orders = [];

    private string $conversationToken;

    private int $attachmentId;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->fakeStripe();
        app(SettingService::class)->set(StoreSettings::KEY_SHOP, 'on');
        Mail::fake();
        Storage::fake('local');

        $this->victim = User::factory()->create(['name' => 'Maria CANARIO-NOME', 'email' => 'vitima@exemplo.test']);
        Address::factory()->create(['user_id' => $this->victim->id, 'name' => 'Maria CANARIO-NOME', 'line1' => 'Rua CANARIO-MORADA 7']);

        $address = ['name' => 'Maria CANARIO-NOME', 'line1' => 'Rua CANARIO-MORADA 7', 'postal_code' => '1000-001', 'city' => 'Lisboa', 'country' => 'PT'];
        foreach (['2026-0101', '2026-0102'] as $number) {
            $this->orders[] = Order::factory()->paid()->create([
                'order_number' => $number, 'user_id' => $this->victim->id, 'customer_name' => 'Maria CANARIO-NOME',
                'email' => 'vitima@exemplo.test', 'phone' => '919000731', 'nif' => '123456789',
                'shipping_address' => $address, 'billing_address' => $address,
            ]);
        }

        [$conversation, $this->conversationToken] = app(ConversationService::class)->open([
            'type' => 'contact', 'name' => 'Maria CANARIO-NOME', 'email' => 'vitima@exemplo.test',
            'phone' => '919000731', 'locale' => 'pt', 'message' => 'CANARIO-CONVERSA privada',
        ], [UploadedFile::fake()->createWithContent('nota.txt', 'CANARIO-CONVERSA anexo')]);

        $this->attachmentId = (int) $conversation->messages()->first()?->attachments()->first()?->id;
        $this->assertGreaterThan(0, $this->attachmentId, 'O anexo da vitima devia existir.');
    }

    public function test_another_customer_reaches_none_of_the_victims_data(): void
    {
        $attacker = User::factory()->create(['email' => 'atacante@exemplo.test']);
        [$attackerConversation, $attackerToken] = app(ConversationService::class)->open([
            'type' => 'contact', 'name' => 'Atacante', 'email' => 'atacante@exemplo.test', 'locale' => 'pt', 'message' => 'ola',
        ]);
        $this->actingAs($attacker, 'customer');
        Auth::shouldUse('web');

        $this->assertClean($this->get('/conta'));
        foreach ($this->orders as $order) {
            $this->assertClean($this->get('/conta/encomendas/'.$order->order_number), 404);
            $this->assertClean($this->get('/conta/encomendas/'.$order->id), 404);
            $this->assertClean($this->post('/conta/encomendas/'.$order->order_number.'/comprar-outra-vez'), 404);
        }

        // O anexo da vitima pelo link da conversa do atacante.
        $this->assertClean($this->get("/conversa/{$attackerToken}/anexos/{$this->attachmentId}"), 404);
        $this->assertClean($this->get("/conversa/{$attackerToken}"));

        // Mudar o email da conta para o da vitima nao passa por aqui.
        $this->patch('/conta/dados', ['email' => 'vitima@exemplo.test', 'name' => 'Atacante']);
        $this->assertSame('atacante@exemplo.test', $attacker->refresh()->email);
        $this->assertNotNull($attackerConversation->id);
    }

    public function test_a_visitor_reaches_none_of_the_victims_data(): void
    {
        $guessedToken = str_repeat('a', 48);

        foreach ([
            '/', '/produtos', '/conta', '/carrinho', '/finalizar', '/conversa',
            "/conversa/{$guessedToken}", "/conversa/{$guessedToken}/anexos/{$this->attachmentId}",
            '/compra/'.str_repeat('b', 64), '/pagar/'.str_repeat('c', 64),
            '/conta/encomendas/'.$this->orders[0]->order_number,
            '/sitemap.xml', '/xpto-que-nao-existe',
        ] as $uri) {
            $response = $this->get($uri);
            $this->assertClean($response);
            $this->assertNotSame(500, $response->getStatusCode(), "{$uri} deu 500.");
        }

        // O Inertia por XHR (o JSON da pagina sem HTML a volta).
        $this->assertClean($this->get('/conta', ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest']));
    }

    public function test_the_victims_own_link_still_works(): void
    {
        // O controlo: sem isto, um teste que nunca encontra as marcas podia
        // estar so a pedir paginas vazias.
        $this->get("/conversa/{$this->conversationToken}")->assertOk()->assertSee('CANARIO-CONVERSA privada', false);
    }

    private function assertClean(TestResponse $response, ?int $status = null): void
    {
        if ($status !== null) {
            $response->assertStatus($status);
        }

        $body = (string) $response->getContent();
        foreach (self::CANARIES as $canary) {
            $this->assertStringNotContainsString($canary, $body, 'Dados da vitima numa resposta que nao era dela.');
        }
    }
}
