import type { MarketingStats } from '@/types/marketing';
import type { MediaItem, ProductOption } from '@/types/page-builder';

export type HeadingSection = { type: 'heading'; text: string };
export type TextSection = { type: 'text'; html: string };
export type ImageSection = {
    type: 'image';
    media_id: number | null;
    alt: string;
};
export type ButtonSection = { type: 'button'; label: string; url: string };
export type ProductsSection = { type: 'products'; product_ids: number[] };
/** Um código público que sirva hoje; volta a ser conferido ao enviar. */
export type CouponSection = { type: 'coupon'; code: string; text: string };
export type DividerSection = { type: 'divider' };

/** Uma coluna: imagem da biblioteca, título, texto (com **negrito**) e botão (etiqueta e endereço, os dois). */
export type NewsletterColumn = {
    media_id: number | null;
    alt: string;
    title: string;
    text: string;
    button_label: string;
    button_url: string;
};
/** Duas ou três colunas lado a lado; empilham no telemóvel. */
export type ColumnsSection = { type: 'columns'; columns: NewsletterColumn[] };

export type NewsletterSection =
    | HeadingSection
    | TextSection
    | ImageSection
    | ButtonSection
    | ProductsSection
    | CouponSection
    | DividerSection
    | ColumnsSection;

export type SectionType = NewsletterSection['type'];

export const MAX_SECTIONS = 30;
export const MAX_PRODUCTS = 6;
export const MAX_COUPON_TEXT = 200;
export const MIN_COLUMNS = 2;
export const MAX_COLUMNS = 3;
export const MAX_COLUMN_TITLE = 80;
export const MAX_COLUMN_TEXT = 400;
export const MAX_COLUMN_BUTTON_LABEL = 40;
export const MAX_TEMPLATE_NAME = 80;

export const SECTION_TYPES: { value: SectionType; label: string }[] = [
    { value: 'heading', label: 'Título' },
    { value: 'text', label: 'Texto' },
    { value: 'image', label: 'Imagem' },
    { value: 'button', label: 'Botão' },
    { value: 'products', label: 'Produtos' },
    { value: 'coupon', label: 'Cupão' },
    { value: 'divider', label: 'Divisor' },
    { value: 'columns', label: 'Colunas' },
];

/** Uma coluna sem nada. */
export const blankColumn = (): NewsletterColumn => ({
    media_id: null,
    alt: '',
    title: '',
    text: '',
    button_label: '',
    button_url: '',
});

/** Passa para `count` colunas: ficam as primeiras, com o que tinham; as novas vêm vazias. */
export function resizeColumns(
    columns: NewsletterColumn[],
    count: number,
): NewsletterColumn[] {
    return Array.from(
        { length: count },
        (_, index) => columns[index] ?? blankColumn(),
    );
}

export const NEWSLETTER_STATUSES: Record<string, string> = {
    draft: 'Rascunho',
    scheduled: 'Agendada',
    sending: 'A enviar',
    sent: 'Enviada',
    cancelled: 'Cancelada',
};

/** Os tipos de campanha (`App\Campaigns\CampaignType`), pela ordem de lá. */
export const CAMPAIGN_TYPES = [
    { value: 'newsletter', label: 'Newsletter' },
    { value: 'launch', label: 'Lançamento' },
    { value: 'promo', label: 'Promoção' },
    { value: 'customers', label: 'Clientes' },
    { value: 'service', label: 'Aviso de serviço' },
] as const;

export type CampaignTypeValue = (typeof CAMPAIGN_TYPES)[number]['value'];

/** Os segmentos prontos (`App\Campaigns\CampaignSegment`). */
export const CAMPAIGN_SEGMENTS = [
    { value: 'all', label: 'Todos' },
    { value: 'never_bought', label: 'Nunca compraram' },
    { value: 'category', label: 'Compraram de uma categoria' },
    { value: 'inactive_90', label: 'Sem comprar há mais de 90 dias' },
    { value: 'open_orders', label: 'Com uma encomenda paga por enviar' },
    { value: 'custom', label: 'À medida' },
] as const;

