<x-mail::message>
# {!! __('emails.login_link.title') !!}

{!! __('emails.login_link.intro', ['brand' => e($brand)]) !!}

<x-mail::button :url="$url">
{!! __('emails.login_link.button') !!}
</x-mail::button>

{!! __('emails.login_link.validity') !!}

{!! __('emails.login_link.not_you') !!}

{!! __('emails.common.thanks') !!}<br>
{{ $brand }}<br>
{!! __('emails.common.tagline') !!}
</x-mail::message>
