<x-mail::message>
# {!! __('emails.orders.invoice_available.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate). --}}
{!! $intro !!}

@if ($showOrderNumber)
{!! __('emails.common.order_number', ['number' => e($order->order_number)]) !!}

@endif
<x-mail::button :url="$downloadUrl">
{!! __('emails.orders.invoice_available.button') !!}
</x-mail::button>

{!! $outro !!}
</x-mail::message>
