<x-mail::message>
@if ($showProducts)
# {{ $bestSellers ? 'Os mais procurados' : 'Peças da loja' }}
@else
# A nossa história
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
Ver a loja
</x-mail::button>

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
