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

    /**
     * Emails que a pessoa pediu de forma explicita (voltou ao stock, convite
     * da lista "em breve", boas-vindas com codigo pedidas no registo):
     * qualquer motivo bloqueia. Pedir uma opiniao ou mandar dicas de cuidados
     * a quem comprou nao e `request`, e `customer`.
     */
    public const REQUEST = 'request';

    /**
     * Comunicacao com clientes (ofertas, pedidos de opiniao, dicas de
     * cuidados): precisa da CustomerBase, das horas de silencio e do limite
     * diario. Qualquer motivo bloqueia.
     */
    public const CUSTOMER = 'customer';

    /**
     * O lembrete UNICO do carrinho que a pessoa abandonou: nao e `customer`
     * nem `marketing`. Quem o autoriza e a `ReminderPermission` (o aval da
     * caixa do checkout, ou o interruptor), nao a CustomerBase nem a
     * newsletter. Espera pelas horas e conta para o limite como o `customer`.
     * Bloqueiam-no o hard_bounce, a queixa e o `manual`; a erasure e o "nao
     * quero mais lembretes" ficam com a `ReminderPermission`.
     */
    public const REMINDER = 'reminder';

    /** Newsletter e campanhas: qualquer motivo bloqueia. */
    public const MARKETING = 'marketing';

    /** Equipa e chaves API: nunca se regista nem se bloqueia. */
    public const INTERNAL = 'internal';

    /** O cabecalho com a familia de cada email (`App\Mail\Concerns\DeclaresEmailFamily`). */
    public const HEADER = 'X-Email-Family';

    /** O cabecalho com o tipo de email: o nome da classe em snake_case, sem `_mail`. */
    public const KIND_HEADER = 'X-Email-Kind';

    /**
     * O cabecalho dos envios da caixa de saida. So conta a presenca (o valor
     * e sempre `1`): o gate ja decidiu e a linha ja existe, nem se bloqueia
     * nem se regista outra vez.
     */
    public const OUTBOX_HEADER = 'X-Outbox-Id';

    public const ALL = [
        self::TRANSACTIONAL,
        self::REQUEST,
        self::CUSTOMER,
        self::REMINDER,
        self::MARKETING,
        self::INTERNAL,
    ];
}
