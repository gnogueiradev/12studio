<?php

return [

    /*
    |--------------------------------------------------------------------------
    | O envio da newsletter
    |--------------------------------------------------------------------------
    |
    | O NewsletterSender manda os emails um a um, a cada minuto (o
    | `newsletter:send` do scheduler). O ritmo e configuravel porque o servico
    | de email ainda nao esta escolhido e um SMTP pequeno tem limites por hora
    | e por dia. Os outros valores sao regras da casa, nao afinacoes.
    |
    */

    // Quantos emails saem, no maximo, em cada minuto.
    'per_minute' => (int) env('NEWSLETTER_PER_MINUTE', 20),

    // Tentativas por email numa recusa temporaria (4xx, ligacao recusada).
    'max_attempts' => 5,

    // Uma linha reservada ha mais do que isto ficou a meio de um crash: passa
    // a `unknown` e nunca se reenvia sozinha.
    'stale_minutes' => 15,

    // Um envio com menos dias do que isto desde o anterior pede confirmacao:
    // a caixa promete 1 email por mes.
    'warn_days' => 25,

];
