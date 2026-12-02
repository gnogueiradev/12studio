<x-mail::message>
# {!! __('emails.promo.welcome.title') !!}

{{-- A introducao e o fecho vem do template (App\Mail\Concerns\UsesEmailTemplate).
O codigo e as condicoes (com a validade) ficam fixos aqui, na lingua do email
(`$mailLocale`). --}}
{!! $intro !!}

<x-mail::panel>
**{{ $promoCode->code }}**
</x-mail::panel>

{!! __('emails.promo.worth', ['value' => e(\App\Email\Locale\MailFormat::money($promoCode->value, $mailLocale))]) !!}

- {!! __('emails.promo.min_subtotal', ['amount' => e(\App\Email\Locale\MailFormat::money($promoCode->min_subtotal_cents, $mailLocale))]) !!}
- {!! __('emails.promo.valid_until', ['date' => e($promoCode->expires_at ? \App\Email\Locale\MailFormat::date($promoCode->expires_at, $mailLocale) : '')]) !!}
- {!! __('emails.promo.single_use') !!}
- {!! __('emails.promo.no_stacking') !!}

{!! $outro !!}
</x-mail::message>
