<x-mail::message>
# Confirma a tua inscrição

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O botao e o prazo do link ficam fixos aqui. --}}
{!! $intro !!}

<x-mail::button :url="$confirmLink">
Confirmar inscrição
</x-mail::button>

O link vale 7 dias. Se não foste tu, ignora este email: sem a confirmação, não recebes nada.

{!! $outro !!}
</x-mail::message>
