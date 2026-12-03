<x-mail::message>
# {!! __('emails.automations.browse_abandonment.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. As pecas, o botao e a saida ficam fixos.
Sem desconto. --}}
{!! $intro !!}

@foreach ($items as $item)
@if ($item['image'])
[![{{ $item['name'] }}]({{ $item['image'] }})]({{ $item['url'] }})

@endif
**[{{ $item['name'] }}]({{ $item['url'] }})**
{{ __('emails.automations.browse_abandonment.from_price', ['price' => $item['price']]) }}

@endforeach
<x-mail::button :url="$shopLink">
{!! __('emails.automations.browse_abandonment.button') !!}
</x-mail::button>

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
