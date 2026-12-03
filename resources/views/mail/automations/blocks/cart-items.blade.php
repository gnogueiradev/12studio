{{-- Os artigos do carrinho e a nota dos precos, juntos (o bloco `cart_items` do
layout). O Blade de hoje mostra a nota depois do botao e nao usa este bloco. --}}
@include('mail.automations.partials.items')

{!! __('emails.common.cart_prices_note') !!}
