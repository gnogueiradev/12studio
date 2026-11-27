<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Proxies de confianca
    |--------------------------------------------------------------------------
    |
    | Quem pode dizer o IP e o protocolo do cliente (X-Forwarded-For e
    | X-Forwarded-Proto). Lido pelo TrustProxies do Laravel, que o
    | bootstrap/app.php configura sem `at:` de proposito.
    |
    | NUNCA '*': no Laravel isso e confiar em 0.0.0.0/0, todos os saltos
    | passam por proxies e o IP e o que o cliente escrever no X-Forwarded-For
    | — mesmo atras do NPM, que junta o IP verdadeiro ao fim. Todos os limites
    | por IP caiam (visto ao vivo na reverificacao de 2026-11-28).
    |
    | Por omissao, as redes privadas e o localhost: o Nginx Proxy Manager fala
    | com o container pela rede Docker (privada), e o health check bate em
    | localhost. Um X-Forwarded-For forjado a esquerda do IP verdadeiro nao
    | conta: vale o ultimo que nao e um proxy. Em producao pode-se apertar a
    | sub-rede do NPM (`docker network inspect nginx_proxy_manager_default`),
    | por exemplo TRUSTED_PROXIES=172.18.0.0/16. Varias, separadas por
    | virgulas.
    |
    */

    // Vazio no .env conta como nao definido: um '' fazia o Laravel nao
    // confiar em ninguem, e o https (e os links) passavam a http.
    'proxies' => env('TRUSTED_PROXIES') ?: '127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,fc00::/7',

];
