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

    /*
    |--------------------------------------------------------------------------
    | Cloudflare
    |--------------------------------------------------------------------------
    |
    | Desde dezembro de 2026 o dominio passa pela Cloudflare antes do NPM: o
    | NPM junta ao X-Forwarded-For o IP de quem lhe fala, que e um servidor da
    | Cloudflare. Sem mais nada, o ip() era o desse servidor e nao o do
    | cliente: todos os visitantes que entram pelo mesmo servidor de Lisboa
    | partilhavam os limites por IP, e as compras por pagar por IP
    | (CheckoutService) bloqueavam a loja a toda a gente (pen testing de
    | 2026-12-09).
    |
    | Estas gamas NAO entram nos `proxies`: o Symfony tira da cadeia todos os
    | IPs de confianca, e um Cloudflare Worker (que sai destas gamas) com um
    | X-Forwarded-For escrito a mao escolhia o proprio IP. O
    | App\Http\Middleware\CloudflareClientIp usa o CF-Connecting-IP (que a
    | Cloudflare reescreve sempre) so quando o salto antes do NPM e mesmo da
    | Cloudflare. Desligar com TRUSTED_PROXIES_CLOUDFLARE=false.
    |
    */

    'cloudflare' => (bool) env('TRUSTED_PROXIES_CLOUDFLARE', true),

    // https://www.cloudflare.com/ips-v4 e /ips-v6 (lidos a 2026-12-09)
    'cloudflare_ranges' => [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
        '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
        '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
        '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
        '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
    ],

];
