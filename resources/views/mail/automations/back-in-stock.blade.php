<x-mail::message>
# Voltou ao stock

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O botao e a linha do rodape ficam fixos. --}}
{!! $intro !!}

<x-mail::button :url="$productLink">
Ver a peça
</x-mail::button>

{!! $outro !!}

<x-mail::subcopy>
Recebes este email porque pediste o aviso. Não voltamos a escrever sobre esta peça.
</x-mail::subcopy>
</x-mail::message>
