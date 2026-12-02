<?php

return [

    /*
    |--------------------------------------------------------------------------
    | As regras da caixa de saida
    |--------------------------------------------------------------------------
    |
    | O OutboxGate pergunta-as a cada email, na hora de sair. Valem so para as
    | familias `marketing` e `customer`: os `request` e os `transactional` nao
    | esperam nem contam. Sao regras da casa, nao afinacoes.
    |
    */

    // O dia e as horas contam-se neste fuso.
    'timezone' => 'Europe/Lisbon',

    // [inicio, fim]: por omissao so se envia entre as 09:00 e as 20:00. Fora
    // disso, o email espera pela hora de inicio seguinte. Valores por omissao:
    // o dono pode mudar isto no painel de Marketing (`SendingRules`).
    'quiet_hours' => [9, 20],

    // Emails `marketing` ou `customer` por endereco e por dia de Lisboa. O
    // seguinte espera pela hora de inicio do dia seguinte. Valor por omissao:
    // o dono pode mudar isto no painel de Marketing (`SendingRules`).
    'daily_cap' => 1,

];
