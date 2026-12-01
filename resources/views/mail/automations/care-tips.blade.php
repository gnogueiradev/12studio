<x-mail::message>
# Para a peça durar

{{-- A introducao (com os conselhos) e o fecho vem do template
(App\Mail\Concerns\UsesEmailTemplate), sozinhos na sua linha e na coluna 0.
A saida fica fixa. --}}
{!! $intro !!}

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
