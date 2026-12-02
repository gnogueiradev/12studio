<x-mail::message>
@if ($showProducts)
# {!! $bestSellers ? __('emails.automations.newsletter_welcome.best_sellers') : __('emails.automations.newsletter_welcome.products') !!}
@else
# {!! __('emails.automations.newsletter_welcome.story') !!}
@endif

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. As pecas (so nome e link, sem precos), o
botao e a saida da newsletter ficam fixos. --}}
{!! $intro !!}

@if ($showProducts)
@foreach ($productLinks as $product)
- [{{ $product['name'] }}]({{ $product['url'] }})
@endforeach
@endif

<x-mail::button :url="$shopLink">
{!! __('emails.common.view_shop') !!}
</x-mail::button>

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
