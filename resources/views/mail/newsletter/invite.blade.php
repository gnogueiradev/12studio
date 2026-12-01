<x-mail::message>
# A loja abriu

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O botao e o prazo do link ficam fixos aqui. --}}
{!! $intro !!}

<x-mail::button :url="$confirmLink">
Quero receber a newsletter
</x-mail::button>

Sem este clique, não te mandamos mais nada. O link vale 7 dias.

{!! $outro !!}
</x-mail::message>
