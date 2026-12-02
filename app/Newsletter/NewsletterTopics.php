<?php

namespace App\Newsletter;

/**
 * Os temas dos emails de marketing. Uma inscricao guarda os que aceitou em
 * `newsletter_subscriptions.topics`; cada linha de marketing da caixa de
 * saida leva o seu em `outbound_emails.topic`, e o `OutboxGate` so a deixa
 * sair se a inscricao o aceitar.
 *
 * As inscricoes v1 (sem `topics`) aceitaram so o resumo mensal (`LEGACY`):
 * era o que o texto v1 prometia ("1 por mes").
 */
final class NewsletterTopics
{
    /** A newsletter de cada mes. */
    public const MONTHLY = 'monthly';

    /** Lancamentos e novidades da loja. */
    public const NEWS = 'news';

    /** Promocoes e descontos. */
    public const PROMOS = 'promos';

    /** Lembretes de compras por acabar (o carrinho e o pagamento abandonados). */
    public const REMINDERS = 'reminders';

    /** Todos, por esta ordem (a das caixas no centro de preferencias). */
    public const ALL = [self::MONTHLY, self::NEWS, self::PROMOS, self::REMINDERS];

    /** Os de uma inscricao v1, sem `topics`. */
    public const LEGACY = [self::MONTHLY];

    private const LABELS = [
        self::MONTHLY => 'Resumo mensal',
        self::NEWS => 'Novidades',
        self::PROMOS => 'Promoções',
        self::REMINDERS => 'Lembretes de compras',
    ];

    /**
     * So os temas que existem, sem repetidos, pela ordem de `ALL`.
     *
     * @param  array<array-key, mixed>  $topics
     * @return list<string>
     */
    public static function normalize(array $topics): array
    {
        return array_values(array_filter(self::ALL, fn (string $topic): bool => in_array($topic, $topics, true)));
    }

    /** O rotulo em portugues, para o backoffice. Um tema desconhecido fica como esta. */
    public static function label(string $topic): string
    {
        return self::LABELS[$topic] ?? $topic;
    }
}
