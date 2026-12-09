<?php

namespace Tests\Feature\Conversations;

use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\Order;
use App\Models\OrderDraft;
use App\Models\User;
use App\Services\ConversationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ConversationQuoteFilesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_approved_files_follow_a_conversation_draft_into_production(): void
    {
        Mail::fake();
        Storage::fake('local');
        config(['stripe.enabled' => false]);
        $admin = User::factory()->admin()->create();
        $conversation = $this->conversation('Rita');
        $file = $this->file($conversation, 'modelo.stl');
        $internal = $this->file($conversation, 'oficina.stl', internal: true);
        $unselected = $this->file($conversation, 'antigo.stl');
        $unrelated = $this->file($this->conversation('João'), 'terceiro.stl');

        $this->actingAs($admin)->post(route('admin.conversas.rascunho', $conversation))->assertRedirect();
        $draft = OrderDraft::query()->sole();
        $draftUrl = route('admin.encomendas.rascunhos.edit', $draft);
        $this->post(route('admin.conversas.rascunho', $conversation))->assertRedirect($draftUrl);
        $this->assertDatabaseCount('order_drafts', 1);
        $this->get($draftUrl)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('draft.payload.customer_name', 'Rita')
            ->where('draft.payload.items.0.qty', 2)
            ->where('draft.payload.items.0.unit_price', '')
            ->has('draft.conversation.files', 2)
            ->where('draft.conversation.files.0.name', 'modelo.stl'));
        $this->assertStringContainsString('Medidas: 120 mm', $draft->payload['admin_note']);
        $this->assertStringContainsString('Com dois encaixes', $draft->payload['admin_note']);

        $payload = $draft->payload;
        $payload['items'][0]['unit_price'] = '12.50';
        $payload['payment_status'] = 'paid';
        $this->put(route('admin.encomendas.rascunhos.update', $draft), $payload)->assertSessionHasNoErrors();

        $issue = route('admin.encomendas.rascunhos.orcamento.emitir', $draft);
        foreach ([$internal, $unrelated] as $privateFile) {
            $this->post($issue, ['days' => 14, 'attachments' => [$privateFile->id]])->assertSessionHasErrors('attachments');
        }
        $this->post($issue, ['days' => 14, 'attachments' => [$file->id]])->assertSessionHasNoErrors();
        $url = (string) $this->get($draftUrl)->inertiaProps('draft.quote.url');
        $this->app['auth']->guard()->logout();

        $response = $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
            ->has('files', 1)->where('files.0.name', 'modelo.stl'));
        $download = (string) $response->inertiaProps('files.0.url');
        $this->get($download)->assertDownload('modelo.stl');
        $this->get((string) parse_url($download, PHP_URL_PATH))->assertForbidden();
        $this->post($url)->assertRedirect();

        $this->actingAs($admin)->post(route('admin.encomendas.store'), [...$payload, 'draft_id' => $draft->id])
            ->assertSessionHasNoErrors();
        $order = Order::query()->sole();
        $this->assertSame($order->id, $conversation->refresh()->order_id);
        $this->assertNull($conversation->order_draft_id);
        $this->get(route('admin.conversas.show', $conversation))->assertInertia(fn (Assert $page) => $page->where('conversation.orderId', $order->id));

        $this->actingAs(User::factory()->production()->create());
        $this->get(route('admin.producao'))->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('items.0.approvedFiles.0.name', 'modelo.stl'));
        $this->get(route('admin.producao.ficheiro', [$order, $file->id]))->assertDownload('modelo.stl');
        $this->get(route('admin.producao.ficheiro', [$order, $unselected->id]))->assertNotFound();
        $this->get(route('admin.conversas.anexo', $file))->assertForbidden();

        $conversation->update(['closed_at' => now()->subYears(3), 'last_message_at' => now()->subYears(3), 'status' => 'closed']);
        $this->assertFalse($file->prunable()->whereKey($file->id)->exists());
        $this->assertFalse($conversation->prunable()->whereKey($conversation->id)->exists());
        $order->update(['status' => 'delivered', 'delivered_at' => now()]);
        $this->assertTrue($file->prunable()->whereKey($file->id)->exists());

        // Fora do quadro, a producao ja nao leva o ficheiro (o admin leva).
        $this->get(route('admin.producao.ficheiro', [$order, $file->id]))->assertNotFound();
        $this->actingAs($admin)->get(route('admin.producao.ficheiro', [$order, $file->id]))->assertDownload('modelo.stl');
    }

    private function conversation(string $name): Conversation
    {
        [$conversation] = app(ConversationService::class)->open([
            'type' => 'quote', 'name' => $name, 'email' => 'cliente@example.test', 'locale' => 'pt',
            'message' => 'Com dois encaixes', 'details' => ['dimensions' => '120 mm', 'quantity' => 2],
        ]);

        return $conversation;
    }

    private function file(Conversation $conversation, string $name, bool $internal = false): ConversationAttachment
    {
        $message = $internal ? $conversation->messages()->create([
            'author' => 'staff', 'internal' => true, 'body' => 'Nota interna',
        ]) : $conversation->messages()->firstOrFail();
        $path = "conversations/{$conversation->id}/{$name}";
        Storage::disk('local')->put($path, 'solid teste');

        return $conversation->attachments()->create([
            'conversation_message_id' => $message->id, 'path' => $path, 'size' => 11, 'original_name' => $name,
        ]);
    }
}
