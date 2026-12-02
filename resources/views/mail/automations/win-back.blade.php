<x-mail::message>
# {!! __('emails.automations.win_back.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O botao e a saida ficam fixos. Sem desconto. --}}
{!! $intro !!}

<x-mail::button :url="$shopLink">
{!! __('emails.common.view_shop') !!}
</x-mail::button>

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
