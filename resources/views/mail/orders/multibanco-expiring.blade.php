<x-mail::message>
# A referência Multibanco está a expirar

{{-- Sem o nome, como a confirmacao. A introducao e o fecho vem do template
(App\Mail\Concerns\UsesEmailTemplate); o painel (o da confirmacao) e o resto
ficam fixos. Transacional: sem promocao. --}}
{!! $intro !!}

@if ($showOrderNumber)
Encomenda: **{{ $order->order_number }}**

@endif
@if ($multibanco)
@include('mail.orders.partials.multibanco')

@if ($multibanco['url'])
<x-mail::button :url="$multibanco['url']">
Ver a referência
</x-mail::button>
@endif

@endif
Se a referência expirar sem pagamento, a encomenda é cancelada. Se já pagaste, ignora este email.

{!! $outro !!}
</x-mail::message>
