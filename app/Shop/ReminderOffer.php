<?php

namespace App\Shop;

use App\Models\Cart;
use App\Models\CartReminderConsent;
use App\Models\User;

/**
 * O que o 1.o passo do /finalizar mostra sobre a caixa de novidades, ofertas
 * e lembretes: se a oferece e se vem marcada. Nada aqui grava.
 *
 * A caixa aparece sempre que ha carrinho, a visitantes e a clientes com
 * sessao, mesmo a quem ja esta inscrito ou recusou ofertas: e uma escolha
 * nova, e nao depende de a automacao do lembrete estar ligada. Nasce por
 * marcar; so volta marcada se a propria pessoa a marcou neste carrinho, com
 * este email e com o texto de agora: um tique da versao 1 (so o lembrete, de
 * uma pagina de antes do deploy) nao marca a caixa nova.
 */
class ReminderOffer
{
    public function __construct(private CartEmail $emails) {}

    /**
     * @return array{offered: bool, checked: bool}
     */
    public function for(?Cart $cart, ?User $account, ?string $emailGiven = null): array
    {
        $consent = $cart === null || $emailGiven === null ? null : $this->emails->consentFor($cart, $emailGiven);

        return [
            'offered' => $cart !== null,
            'checked' => $consent !== null && $consent->text_version >= CartReminderConsent::TEXT_VERSION,
        ];
    }
}
