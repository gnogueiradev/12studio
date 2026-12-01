<?php

namespace App\Marketing;

use App\Models\ContactNote;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * A ficha de um contacto: a linha da lista e o que esta por tras dela.
 */
final readonly class ContactProfile
{
    /**
     * @param  Collection<int, Order>  $orders  todas as do email, a mais recente primeiro (numero, data, total, estado)
     * @param  Collection<int, OutboundEmail>  $emails  as ultimas 100 da caixa de saida
     * @param  Collection<int, ContactNote>  $notes  com o autor, a mais recente primeiro
     */
    public function __construct(
        public ContactRow $row,
        public ?User $user,
        public ?NewsletterSubscription $subscription,
        public Collection $orders,
        public Collection $emails,
        public Collection $notes,
    ) {}
}
