<x-mail::message>
# {!! __('emails.automations.review_request.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate),
sozinhos na sua linha e na coluna 0. O botao (so com o link das opinioes
gravado), a linha de recurso e a saida ficam fixos. Nunca ha premio por opinar. --}}
{!! $intro !!}

@if ($reviewLink)
<x-mail::button :url="$reviewLink">
{!! __('emails.automations.review_request.button') !!}
</x-mail::button>
@else
{!! __('emails.automations.review_request.reply') !!}
@endif

{!! $outro !!}

@include('mail.automations.partials.opt-out')
</x-mail::message>
