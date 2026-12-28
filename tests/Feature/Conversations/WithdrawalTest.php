<?php

namespace Tests\Feature\Conversations;

use App\Mail\ConversationOpenedMail;
use App\Mail\WithdrawalReceivedMail;
use App\Models\Conversation;
use App\Models\Order;
use App\PageBuilder\ReservedSlugs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A livre resolucao em linha (/livre-resolucao): a declaracao abre uma
 * conversa e o cliente recebe a copia por email, com a data e a hora.
 */
class WithdrawalTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        RateLimiter::clear('conversations');
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function declare(array $overrides = [], string $prefix = ''): TestResponse
    {
        return $this->from($prefix.'/livre-resolucao')->post($prefix.'/livre-resolucao', [
            'name' => 'Ana Silva',
            'email' => 'ana@example.com',
            'order_number' => '2026-0042',
            'items' => '',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            'website' => '',
            ...$overrides,
        ]);
    }

    public function test_the_page_opens_in_every_language_even_with_the_store_closed(): void
    {
        config(['access.store_open' => false]);

        foreach (['', '/es', '/en', '/fr'] as $prefix) {
            $this->get($prefix.'/livre-resolucao')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('store/withdrawal'));
        }

        $this->assertTrue(ReservedSlugs::isReserved('livre-resolucao'));
    }

    public function test_a_declaration_opens_a_conversation_and_queues_the_receipt(): void
    {
        $this->declare()
            ->assertRedirect('/livre-resolucao')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('inertia.flash_data.conversation.url', fn (string $url): bool => str_starts_with($url, '/conversa/'));

        $conversation = Conversation::query()->sole();
        $this->assertSame('withdrawal', $conversation->type);
        $this->assertSame('open', $conversation->status);
        $this->assertSame('Livre resolução: 2026-0042', $conversation->subject);
        $this->assertSame(['items' => 'Toda a encomenda', 'order_number' => '2026-0042'], collect($conversation->details)->sortKeys()->all());

        $body = (string) $conversation->messages()->value('body');
        $this->assertStringContainsString('Comunico que desisto', $body);
        $this->assertStringContainsString('2026-0042', $body);
        $this->assertStringContainsString('Toda a encomenda', $body);

        Mail::assertQueued(WithdrawalReceivedMail::class, fn (WithdrawalReceivedMail $mail): bool => $mail->hasTo('ana@example.com'));
        Mail::assertNotQueued(ConversationOpenedMail::class);
    }

    public function test_the_receipt_carries_the_declaration_and_the_lisbon_date_and_time(): void
    {
        // Verao: Lisboa vai uma hora a frente do UTC.
        Carbon::setTestNow('2027-07-10 22:30:05');
        $this->declare(['items' => "Vaso [aqui](evil.test)\n\n# Titulo <b>x</b>"]);

        $mail = new WithdrawalReceivedMail(Conversation::query()->sole(), str_repeat('a', 48));
        $mail->assertSeeInText('Recebida em: 10/07/2027, 23:30:05 (hora de Lisboa)');
        $html = $mail->render();

        $this->assertStringContainsString('10/07/2027, 23:30:05', $html);
        $this->assertStringContainsString('2026-0042', $html);
        $this->assertStringContainsString('Ana Silva', $html);
        $this->assertStringContainsString('ana@example.com', $html);
        // O que o cliente escreve sai tal como esta: nem HTML nem markdown.
        $this->assertStringContainsString('Vaso [aqui](evil.test) # Titulo', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);
        $this->assertStringNotContainsString('href="evil.test"', $html);
    }

    public function test_the_receipt_speaks_the_language_of_the_page(): void
    {
        $this->declare(prefix: '/en')->assertSessionHasNoErrors();

        $conversation = Conversation::query()->sole();
        $this->assertSame('en', $conversation->locale);
        $this->assertSame('The whole order', $conversation->details['items']);
        Mail::assertQueued(WithdrawalReceivedMail::class, fn (WithdrawalReceivedMail $mail): bool => $mail->locale === 'en');
    }

    public function test_the_answer_does_not_tell_whether_the_order_exists_and_the_order_stays_as_it_is(): void
    {
        $order = Order::factory()->create();
        $before = $order->refresh()->getAttributes();

        $this->declare(['order_number' => $order->order_number])->assertRedirect('/livre-resolucao')->assertSessionHasNoErrors();
        $this->declare(['order_number' => '1999-9999'])->assertRedirect('/livre-resolucao')->assertSessionHasNoErrors();

        $this->assertSame(2, Conversation::query()->count());
        $this->assertSame($before, $order->refresh()->getAttributes());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalid(): array
    {
        return [
            'sem nome' => [['name' => ''], 'name'],
            'sem email' => [['email' => ''], 'email'],
            'email sem dominio' => [['email' => 'ana@example'], 'email'],
            'sem encomenda' => [['order_number' => ''], 'order_number'],
            'link nos artigos' => [['items' => 'ver https://evil.test'], 'items'],
            'link no nome' => [['name' => 'www.evil.test'], 'name'],
            'campo escondido preenchido' => [['website' => 'x'], 'started'],
            'carimbo forjado' => [['started' => 'x'], 'started'],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('invalid')]
    public function test_an_unsent_declaration_always_says_so(array $overrides, string $field): void
    {
        $this->declare($overrides)
            ->assertSessionHasErrors($field)
            ->assertSessionMissing('inertia.flash_data.conversation');

        $this->assertSame(0, Conversation::query()->count());
        Mail::assertNothingQueued();
    }

    public function test_a_page_open_for_hours_asks_to_send_again(): void
    {
        $this->declare(['started' => Crypt::encryptString((string) now()->subHours(3)->timestamp)])
            ->assertSessionHasErrors(['started' => trans('store.conversation.expired')]);
    }
}
