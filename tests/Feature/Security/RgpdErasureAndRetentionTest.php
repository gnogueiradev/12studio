<?php

namespace Tests\Feature\Security;

use App\Marketing\ContactPrivacy;
use App\Models\Address;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\NotifySubscription;
use App\Models\Order;
use App\Models\OrderDraft;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\PromoCode;
use App\Models\RepeatOffer;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10 (RGPD): apagar a conta a pedido leva
 * tambem as conversas sem encomenda (com os ficheiros), os rascunhos de
 * encomenda e os pedidos de nova password; a exportacao do art. 15.º traz
 * moradas, NIF, conversas e avaliacoes; e os rascunhos, as ofertas e a lista
 * da pagina "em breve" tem prazo.
 */
class RgpdErasureAndRetentionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Storage::fake('local');
    }

    /** @param array<int, UploadedFile> $files */
    private function conversation(string $email, array $files = []): Conversation
    {
        [$conversation] = app(ConversationService::class)->open([
            'type' => 'contact',
            'name' => 'Ana Lopes',
            'email' => $email,
            'phone' => '912345678',
            'message' => 'A minha morada e Rua X 12, o meu NIF 123456789',
            'locale' => 'pt',
        ], $files);

        return $conversation;
    }

    public function test_erasing_an_account_removes_conversations_drafts_and_reset_tokens(): void
    {
        $customer = User::factory()->create(['name' => 'Ana Lopes', 'email' => 'ana@exemplo.pt']);
        $owner = User::factory()->owner()->create();

        $loose = $this->conversation('Ana@Exemplo.pt ', [UploadedFile::fake()->createWithContent('peca.pdf', "%PDF-1.4\n%%EOF\n")]);
        $attachment = ConversationAttachment::query()->where('conversation_id', $loose->id)->firstOrFail();
        Storage::disk('local')->assertExists($attachment->path);

        // A conversa que deu encomenda fica, como a encomenda.
        $order = Order::factory()->create(['email' => 'ana@exemplo.pt']);
        $linked = $this->conversation('ana@exemplo.pt');
        $linked->forceFill(['order_id' => $order->id])->save();

        // De outra pessoa: fica.
        $other = $this->conversation('bia@exemplo.pt');

        $draft = OrderDraft::query()->create([
            'created_by_user_id' => $owner->id,
            'customer_name' => 'Ana Lopes',
            'total_cents' => 1000,
            'payload' => ['email' => 'ANA@exemplo.pt', 'phone' => '912345678', 'nif' => '123456789', 'line1' => 'Rua X 12'],
        ]);
        $otherDraft = OrderDraft::query()->create([
            'created_by_user_id' => $owner->id,
            'customer_name' => 'Bia',
            'total_cents' => 1000,
            'payload' => ['email' => 'bia@exemplo.pt'],
        ]);

        DB::table('password_reset_tokens')->insert(['email' => 'ana@exemplo.pt', 'token' => 'x', 'created_at' => now()]);

        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.clientes.erase', $customer))
            ->assertRedirect();

        $this->assertDatabaseMissing('users', ['id' => $customer->id]);
        $this->assertDatabaseMissing('conversations', ['id' => $loose->id]);
        $this->assertDatabaseMissing('conversation_messages', ['conversation_id' => $loose->id]);
        $this->assertDatabaseMissing('conversation_attachments', ['conversation_id' => $loose->id]);
        Storage::disk('local')->assertMissing($attachment->path);
        Storage::disk('local')->assertMissing("conversations/{$loose->id}");

        $this->assertDatabaseHas('conversations', ['id' => $linked->id]);
        $this->assertDatabaseHas('conversations', ['id' => $other->id]);

        $this->assertDatabaseMissing('order_drafts', ['id' => $draft->id]);
        $this->assertDatabaseHas('order_drafts', ['id' => $otherDraft->id]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'ana@exemplo.pt']);
    }

    public function test_export_has_addresses_nif_order_details_conversations_and_reviews(): void
    {
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt', 'nif' => '123456789', 'phone' => '912345678']);
        Address::factory()->create(['user_id' => $customer->id, 'line1' => 'Rua X 12', 'city' => 'Porto']);

        $product = Product::factory()->create(['name' => 'Vaso']);
        $order = Order::factory()->create([
            'email' => 'ana@exemplo.pt',
            'nif' => '123456789',
            'shipping_address' => ['line1' => 'Rua X 12', 'city' => 'Porto'],
        ]);
        OrderItem::factory()->create(['order_id' => $order->id, 'product_name' => 'Vaso']);
        ProductReview::query()->create([
            'order_id' => $order->id, 'product_id' => $product->id, 'rating' => 5, 'comment' => 'Gostei muito.', 'status' => 'approved',
        ]);

        $conversation = $this->conversation('ana@exemplo.pt', [UploadedFile::fake()->createWithContent('peca.pdf', "%PDF-1.4\n%%EOF\n")]);
        $conversation->messages()->create(['author' => 'staff', 'body' => 'Nota interna da equipa.', 'internal' => true]);

        $export = app(ContactPrivacy::class)->export('ana@exemplo.pt');

        $this->assertSame('123456789', $export['account']['nif']);
        $this->assertSame('Rua X 12', $export['addresses'][0]['line1']);
        $this->assertSame('123456789', $export['orders'][0]['nif']);
        $this->assertSame('Porto', $export['orders'][0]['shipping_address']['city']);
        $this->assertSame('Vaso', $export['orders'][0]['items'][0]['product']);

        $this->assertCount(1, $export['conversations']);
        $this->assertSame('912345678', $export['conversations'][0]['phone']);
        $this->assertCount(1, $export['conversations'][0]['messages']);
        $this->assertSame(['peca.pdf'], $export['conversations'][0]['messages'][0]['attachments']);
        $this->assertStringNotContainsString('Nota interna', (string) json_encode($export));

        $this->assertSame('Gostei muito.', $export['reviews'][0]['comment']);
        $this->assertSame('Vaso', $export['reviews'][0]['product']);
    }

    public function test_old_drafts_offers_and_waitlist_entries_are_pruned(): void
    {
        $owner = User::factory()->owner()->create();

        $oldDraft = OrderDraft::query()->create(['created_by_user_id' => $owner->id, 'total_cents' => 0, 'payload' => []]);
        $newDraft = OrderDraft::query()->create(['created_by_user_id' => $owner->id, 'total_cents' => 0, 'payload' => []]);
        OrderDraft::query()->whereKey($oldDraft->id)->toBase()->update(['updated_at' => now()->subMonths(13)]);
        OrderDraft::query()->whereKey($newDraft->id)->toBase()->update(['updated_at' => now()->subMonths(11)]);

        $offer = fn (int $months): RepeatOffer => RepeatOffer::query()->create([
            'order_id' => Order::factory()->create()->id,
            'promo_code_id' => PromoCode::factory()->create()->id,
            'email' => 'ana@exemplo.pt',
            'sent_at' => now()->subMonths($months),
        ]);
        $oldOffer = $offer(25);
        $newOffer = $offer(23);

        $invited = NotifySubscription::query()->create(['email' => 'convidada@exemplo.pt']);
        $invited->forceFill(['invited_at' => now()->subDays(31)])->save();
        $recentlyInvited = NotifySubscription::query()->create(['email' => 'recente@exemplo.pt']);
        $recentlyInvited->forceFill(['invited_at' => now()->subDays(5)])->save();
        $forgotten = NotifySubscription::query()->create(['email' => 'antiga@exemplo.pt']);
        NotifySubscription::query()->whereKey($forgotten->id)->toBase()->update(['created_at' => now()->subMonths(13)]);
        $waiting = NotifySubscription::query()->create(['email' => 'espera@exemplo.pt']);

        $this->artisan('model:prune', ['--model' => [OrderDraft::class, RepeatOffer::class, NotifySubscription::class]])->assertSuccessful();

        $this->assertNull(OrderDraft::query()->find($oldDraft->id));
        $this->assertNotNull(OrderDraft::query()->find($newDraft->id));
        $this->assertNull(RepeatOffer::query()->find($oldOffer->id));
        $this->assertNotNull(RepeatOffer::query()->find($newOffer->id));
        $this->assertNull(NotifySubscription::query()->find($invited->id));
        $this->assertNull(NotifySubscription::query()->find($forgotten->id));
        $this->assertNotNull(NotifySubscription::query()->find($recentlyInvited->id));
        $this->assertNotNull(NotifySubscription::query()->find($waiting->id));
    }

    public function test_the_nightly_prune_includes_the_new_models(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'model:prune'));

        $this->assertNotNull($event);

        foreach (['OrderDraft', 'RepeatOffer', 'NotifySubscription', 'Conversation', 'ConversationAttachment'] as $model) {
            $this->assertStringContainsString($model, (string) $event->command);
        }
    }
}
