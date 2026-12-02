<x-mail::message>
# A tua encomenda foi cancelada

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate). --}}
{!! $intro !!}

@if ($showOrderNumber)
Encomenda: **{{ $order->order_number }}**

@endif
{!! $outro !!}
</x-mail::message>
