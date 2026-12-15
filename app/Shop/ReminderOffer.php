<?php

namespace App\Shop;

use App\Models\Cart;
use App\Models\User;

/**
 * O que o 1.o passo do /finalizar mostra sobre a caixa de novidades, ofertas
 * e lembretes: se a oferece e se vem marcada. Nada aqui grava.
 *
 * A caixa aparece sempre que ha carrinho, a visitantes e a clientes com
 * sessao, mesmo a quem ja esta inscrito ou recusou ofertas: e uma escolha
 * nova, e nao depende de a automacao do lembrete estar ligada. Nasce por
 * marcar; so volta marcada se a propria pessoa a marcou neste carrinho, com
 * este email.
 */
class ReminderOffer
{
    public function __construct(private CartEmail $emails) {}

    /**
     * @return array{offered: bool, checked: bool}
     */
    public function for(?Cart $cart, ?User $account, ?string $emailGiven = null): array
    {
        return [
            'offered' => $cart !== null,
            'checked' => $cart !== null && $emailGiven !== null && $this->emails->consentFor($cart, $emailGiven) !== null,
        ];
    }
}
