<?php

namespace App\Campaigns;

use App\Email\EmailFamily;
use App\Models\OutboundEmail;
use App\Newsletter\NewsletterSections;
use App\Newsletter\NewsletterTopics;
use InvalidArgumentException;

/**
 * Os tipos de campanha. O tipo decide tudo o resto: a familia do email (e
 * por isso a supressao e a base que o gate pede), o tema que a inscricao tem
 * de aceitar, o `kind` das linhas da caixa de saida, os segmentos que se
 * podem escolher e os blocos do editor. Nao ha escolha de tema a parte.
 *
 * Constantes e metodos estaticos, sem enum (a convencao do `EmailFamily`).
 */
final class CampaignType
{
    /** A newsletter de cada mes, a quem aceitou o resumo mensal. */
    public const NEWSLETTER = 'newsletter';

    /** Lancamentos e novidades. */
    public const LAUNCH = 'launch';

    /** Promocoes e descontos. */
    public const PROMO = 'promo';

    /** Comunicacao com a base de clientes (Lei 41/2004, art. 13.º-A n.º 3). */
    public const CUSTOMERS = 'customers';

    /** Avisos sobre encomendas em curso: transacional, sem saida nem promocao. */
    public const SERVICE = 'service';

    public const ALL = [self::NEWSLETTER, self::LAUNCH, self::PROMO, self::CUSTOMERS, self::SERVICE];

    private const MARKETING_SEGMENTS = [
        CampaignSegment::ALL,
        CampaignSegment::NEVER_BOUGHT,
        CampaignSegment::CATEGORY,
        CampaignSegment::INACTIVE_90,
    ];

    /** O aviso de servico nao promove: sem cupao nem produtos. */
    private const SERVICE_FORBIDDEN_BLOCKS = ['coupon', 'products'];

    /**
     * @var array<string, array{family: string, topic: ?string, segments: list<string>, label: string}>
     */
    private const DEFINITIONS = [
        self::NEWSLETTER => [
            'family' => EmailFamily::MARKETING,
            'topic' => NewsletterTopics::MONTHLY,
            'segments' => self::MARKETING_SEGMENTS,
            'label' => 'Newsletter',
        ],
        self::LAUNCH => [
            'family' => EmailFamily::MARKETING,
            'topic' => NewsletterTopics::NEWS,
            'segments' => self::MARKETING_SEGMENTS,
            'label' => 'Lançamento',
        ],
        self::PROMO => [
            'family' => EmailFamily::MARKETING,
            'topic' => NewsletterTopics::PROMOS,
            'segments' => self::MARKETING_SEGMENTS,
            'label' => 'Promoção',
        ],
        self::CUSTOMERS => [
            'family' => EmailFamily::CUSTOMER,
            'topic' => null,
            'segments' => [CampaignSegment::ALL, CampaignSegment::CATEGORY, CampaignSegment::INACTIVE_90],
            'label' => 'Clientes',
        ],
        self::SERVICE => [
            'family' => EmailFamily::TRANSACTIONAL,
            'topic' => null,
            'segments' => [CampaignSegment::OPEN_ORDERS],
            'label' => 'Aviso de serviço',
        ],
    ];

    public static function family(string $type): string
    {
        return self::definition($type)['family'];
    }

    /** O tema que a inscricao tem de aceitar; null fora do marketing. */
    public static function topic(string $type): ?string
    {
        return self::definition($type)['topic'];
    }

    /**
     * O `kind` das linhas da caixa de saida. A newsletter mantem o de sempre
     * (`OutboundEmail::KIND_NEWSLETTER`), para as linhas antigas e as novas
     * contarem juntas.
     */
    public static function kind(string $type): string
    {
        self::definition($type);

        return $type === self::NEWSLETTER ? OutboundEmail::KIND_NEWSLETTER : 'campaign_'.$type;
    }

    /**
     * Os segmentos deste tipo; o primeiro e o de omissao.
     *
     * @return list<string>
     */
    public static function segments(string $type): array
    {
        return self::definition($type)['segments'];
    }

    /**
     * O segmento livre ("a medida") serve este tipo? So onde ha uma populacao
     * base a filtrar (marketing e clientes); o aviso de servico nao.
     */
    public static function allowsCustom(string $type): bool
    {
        return self::family($type) !== EmailFamily::TRANSACTIONAL;
    }

    /**
     * Os blocos do editor que este tipo aceita, pela ordem de
     * `NewsletterSections::TYPES`.
     *
     * @return list<string>
     */
    public static function blocks(string $type): array
    {
        if ($type !== self::SERVICE) {
            self::definition($type);

            return NewsletterSections::TYPES;
        }

        return array_values(array_diff(NewsletterSections::TYPES, self::SERVICE_FORBIDDEN_BLOCKS));
    }

    /** O rotulo em portugues, para o backoffice. */
    public static function label(string $type): string
    {
        return self::definition($type)['label'];
    }

    /**
     * @return array{family: string, topic: ?string, segments: list<string>, label: string}
     */
    private static function definition(string $type): array
    {
        return self::DEFINITIONS[$type] ?? throw new InvalidArgumentException('Tipo de campanha desconhecido.');
    }
}
