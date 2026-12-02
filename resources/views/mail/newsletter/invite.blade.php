<x-mail::message>
# {!! __('emails.newsletter.invite.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O botao e o prazo do link ficam fixos aqui. --}}
{!! $intro !!}

<x-mail::button :url="$confirmLink">
{!! __('emails.newsletter.invite.button') !!}
</x-mail::button>

{!! __('emails.newsletter.invite.validity') !!}

{!! $outro !!}
</x-mail::message>
