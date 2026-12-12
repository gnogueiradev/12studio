<x-mail::message>
# {!! __('emails.account_exists.title') !!}

{!! __('emails.account_exists.intro', ['brand' => e($brand)]) !!}

<x-mail::button :url="$loginUrl">
{!! __('emails.account_exists.button') !!}
</x-mail::button>

{!! __('emails.account_exists.recover', ['url' => e($recoverUrl)]) !!}

{!! __('emails.account_exists.not_you') !!}

{!! __('emails.common.thanks') !!}<br>
{{ $brand }}<br>
{!! __('emails.common.tagline') !!}
</x-mail::message>
