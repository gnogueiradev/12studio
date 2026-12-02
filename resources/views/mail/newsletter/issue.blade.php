<x-mail::message>
@if (! empty($head))
<x-slot:head>
{!! $head !!}
</x-slot:head>
@endif
@if ($preheader !== '')
<div style="display:none;max-height:0;overflow:hidden;opacity:0;">{{ $preheader }}</div>

@endif
{!! $body !!}

<x-mail::subcopy>
{{ $footer }}<br>
@if ($family === \App\Email\EmailFamily::MARKETING)
{!! __('emails.newsletter.issue.marketing', ['preferences' => e($preferencesMarker), 'unsubscribe' => e($unsubscribeMarker)], $locale) !!}
@elseif ($family === \App\Email\EmailFamily::CUSTOMER)
{!! __('emails.newsletter.issue.customer', ['unsubscribe' => e($unsubscribeMarker)], $locale) !!}
@else
{!! __('emails.newsletter.issue.transactional', [], $locale) !!}
@endif
</x-mail::subcopy>
</x-mail::message>
