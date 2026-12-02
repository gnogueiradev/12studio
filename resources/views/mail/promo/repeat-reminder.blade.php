<x-mail::message>
# {!! __('emails.promo.repeat_reminder.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O codigo, o desconto com a validade, o botao e a recusa ficam fixos aqui, na
lingua do email (`$mailLocale`). --}}
{!! $intro !!}

<x-mail::panel>
**{{ $promoCode->code }}**
</x-mail::panel>

{!! __('emails.promo.repeat_reminder.worth', ['value' => e(\App\Email\Locale\MailFormat::percent($promoCode->value, $mailLocale)), 'date' => e($promoCode->expires_at ? \App\Email\Locale\MailFormat::date($promoCode->expires_at, $mailLocale) : '')]) !!}

<x-mail::button :url="$shopUrl">
{!! __('emails.common.view_shop') !!}
</x-mail::button>

{!! $outro !!}

<x-mail::subcopy>
{!! __('emails.opt_out.offers', ['opt_out' => e($unsubscribeLink)]) !!}
</x-mail::subcopy>
</x-mail::message>
