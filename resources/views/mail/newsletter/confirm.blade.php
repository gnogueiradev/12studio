<x-mail::message>
# {!! __('emails.newsletter.confirm.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O botao e o prazo do link ficam fixos aqui. --}}
{!! $intro !!}

<x-mail::button :url="$confirmLink">
{!! __('emails.newsletter.confirm.button') !!}
</x-mail::button>

{!! __('emails.newsletter.confirm.validity') !!}

{!! $outro !!}
</x-mail::message>
