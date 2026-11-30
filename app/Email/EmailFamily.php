<?php

namespace App\Email;

/**
 * As familias de email. Cada mensagem pertence a uma, e e a familia que
 * decide se a supressao a bloqueia (convencao qrcode: constantes, sem enum).
 */
final class EmailFamily
{
    /** Confirmacoes, faturas, links de pagamento: so o hard_bounce bloqueia. */
    public const TRANSACTIONAL = 'transactional';

    /** Pedidos a quem comprou (opiniao, lembrete): qualquer motivo bloqueia. */
    public const REQUEST = 'request';

    /** Comunicacao com clientes (ofertas): qualquer motivo bloqueia. */
    public const CUSTOMER = 'customer';

    /** Newsletter e campanhas: qualquer motivo bloqueia. */
    public const MARKETING = 'marketing';

    /** Equipa e chaves API: nunca se regista nem se bloqueia. */
    public const INTERNAL = 'internal';

    public const ALL = [
        self::TRANSACTIONAL,
        self::REQUEST,
        self::CUSTOMER,
        self::MARKETING,
        self::INTERNAL,
    ];
}
