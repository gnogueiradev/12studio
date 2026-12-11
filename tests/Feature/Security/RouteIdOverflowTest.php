<?php

namespace Tests\Feature\Security;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2.a ronda de seguranca de 2026-12-10: o `whereNumber` aceitava qualquer
 * numero de digitos, e um id maior que PHP_INT_MAX chegava a um parametro
 * `int` do controlador como string — um 500 (e um alerta no Discord) a
 * pedido de qualquer visitante. Os ids das rotas ficam em 18 digitos.
 */
class RouteIdOverflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_huge_id_is_a_not_found_and_not_a_server_error(): void
    {
        $huge = '99999999999999999999999999';

        $this->post('/avisar-stock/'.$huge, ['email' => 'alguem@exemplo.pt'])->assertNotFound();
        $this->get('/ofertas/sair/'.$huge)->assertNotFound();
        $this->get('/avaliar-compra/'.$huge)->assertNotFound();
    }
}
