<x-mail::message>
# {!! __('emails.orders.shipping_switch.title') !!}

{!! __('emails.orders.shipping_switch.intro', ['number' => e($order->order_number), 'amount' => e($amount)]) !!}

<x-mail::button :url="$url">
{!! __('emails.orders.shipping_switch.button', ['amount' => e($amount)]) !!}
</x-mail::button>

{!! __('emails.orders.shipping_switch.outro') !!}
</x-mail::message>
