<?php

namespace Tests\Feature\Mcp;

use App\Mcp\McpFormat;
use App\Mcp\Presenters\OrderPresenter;
use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\OrderGetTool;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10: o order_get mandava para a Anthropic a
 * nota interna, as notas do historico e o motivo do ajuste tal como estavam,
 * com os emails e telefones que a equipa la copiou. Agora passam pelo mesmo
 * McpFormat::redact das notas dos contactos, e a nota interna de uma
 * encomenda da Etsy nao sai.
 */
class OrderNotesRedactionTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_get_redacts_internal_history_and_adjustment_notes(): void
    {
        $order = Order::factory()->create([
            'admin_note' => 'Ligar para 912 345 678 ou escrever para ana.lopes@gmail.com; NIF 123456789; Rua X 12, 4000-123 Porto',
            'adjustment_reason' => 'Desconto combinado com ana.lopes@gmail.com',
        ]);
        $order->statusHistories()->create(['from_status' => null, 'to_status' => 'pending', 'note' => 'Cliente pediu: ligar 912345678']);

        StudioServer::actingAs(User::factory()->admin()->create())
            ->tool(OrderGetTool::class, ['id' => $order->id])
            ->assertOk()
            ->assertSee('[email]')
            ->assertSee('[telefone]')
            ->assertSee('[codigo postal]')
            ->assertSee('Cliente pediu: ligar [telefone]')
            ->assertSee('Desconto combinado com [email]')
            ->assertDontSee('ana.lopes@gmail.com')
            ->assertDontSee('912 345 678')
            ->assertDontSee('912345678')
            ->assertDontSee('123456789')
            ->assertDontSee('4000-123');
    }

    public function test_an_etsy_order_never_sends_the_internal_note(): void
    {
        $order = Order::factory()->create([
            'sales_channel' => 'etsy',
            'admin_note' => 'O comprador escreveu: entregar na Rua X 12 ao Joao',
        ]);

        $detail = OrderPresenter::detail($order->refresh()->load(['items', 'statusHistories', 'tags', 'etsyReceipt']));

        $this->assertNull($detail['internal_note']);
        $this->assertStringNotContainsString('Rua X 12', (string) json_encode($detail));
    }

    public function test_redact_keeps_the_rest_of_the_text(): void
    {
        $this->assertSame(
            'Enviar para [email] ou ligar [telefone] (Porto, [codigo postal]). Pediu 2 pecas.',
            McpFormat::redact('Enviar para ana@exemplo.pt ou ligar +351 912/345/678 (Porto, 4000-123). Pediu 2 pecas.'),
        );
        $this->assertNull(McpFormat::redact(null));
    }
}
