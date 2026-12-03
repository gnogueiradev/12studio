{{-- As pecas do passo 2 das boas-vindas (so nome e link, sem precos). --}}
@foreach ($productLinks as $product)
- [{{ $product['name'] }}]({{ $product['url'] }})
@endforeach