/** O máximo de condições de um segmento "à medida" (`CustomSegment::MAX_RULES`). */
export const MAX_SEGMENT_RULES = 10;

/** O que o valor de uma condição é, para escolher o campo certo. */
export type SegmentValueKind =
    'category' | 'product' | 'count' | 'euros' | 'days' | 'bool' | 'topic';

export type SegmentFieldOption = {
    value: string;
    label: string;
    kind: SegmentValueKind;
    /** Comparações, se a condição as tem. */
    ops?: { value: string; label: string }[];
    /** Só nos tipos de marketing. */
    marketing?: boolean;
};

const COMPARE_OPS = [
    { value: 'gte', label: 'pelo menos' },
    { value: 'lte', label: 'no máximo' },
];

const WINDOW_OPS = [
    { value: 'within', label: 'nos últimos (dias)' },
    { value: 'before', label: 'há mais de (dias)' },
];

/** As condições do "à medida" (`App\Campaigns\CustomSegment`). */
export const SEGMENT_FIELDS: SegmentFieldOption[] = [
    {
        value: 'bought_category',
        label: 'Comprou da categoria',
        kind: 'category',
    },
    {
        value: 'not_bought_category',
        label: 'Nunca comprou da categoria',
        kind: 'category',
    },
    { value: 'bought_product', label: 'Comprou o produto', kind: 'product' },
    {
        value: 'not_bought_product',
        label: 'Nunca comprou o produto',
        kind: 'product',
    },
    {
        value: 'orders_count',
        label: 'Número de compras',
        kind: 'count',
        ops: COMPARE_OPS,
    },
    {
        value: 'total_spent',
        label: 'Total gasto (€)',
        kind: 'euros',
        ops: COMPARE_OPS,
    },
    {
        value: 'last_order_days',
        label: 'Última compra',
        kind: 'days',
        ops: WINDOW_OPS,
    },
    { value: 'has_account', label: 'Tem conta', kind: 'bool' },
    {
        value: 'subscribed_days',
        label: 'Subscreveu',
        kind: 'days',
        marketing: true,
        ops: WINDOW_OPS,
    },
    {
        value: 'topic',
        label: 'Aceita o tema',
        kind: 'topic',
        marketing: true,
    },
];

/** Os temas de marketing (`App\Newsletter\NewsletterTopics`). */
export const SEGMENT_TOPICS = [
    { value: 'monthly', label: 'Resumo mensal' },
    { value: 'news', label: 'Novidades' },
    { value: 'promos', label: 'Promoções' },
    { value: 'reminders', label: 'Lembretes de compras' },
];

/** O aviso fixo do tipo `customers` (Lei 41/2004, art. 13.º-A n.º 3). */
export const CUSTOMERS_NOTICE =
    'Só produtos análogos ao que estas pessoas compraram (é a regra que deixa escrever-lhes sem consentimento).';

/** Uma condição do segmento "à medida". O valor é nulo enquanto não se escolhe. */
export type SegmentRule = {
    field: string;
    op?: string;
    value: number | boolean | string | null;
};

/** Um segmento como se grava em `newsletters.segment`. */
export type CampaignSegment = {
    key: string;
    category_id?: number | null;
    /** Só no `custom`: "todas" ou "qualquer uma". */
    match?: 'all' | 'any';
    /** Só no `custom`: de 1 a 10 condições. */
    rules?: SegmentRule[];
};

/** Um tipo, com o que se pode escolher nele (`NewsletterController::campaignOptions`). */
export type CampaignTypeOption = {
    value: string;
    label: string;
    /** O primeiro é o de omissão. */
    segments: string[];
    blocks: SectionType[];
};

export type CategoryOption = { id: number; name: string };

/** Uma opção do campo "Língua"; `null` é "todas, em português" (`CampaignLanguage::options`). */
export type CampaignLocaleOption = {
    value: string | null;
    label: string;
    /** A língua gravada que a loja já não tem: aparece, mas não se escolhe. */
    disabled?: boolean;
};

/** Quantos recebem e quantos saltam, e a frase (`CampaignAudience::sentence`). */
export type AudienceEstimate = {
    recipients: number;
    skipped: { suppressed: number; no_base: number };
    sentence: string;
};

