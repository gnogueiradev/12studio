<x-mail::message>
# {!! __('emails.password_setup.title') !!}

{!! __('emails.password_setup.intro', ['brand' => e($brand)]) !!}

<x-mail::button :url="$url">
{!! __('emails.password_setup.button') !!}
</x-mail::button>

{!! __('emails.password_setup.validity') !!}

{!! __('emails.password_setup.not_you', ['brand' => e($brand)]) !!}

{!! __('emails.common.thanks') !!}<br>
{{ $brand }}<br>
{!! __('emails.common.tagline') !!}
</x-mail::message>
