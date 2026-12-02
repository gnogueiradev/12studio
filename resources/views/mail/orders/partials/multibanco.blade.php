<x-mail::panel>
{!! __('emails.orders.multibanco.entity', ['value' => e($multibanco['entity'])]) !!}<br>
{!! __('emails.orders.multibanco.reference', ['value' => e($multibanco['reference'])]) !!}<br>
{!! __('emails.orders.multibanco.amount', ['value' => e($multibanco['amount'])]) !!}<br>
{!! __('emails.orders.multibanco.until', ['value' => e($multibanco['until'])]) !!}
</x-mail::panel>