export type NewsletterRow = {
    id: number;
    subject: string;
    type: string;
    /** A língua da campanha, em português; "Todas, em português" sem língua. */
    language: string;
    status: string;
    /** Em hora de Lisboa. */
    scheduledAt: string | null;
    recipientsCount: number;
    sentCount: number;
    failedCount: number;
    unknownCount: number;
    createdAt: string | null;
    /** Quando arrancou o envio; null numa que nunca arrancou (também a cancelada antes de sair). */
    startedAt: string | null;
    finishedAt: string | null;
    /** Cliques e compras; null enquanto não saiu (rascunho, agendada, cancelada antes de sair). */
    stats: MarketingStats | null;
};

export type NewsletterDetail = {
    id: number;
    subject: string;
    preheader: string | null;
    sections: NewsletterSection[];
    status: string;
    type: string;
    /** A língua da campanha; null vai a todos, em português. */
    locale: string | null;
    segment: CampaignSegment | null;
    /** O segundo assunto do teste A/B; null sem teste. */
    subjectB: string | null;
    /** Quantos por cento recebem o teste (10 a 50); null sem teste. */
    abShare: number | null;
    /** Horas de espera pelos cliques (1 a 24); null sem teste. */
    abWaitHours: number | null;
    /** Rascunho ou agendada. */
    editable: boolean;
    /** Em hora de Lisboa ("2026-12-12 10:00"). */
    scheduledAt: string | null;
    cancelledAt: string | null;
    startedAt: string | null;
    finishedAt: string | null;
    /** As horas de envio em vigor (Lisboa): das `opens`h00 às (`closes` − 1)h59. */
    sendingHours: { opens: number; closes: number };
};

/** Os emails de um envio, por estado, contados agora. */
export type DeliveryCounts = {
    recipients: number;
    /** À espera ou a sair. */
    pending: number;
    /** Dos `pending`, os que esperam pela hora de início (horas de silêncio ou limite diário). */
    waiting: number;
    sent: number;
    failed: number;
    /** Ficaram a meio de uma falha: podem ter chegado e não se reenviam. */
    unknown: number;
    /** Não saíram de propósito: a pessoa saiu da newsletter ou o endereço foi suprimido (queixa, bounce, apagamento) entre o "Enviar" e a vez dela. */
    skipped: number;
};

export type NewsletterFormData = {
    subject: string;
    preheader: string;
    sections: NewsletterSection[];
    type: string;
    segment: CampaignSegment;
    locale: string | null;
    /** O segundo assunto; vazio desfaz o teste A/B. */
    subject_b: string;
    ab_share: number | null;
    ab_wait_hours: number | null;
};

/** Os números de uma variante do teste A/B. */
export type AbVariantResults = {
    /** Emails enviados. */
    sent: number;
    /** Pessoas distintas que clicaram. */
    clickers: number;
    /** Pessoas que clicaram a dividir pelos enviados, de 0 a 1. */
    rate: number;
};

/** O teste A/B de uma campanha que já saiu (ou está a sair). */
export type AbTestResults = {
    subjectA: string;
    subjectB: string;
    share: number;
    waitHours: number;
    a: AbVariantResults;
    b: AbVariantResults;
    /** Só depois da decisão. */
    winner: 'A' | 'B' | null;
    /** Em hora de Lisboa ("2026-12-12 14:00"). */
    decidedAt: string | null;
};

/** O valor por omissão da percentagem e das horas do teste A/B. */
export const AB_DEFAULT_SHARE = 20;
export const AB_DEFAULT_WAIT_HOURS = 4;
export const AB_SHARES = [10, 20, 30, 40, 50] as const;

/** Um modelo de newsletter guardado (EmailTemplate do tipo `blocks`). */
export type NewsletterTemplateOption = { id: number; name: string };

export type NewsletterTemplateDetail = NewsletterTemplateOption & {
    subject: string | null;
    preheader: string | null;
    sections: NewsletterSection[];
};

export type KnownProducts = Record<number, ProductOption>;
export type KnownMedia = Record<number, MediaItem>;
