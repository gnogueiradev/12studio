<x-mail::message>
# {!! __('emails.orders.payment_received.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate). --}}
{!! $intro !!}

@if ($showOrderNumber)
{!! __('emails.common.order_number', ['number' => e($order->order_number)]) !!}

@endif
{{-- Fixo, fora do template: o texto por omissao promete avisar quando seguir, e a mao nao segue. --}}
@if ($order->isHandDelivery())
{!! __('emails.orders.payment_received.hand_delivery') !!}

@endif
{!! $outro !!}
</x-mail::message>
