<?php

namespace App\Email\Tracking;

use App\Models\Cart;
use App\Models\EmailLink;
use Carbon\CarbonImmutable;

/**
 * Regista um clique num link de email: conta-o e, se o browser ja tem um
 * carrinho, lembra la de que link veio (a atribuicao da receita).
 */
final class Clicks
{
    public function record(EmailLink $link, ?Cart $cart, CarbonImmutable $now): void
    {
        // Atomico (`clicks = clicks + 1`): dois cliques seguidos nao perdem a conta.
        $link->increment('clicks');

        EmailLink::query()->whereKey($link->getKey())->whereNull('first_clicked_at')
            ->update(['first_clicked_at' => $now]);

        // Nunca para tras: um pedido mais antigo, que acabe depois, nao
        // desfaz o `last_clicked_at` de um mais recente.
        EmailLink::query()->whereKey($link->getKey())
            ->where(fn ($query) => $query->whereNull('last_clicked_at')->orWhere('last_clicked_at', '<', $now))
            ->update(['last_clicked_at' => $now]);

        if ($cart === null) {
            return;
        }

        // Escrita direta na tabela (o `update` do Eloquent poe o `updated_at`): o `updated_at` nao mexe, para o clique
        // nao esticar a vida do carrinho (nem o fazer passar por "ativo").
        Cart::query()->whereKey($cart->getKey())->toBase()->update([
            'attribution' => json_encode([
                'link_id' => $link->getKey(),
                'clicked_at' => $now->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
