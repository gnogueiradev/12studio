<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Support\ConfirmationTokens;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * As confirmacoes das escritas em dois passos: valem uma vez, so para a
 * mesma impressao, e gastar uma e serializado (dois pedidos ao mesmo tempo
 * nunca passam os dois).
 */
class ConfirmationTokensTest extends TestCase
{
    private function tokens(): ConfirmationTokens
    {
        return app(ConfirmationTokens::class);
    }

    public function test_a_token_is_single_use_and_bound_to_its_fingerprint(): void
    {
        $token = $this->tokens()->issue('teste', 'impressao');

        $this->assertTrue($this->tokens()->consume('teste', $token, 'impressao'));
        $this->assertFalse($this->tokens()->consume('teste', $token, 'impressao'));

        // Outra impressao: recusa, e o token gasta-se na mesma.
        $token = $this->tokens()->issue('teste', 'impressao');
        $this->assertFalse($this->tokens()->consume('teste', $token, 'outra'));
        $this->assertFalse($this->tokens()->consume('teste', $token, 'impressao'));

        // Outro proposito: recusa.
        $token = $this->tokens()->issue('teste', 'impressao');
        $this->assertFalse($this->tokens()->consume('outro', $token, 'impressao'));
    }

    public function test_a_token_being_consumed_elsewhere_is_refused(): void
    {
        $token = $this->tokens()->issue('teste', 'impressao');

        // Outro pedido esta a gastar este token: este nao espera para sempre
        // e recusa, sem tocar no token.
        $lock = Cache::lock(ConfirmationTokens::lockName('teste', $token), 5);
        $this->assertTrue($lock->get());

        $this->assertFalse($this->tokens()->consume('teste', $token, 'impressao'));

        $lock->release();
        $this->assertTrue($this->tokens()->consume('teste', $token, 'impressao'));
    }
}
