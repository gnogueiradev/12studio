<x-mail::message>
# {!! __('emails.orders.shipped.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate). --}}
{!! $intro !!}

@if ($showOrderNumber)
{!! __('emails.common.order_number', ['number' => e($order->order_number)]) !!}

@endif
@if ($order->shipping_method_name)
{!! __('emails.orders.shipped.method', ['method' => e($order->shipping_method_name)]) !!}
@endif

@if ($order->tracking_number)
{!! __('emails.orders.shipped.tracking_number', ['number' => e($order->tracking_number)]) !!}
@endif

@if ($trackingUrl)
<x-mail::button :url="$trackingUrl">
{!! __('emails.orders.shipped.track') !!}
</x-mail::button>
@endif

{!! $outro !!}
</x-mail::message>
