<?php

namespace Tests\Feature\Security;

use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 2.a ronda de seguranca de 2026-12-10: as rotas assinadas resolviam o
 * modelo antes de verificar a assinatura. Sem assinatura, um id que nao
 * existe dava 404 e um que existe dava 403 — meia duzia de pedidos contavam
 * os clientes, as encomendas e os inscritos da newsletter.
 */
class SignedLinkEnumerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_unsigned_links_answer_the_same_for_existing_and_missing_ids(): void
    {
        $user = User::factory()->create();
        $order = Order::factory()->create();
        $subscription = NewsletterSubscription::factory()->create();

        $paths = [
            ['/ofertas/sair/'.$user->id, '/ofertas/sair/999999'],
            ['/avaliar-compra/'.$order->id, '/avaliar-compra/999999'],
            ['/newsletter/sair/'.$subscription->id, '/newsletter/sair/999999'],
            ['/email/preferencias/'.$subscription->id, '/email/preferencias/999999'],
        ];

        foreach ($paths as [$existing, $missing]) {
            $forExisting = $this->get($existing)->getStatusCode();
            $forMissing = $this->get($missing)->getStatusCode();

            $this->assertSame($forMissing, $forExisting, "{$existing} responde diferente de {$missing}.");
            $this->assertSame(403, $forExisting, "{$existing} sem assinatura devia ser recusado.");
        }
    }
}
