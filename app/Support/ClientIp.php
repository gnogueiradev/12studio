<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * A chave de cliente dos limites de pedidos e do teto de encomendas por
 * pagar (reverificacao de 2026-11-28). Um IPv4 e ele proprio; um IPv6 conta
 * pela /64, a rede que um ISP da a uma casa ou um alojamento da a um
 * servidor: com o endereco inteiro, uma so maquina tinha milhoes de "IPs"
 * para gastar os limites.
 */
final class ClientIp
{
    public static function key(Request $request): string
    {
        return self::keyFor($request->ip());
    }

    public static function keyFor(?string $ip): string
    {
        if ($ip === null || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $ip;
        }

        $packed = (string) inet_pton($ip);

        // ::ffff:a.b.c.d e um IPv4 escrito em IPv6.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * O segundo nivel dos limites, so em IPv6: a /48 (revisao de seguranca
     * de 2026-12-10). Uma /48 (o que um tunnelbroker da de graca) sao 65 536
     * /64, cada uma com os seus limites; contada a /48 com tetos mais largos,
     * uma casa ou um escritorio nao o sentem e quem a tem toda deixa de
     * multiplicar tudo. Num IPv4 (ou sem IP) e null: fica so o de sempre.
     */
    public static function wideKey(Request $request): ?string
    {
        return self::wideKeyFor($request->ip());
    }

    public static function wideKeyFor(?string $ip): ?string
    {
        $key = self::keyFor($ip);

        if (! str_ends_with($key, '/64')) {
            return null;
        }

        $packed = (string) inet_pton(substr($key, 0, -3));

        return inet_ntop(substr($packed, 0, 6).str_repeat("\0", 10)).'/48';
    }
}
