<x-mail::message>
# {!! __('emails.automations.back_in_stock.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O botao e a linha do rodape ficam fixos. --}}
{!! $intro !!}

<x-mail::button :url="$productLink">
{!! __('emails.automations.back_in_stock.button') !!}
</x-mail::button>

{!! $outro !!}

<x-mail::subcopy>
{!! __('emails.automations.back_in_stock.why') !!}
</x-mail::subcopy>
</x-mail::message>
