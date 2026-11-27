<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Identidade da loja
    |--------------------------------------------------------------------------
    |
    | Valores estruturais da loja. Definicoes editaveis pelo admin em
    | runtime (custo do kWh, wattagem, custo/hora de trabalho, nome da loja)
    | vivem na tabela `settings`, nao aqui — isto e so o que nao muda sem
    | deploy, ou o valor por omissao enquanto ninguem lhe mexeu.
    |
    */

    // Nome e frase do rodape por omissao. Quem manda e o BrandSettings:
    // estes so valem enquanto a tabela `settings` nao tiver brand.name /
    // brand.tagline.
    'name' => env('SHOP_NAME', '12studio'),

    'tagline' => env('SHOP_TAGLINE', 'peças impressas em 3D em Portugal.'),

    'currency' => 'EUR',

    // Taxa de IVA por omissao para produtos novos (Portugal continental).
    // Cada produto guarda a sua propria vat_rate; isto e so o default.
    'default_vat_rate' => 23,

    // Portes nacionais em centimos. Gratis quando o subtotal ANTES do desconto
    // atinge o limite.
    'shipping' => [
        'national_cents' => (int) env('SHOP_SHIPPING_NATIONAL_CENTS', 450),
        'free_above_cents' => (int) env('SHOP_SHIPPING_FREE_ABOVE_CENTS', 2500),
    ],

    // O carrinho: o cookie que o identifica, quantos dias vive sem ser mexido,
    // quantas linhas cabem e a quantidade maxima por linha (o teto por stock,
    // quando ha, vem de Buyable e so pode ser mais baixo).
    'cart' => [
        'cookie' => '12studio_carrinho',
        'days' => 60,
        'max_lines' => 30,
        'max_qty' => 20,
    ],

    // A compra: quantos minutos vive a sessao do Stripe aberta no "Pagar" (o
    // Stripe aceita de 30 minutos a 24 horas).
    'checkout' => [
        'session_minutes' => 60,
    ],

    // Encomendas da loja por pagar com Multibanco (orders:cancel-expired-multibanco):
    // cancelam-se um dia depois de a referencia expirar, ou, sem referencia
    // (falhou, o Stripe ja a deu por expirada, ou nao se chegou a gravar),
    // passados estes dias: bem acima do prazo das referencias do Stripe.
    'multibanco' => [
        'grace_hours' => 24,
        'cancel_without_reference_days' => 14,
    ],

    // O codigo pessoal de quem cria conta.
    'welcome_code' => [
        'value_cents' => (int) env('SHOP_WELCOME_CODE_CENTS', 500),
        'min_subtotal_cents' => (int) env('SHOP_WELCOME_CODE_MIN_CENTS', 2000),
        'valid_days' => (int) env('SHOP_WELCOME_CODE_DAYS', 30),
    ],

];
