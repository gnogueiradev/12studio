<x-mail::message>
# {!! __('emails.orders.payment_received.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate). --}}
{!! $intro !!}

@if ($showOrderNumber)
{!! __('emails.common.order_number', ['number' => e($order->order_number)]) !!}

@endif
{!! $outro !!}
</x-mail::message>
