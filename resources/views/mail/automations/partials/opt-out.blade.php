{{-- A saida de um clique da familia do email (App\Automations\OptOutLink):
as ofertas para um cliente da base, a newsletter para um inscrito (com o
centro de preferencias, se o email o trouxer). O texto e neutro: nem todas as
automacoes sao ofertas (um carrinho, um pedido de opiniao). Os links ja vem na
lingua do email (com o prefixo `/en`, ...). --}}
<x-mail::subcopy>
@if ($optOutFamily === \App\Email\EmailFamily::MARKETING)
{!! __('emails.opt_out.marketing_why') !!}
@if (! empty($preferencesLink))
{!! __('emails.opt_out.marketing_with_preferences', ['preferences' => e($preferencesLink), 'opt_out' => e($optOutLink)]) !!}
@else
{!! __('emails.opt_out.marketing', ['opt_out' => e($optOutLink)]) !!}
@endif
@elseif ($optOutFamily === \App\Email\EmailFamily::REMINDER)
{!! __('emails.opt_out.reminder', ['opt_out' => e($optOutLink)]) !!}
@else
{!! __('emails.opt_out.customer', ['opt_out' => e($optOutLink)]) !!}
@endif
</x-mail::subcopy>
