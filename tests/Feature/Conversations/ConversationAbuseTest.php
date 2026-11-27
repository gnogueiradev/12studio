<?php

namespace Tests\Feature\Conversations;

use App\Alerts\AlertChannel;
use App\Jobs\SendDiscordAlert;
use App\Mail\ConversationOpenedMail;
use App\Models\Conversation;
use App\Models\Product;
use App\Models\Variant;
use App\Rules\ConversationFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Segunda ronda da revisao de seguranca de 2026-11-27: as conversas sao
 * portas publicas. Uma conversa aberta dava um token; com ele, 10 respostas
 * por minuto com 20 MB de anexos cada, sem limite por IP nem por conversa, e
 * um alerta do Discord por resposta. O disco da BD enchia e a loja parava.
 */
class ConversationAbuseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        Storage::fake('local');
    }

    private function openConversation(string $email): string
    {
        $this->from('/contacto')->post('/conversas', [
            'type' => 'contact',
            'name' => 'Ana Silva',
            'email' => $email,
            'message' => 'Olá! Fazem vasos maiores?',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            'website' => '',
        ])->assertRedirect();

        return (string) session('inertia.flash_data.conversation.url');
    }

    private function pdf(int $kilobytes = 2): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('desenho.pdf', '%PDF-1.4'.str_repeat('a', $kilobytes * 1024));
    }

    public function test_replies_are_limited_per_ip_across_conversations(): void
    {
        $first = $this->openConversation('ana@example.com');
        $second = $this->openConversation('rui@example.com');

        for ($i = 0; $i < 10; $i++) {
            $this->post(($i % 2 ? $second : $first).'/responder', ['message' => "Mensagem {$i}"])->assertRedirect();
        }

        $this->post($first.'/responder', ['message' => 'Mais uma'])->assertTooManyRequests();
    }

    public function test_a_conversation_stops_taking_files_past_its_quota(): void
    {
        $url = $this->openConversation('ana@example.com');
        $conversation = Conversation::query()->sole();
        $conversation->messages()->firstOrFail()->attachments()->create([
            'conversation_id' => $conversation->id,
            'path' => 'conversations/x/antigo.pdf',
            'original_name' => 'antigo.pdf',
            'mime' => 'application/pdf',
            'size' => ConversationFile::MAX_CONVERSATION_KB * 1024 - 1024,
        ]);

        $this->from($url)->post($url.'/responder', ['message' => 'Mais um desenho', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('files');

        // Sem ficheiros a conversa continua.
        $this->from($url)->post($url.'/responder', ['message' => 'So texto'])->assertSessionHasNoErrors();
    }

    public function test_customer_uploads_stop_for_the_day_past_the_shop_quota(): void
    {
        $other = $this->openConversation('rui@example.com');
        $conversation = Conversation::query()->sole();
        $conversation->messages()->firstOrFail()->attachments()->create([
            'conversation_id' => $conversation->id,
            'path' => 'conversations/x/grande.pdf',
            'original_name' => 'grande.pdf',
            'mime' => 'application/pdf',
            'size' => ConversationFile::MAX_DAILY_KB * 1024,
        ]);

        $url = $this->openConversation('ana@example.com');

        $this->from($url)->post($url.'/responder', ['message' => 'Um desenho', 'files' => [$this->pdf()]])
            ->assertSessionHasErrors('files');
        $this->assertNotSame('', $other);
    }

    public function test_replies_alert_discord_once_every_ten_minutes_per_conversation(): void
    {
        config(['alerts.webhooks.'.AlertChannel::CONVERSATIONS => 'https://discord.test/conversas']);
        Queue::fake([SendDiscordAlert::class]);
        $url = $this->openConversation('ana@example.com');

        $this->post($url.'/responder', ['message' => 'Primeira'])->assertRedirect();
        $this->post($url.'/responder', ['message' => 'Segunda'])->assertRedirect();
        $this->post($url.'/responder', ['message' => 'Terceira'])->assertRedirect();

        // Um alerta da abertura e um das respostas.
        Queue::assertPushed(SendDiscordAlert::class, 2);

        $this->travel(11)->minutes();
        $this->post($url.'/responder', ['message' => 'Mais tarde'])->assertRedirect();

        Queue::assertPushed(SendDiscordAlert::class, 3);
    }

    public function test_the_email_to_the_typed_address_does_not_repeat_the_typed_name(): void
    {
        // O nome (ate 120 caracteres, escrito por quem abre) ia no "Ola, ..."
        // de um email da loja para um endereco qualquer: um link em texto
        // simples, os leitores de email ligam-no sozinhos.
        $this->from('/contacto')->post('/conversas', [
            'type' => 'contact',
            'name' => 'Ganhaste um premio em evil.example',
            'email' => 'vitima@example.com',
            'message' => 'Olá! Fazem vasos maiores?',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            'website' => '',
        ])->assertRedirect();

        Mail::assertQueued(ConversationOpenedMail::class, function (ConversationOpenedMail $mail): bool {
            $this->assertStringNotContainsString('evil.example', $mail->render());

            return true;
        });
    }

    public function test_a_product_not_in_the_store_cannot_be_asked_about(): void
    {
        // Reverificacao de 2026-11-28: o product_id da conversa aceitava
        // qualquer produto (rascunhos, arquivados, apagados), e a pagina da
        // conversa mostrava-lhe o nome, o endereco e a fotografia — os
        // produtos por lancar viam-se percorrendo os ids.
        $draft = Product::factory()->create(['name' => 'Segredo de Natal', 'slug' => 'segredo-de-natal', 'status' => 'draft']);
        Variant::factory()->for($draft)->create();
        $archived = Product::factory()->archived()->create();
        $deleted = Product::factory()->create();
        Variant::factory()->for($deleted)->create();
        $deleted->delete();

        foreach ([$draft, $archived, $deleted] as $product) {
            $this->from('/contacto')->post('/conversas', [
                'type' => 'interest',
                'product_id' => $product->id,
                'name' => 'Ana',
                'email' => 'ana@example.com',
                'message' => 'Quero saber mais.',
                'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
                'website' => '',
            ])->assertSessionHasErrors('product_id');
        }

        $this->assertSame(0, Conversation::query()->count());
    }

    public function test_the_customer_page_stops_showing_a_product_taken_out_of_the_store(): void
    {
        $product = Product::factory()->create(['name' => 'Vaso Onda', 'slug' => 'vaso-onda-teste']);
        Variant::factory()->for($product)->create();
        $this->from('/contacto')->post('/conversas', [
            'type' => 'interest',
            'product_id' => $product->id,
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'message' => 'Quero saber mais.',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            'website' => '',
        ])->assertSessionHasNoErrors();
        $url = (string) session('inertia.flash_data.conversation.url');

        $product->update(['status' => 'draft']);

        $this->get($url)->assertOk()->assertDontSee('vaso-onda-teste');
    }

    public function test_opening_and_resending_count_per_inbox_not_per_alias(): void
    {
        // "ana+1@", "ana+2@" e "a.n.a@gmail.com" chegam a mesma caixa: cada
        // um tinha a sua quota diaria de emails da loja.
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->from('/contacto')->post('/conversas', [
                    'type' => 'contact',
                    'name' => 'Ana',
                    'email' => "ana+{$i}@gmail.com",
                    'message' => 'Olá! Fazem vasos maiores?',
                    'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
                    'website' => '',
                ])->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.99'])
            ->from('/contacto')->post('/conversas', [
                'type' => 'contact',
                'name' => 'Ana',
                'email' => 'a.n.a@gmail.com',
                'message' => 'Olá! Fazem vasos maiores?',
                'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
                'website' => '',
            ])->assertTooManyRequests();
    }
}
