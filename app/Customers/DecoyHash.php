<?php

namespace App\Customers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Um hash de uma palavra-passe que ninguem sabe, para gastar o mesmo bcrypt
 * quando nao ha conta a verificar: o tempo de resposta do "Entrar" fica igual
 * haja conta ou nao. Guardado na cache e nao calculado em cada pedido — um
 * `Hash::make` a mais so nos pedidos sem conta tornava a diferenca maior.
 */
final class DecoyHash
{
    public static function value(): string
    {
        return Cache::rememberForever('customers:decoy-password-hash', fn (): string => Hash::make(Str::random(40)));
    }
}
