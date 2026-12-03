{{-- As pecas vistas: imagem, nome e preco "desde". --}}
@foreach ($items as $item)
@if ($item['image'])
[![{{ $item['name'] }}]({{ $item['image'] }})]({{ $item['url'] }})

@endif
**[{{ $item['name'] }}]({{ $item['url'] }})**
{{ __('emails.automations.browse_abandonment.from_price', ['price' => $item['price']]) }}

@endforeach
