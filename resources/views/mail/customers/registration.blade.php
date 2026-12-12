<x-mail::message>
# {!! __('emails.registration.title') !!}

{!! __('emails.registration.intro', ['brand' => e($brand)]) !!}

<x-mail::button :url="$url">
{!! __('emails.registration.button') !!}
</x-mail::button>

{!! __('emails.registration.validity') !!}

{!! __('emails.registration.not_you') !!}

{!! __('emails.common.thanks') !!}<br>
{{ $brand }}<br>
{!! __('emails.common.tagline') !!}
</x-mail::message>
