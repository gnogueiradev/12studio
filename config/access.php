<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Acesso publico ao site
    |--------------------------------------------------------------------------
    |
    | Enquanto nao ha nada para vender, a loja fica fechada: '/' mostra uma
    | landing "em breve" e as paginas de autenticacao deixam de existir para
    | quem nao conhece o URL secreto. Ambos os estados sao reversiveis por
    | variavel de ambiente — reabrir a loja nao precisa de deploy de codigo.
    |
    */

    // Segredo que abre as paginas de autenticacao (visitar /acesso/<segredo>
    // grava o cookie). Vazio = cadeado desligado — e assim que dev local e CI
    // correm, para nao partir os testes de auth existentes.
    'login_secret' => env('LOGIN_GATE_SECRET'),

    // Dias que o cookie de acesso dura no browser antes de ser preciso voltar
    // a visitar o URL secreto.
    'login_secret_ttl_days' => (int) env('LOGIN_GATE_TTL_DAYS', 30),

    // false = montra fechada, '/' renderiza a pagina `coming-soon`.
    // true = volta a montra normal com a grelha de produtos.
    'store_open' => (bool) env('STORE_OPEN', false),

    /*
    |--------------------------------------------------------------------------
    | Segundo fator obrigatorio para o dono e os admins
    |--------------------------------------------------------------------------
    |
    | Sem codigo da app confirmado, quem pode mexer em encomendas, clientes,
    | chaves de API e definicoes fica na pagina de Seguranca ate o ativar
    | (EnsureAccountUsable). A passkey serve para entrar mas nao conta: o
    | Fortify so pede o desafio a quem tem o codigo (revisao de seguranca de
    | 2026-12-10). A equipa de producao fica de fora. Ligado por
    | omissao; os testes desligam-no no phpunit.xml.
    |
    */

    'staff_two_factor_required' => (bool) env('STAFF_TWO_FACTOR_REQUIRED', true),

];
