<?php

namespace App\Marketing;

use App\Email\Locale\MailLocale;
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
    /** As colunas das encomendas da ficha (as da lista e as da atribuicao). */
    public const ORDER_COLUMNS = ['id', 'order_number', 'created_at', 'total_cents', 'status', 'payment_status', 'sales_channel', 'attribution_source_type', 'attribution_source_id'];

    /**
     * @param  Collection<int, Order>  $orders  todas as do email, a mais recente primeiro (as `ORDER_COLUMNS`)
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

    /**
     * A lingua guardada do contacto: a da inscricao (e nela que esta o
     * consentimento) e, sem ela, a da conta; null para quem existia antes das
     * linguas e ainda nao voltou a comprar, entrar ou inscrever-se. E a que
     * esta gravada, mesmo que a loja a tenha desligado entretanto.
     */
    public function locale(): ?string
    {
        return MailLocale::storable($this->subscription?->locale)
            ?? MailLocale::storable($this->user?->locale);
    }
}
