<x-mail::message>
# Recebemos o teu pagamento

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate). --}}
{!! $intro !!}

{!! $outro !!}
</x-mail::message>
