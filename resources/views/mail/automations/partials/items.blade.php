{{-- As linhas de um carrinho ou de um checkout, so o que se ve: nome,
variante e quantidade. Sem precos (podem ter mudado desde entao). --}}
@foreach ($items as $item)
- **{{ $item['name'] }}**{{ $item['label'] ? ' — '.$item['label'] : '' }} × {{ $item['qty'] }}
@endforeach
