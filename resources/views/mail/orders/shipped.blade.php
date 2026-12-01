<x-mail::message>
# A tua encomenda seguiu viagem

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate). --}}
{!! $intro !!}

@if ($showOrderNumber)
Encomenda: **{{ $order->order_number }}**

@endif
@if ($order->shipping_method_name)
Envio: {{ $order->shipping_method_name }}
@endif

@if ($order->tracking_number)
Número de seguimento: **{{ $order->tracking_number }}**
@endif

@if ($trackingUrl)
<x-mail::button :url="$trackingUrl">
Seguir a encomenda
</x-mail::button>
@endif

{!! $outro !!}
</x-mail::message>
