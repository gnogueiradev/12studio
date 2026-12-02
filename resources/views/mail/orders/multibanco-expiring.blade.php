<x-mail::message>
# {!! __('emails.orders.multibanco_expiring.title') !!}

{{-- Sem o nome, como a confirmacao. A introducao e o fecho vem do template
(App\Mail\Concerns\UsesEmailTemplate); o painel (o da confirmacao) e o resto
ficam fixos. Transacional: sem promocao. --}}
{!! $intro !!}

@if ($showOrderNumber)
{!! __('emails.common.order_number', ['number' => e($order->order_number)]) !!}

@endif
@if ($multibanco)
@include('mail.orders.partials.multibanco')

@if ($multibanco['url'])
<x-mail::button :url="$multibanco['url']">
{!! __('emails.common.view_reference') !!}
</x-mail::button>
@endif

@endif
{!! __('emails.orders.multibanco_expiring.warning') !!}

{!! $outro !!}
</x-mail::message>
