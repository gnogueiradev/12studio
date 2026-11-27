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
    | '*' confia em quem fala diretamente com o container. O servico `app` nao
    | publica portas, mas esta em redes Docker partilhadas com outros
    | projetos: qualquer vizinho podia forjar o IP do cliente (e os limites de
    | pedidos por IP). Em producao, a sub-rede do Nginx Proxy Manager
    | (`docker network inspect nginx_proxy_manager_default`), por exemplo
    | TRUSTED_PROXIES=172.18.0.0/16. Varias, separadas por virgulas.
    |
    */

    'proxies' => env('TRUSTED_PROXIES', '*'),

];
