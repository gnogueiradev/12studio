/*
 * "Pagamento confirmado" e nao "Pago" de proposito: nas listagens o estado da
 * encomenda aparece ao lado do estado de pagamento, onde "Pago" ja e a
 * etiqueta de PAYMENT_STATUSES. Dois "Pago" na mesma linha, a dizerem coisas
 * diferentes, era o que havia antes.
 */
export const ORDER_STATUSES = [
    { value: 'pending_payment', label: 'A aguardar pagamento' },
    { value: 'paid', label: 'Pagamento confirmado' },
    { value: 'in_production', label: 'Em produção' },
    { value: 'ready_to_ship', label: 'Pronto a enviar' },
    { value: 'shipped', label: 'Enviado' },
    { value: 'delivered', label: 'Entregue' },
    { value: 'cancelled', label: 'Cancelado' },
    { value: 'refunded', label: 'Reembolsado' },
] as const;

export const PAYMENT_STATUSES = [
    { value: 'pending', label: 'Pendente' },
    { value: 'paid', label: 'Pago' },
    { value: 'partially_refunded', label: 'Parcialmente reembolsado' },
    { value: 'refunded', label: 'Reembolsado' },
    { value: 'failed', label: 'Falhou' },
] as const;

export const PAYMENT_METHODS = [
    { value: 'card', label: 'Cartão' },
    { value: 'multibanco', label: 'Multibanco' },
    { value: 'mbway', label: 'MB WAY' },
    { value: 'cash', label: 'Dinheiro' },
    { value: 'bank_transfer', label: 'Transferência' },
    { value: 'vinted', label: 'Vinted' },
    { value: 'etsy', label: 'Etsy' },
    { value: 'other', label: 'Outro' },
] as const;

export const SALES_CHANNELS = [
    { value: 'website', label: 'Loja online' },
    { value: 'vinted', label: 'Vinted' },
    { value: 'instagram', label: 'Instagram' },
    { value: 'etsy', label: 'Etsy' },
    { value: 'manual', label: 'Manual' },
] as const;

export const PRODUCTION_STATUSES = [
    { value: 'not_required', label: 'Sem produção' },
    { value: 'awaiting_production', label: 'Por produzir' },
    { value: 'printing', label: 'A imprimir' },
    { value: 'quality_check', label: 'Controlo de qualidade' },
    { value: 'ready', label: 'Pronto' },
] as const;

/**
 * Estados que têm sempre chip na listagem de encomendas, pela ordem do
 * pipeline. Os restantes (entregue, cancelado, reembolsado) são finais e
 * raros: só ganham chip quando têm encomendas ou quando estão selecionados.
 */
export const ORDER_STATUS_CHIPS = [
    'pending_payment',
    'paid',
    'in_production',
    'ready_to_ship',
    'shipped',
] as const;

/** Colunas do quadro de produção, pela ordem do pipeline. */
export const PRODUCTION_BOARD_COLUMNS = [
    'awaiting_production',
    'printing',
    'quality_check',
    'ready',
] as const;

/**
 * Vizinhos no pipeline. Vivem aqui — e não em cada página — porque a ordem
 * das colunas já é `PRODUCTION_BOARD_COLUMNS`: escrevê-la outra vez à mão é
 * um sítio a mais para ficar dessincronizada do `OrderService`.
 *
 * O `previous` existe porque a produção anda nos dois sentidos (uma peça que
 * chumba no controlo de qualidade volta à impressora). Quem recusa o recuo é
 * só o servidor, quando a encomenda já saiu.
 */
function step(current: string, by: 1 | -1): string | null {
    const index = PRODUCTION_BOARD_COLUMNS.indexOf(
        current as (typeof PRODUCTION_BOARD_COLUMNS)[number],
    );

    return index === -1 || PRODUCTION_BOARD_COLUMNS[index + by] === undefined
        ? null
        : PRODUCTION_BOARD_COLUMNS[index + by];
}

/** Próximo estado de produção de um item, ou null se já está pronto. */
export function nextProductionStatus(current: string): string | null {
    return step(current, 1);
}

/** Estado anterior, ou null se já está na primeira coluna. */
export function previousProductionStatus(current: string): string | null {
    return step(current, -1);
}

/** Os `utm_*` do link e o domínio de onde veio (App\\Marketing\\CampaignOrigin). */
export type CampaignOrigin = {
    source: string | null;
    medium: string | null;
    campaign: string | null;
    term: string | null;
    content: string | null;
    referrer: string | null;
};

export type OrderRow = {
    id: number;
    orderNumber: string;
    customerName: string;
    /** Nulo nas vendas em mão — o canal `manual` só pede o nome. */
    email: string | null;
    status: string;
    paymentStatus: string;
    /** 'hand' é a entrega em mão em Gaia; nas encomendas antigas é 'post'. */
    deliveryMethod: 'hand' | 'post';
    salesChannel: string;
    /** O `utm_source` do link por onde chegou (compras da montra), ou null. */
    utmSource: string | null;
    utmCampaign: string | null;
    totalCents: number;
    stockIssue: boolean;
    itemsCount: number;
    /** Nome do primeiro artigo; null quando a encomenda não tem linhas. */
    itemsSummary: string | null;
    /** Soma das quantidades — o "2 un." do resumo. */
    itemsQty: number;
    tags: string[];
    createdAt: string | null;
    /** "09 ago", já formatado em PT pelo servidor. */
    createdAtShort: string | null;
};

export type OrderItemRow = {
    id: number;
    productName: string;
    variantLabel: string | null;
    sku: string | null;
    qty: number;
    unitPriceCents: number;
    catalogUnitPriceCents: number | null;
    priceOverrideReason: string | null;
    /** O brinde de uma campanha: a 0 € de propósito. */
    isGift: boolean;
    personalizationSurchargeCents: number;
    lineTotalCents: number;
    vatRate: number;
    fulfillmentMode: string;
    productionStatus: string;
    /** Já renderizada com labels — nunca JSON bruto. */
    personalization: { label: string; value: string }[];
};

export type OrderAddress = {
    name?: string;
    line1?: string;
    line2?: string | null;
    postalCode?: string;
    city?: string;
    country?: string;
    phone?: string | null;
};

type TimelineBase = {
    id: string;
    fromStatus: string | null;
    toStatus: string;
    note: string | null;
    author: string | null;
    at: string;
    /** "15 set" — separa os dias no histórico. */
    day: string | null;
    /** "20:50". */
    time: string | null;
};

/**
 * Uma linha do histórico, já separada no que é. O pagamento e o ajuste vêm
 * gravados na nota de uma entrada `from === to`; o servidor desmonta-os para
 * o ecrã nunca mostrar "pending -> paid" em bruto.
 */
export type TimelineEntry =
    | (TimelineBase & { kind: 'order'; subject: null; category: 'state' })
    | (TimelineBase & {
          kind: 'order';
          subject: null;
          category: 'payment';
          paymentFrom: string;
          paymentTo: string;
      })
    | (TimelineBase & {
          kind: 'order';
          subject: null;
          category: 'adjustment';
          fromCents: number;
          toCents: number;
      })
    | (TimelineBase & {
          kind: 'item';
          /** Nome do artigo. */
          subject: string;
          category: 'item';
          itemId: number;
      });

/** Degrau da barra de progresso do detalhe. */
export type ProgressStep = {
    status: string;
    /** `failed` é o cancelado/reembolsado com que uma encomenda fechada acaba. */
    state: 'done' | 'current' | 'todo' | 'failed';
    /** "20:50", ou "16 set, 10:02" noutro dia que não o do registo. */
    at: string | null;
};

/** O recibo da Etsy de onde uma encomenda veio. */
export type OrderEtsySide = {
    receiptId: number;
    /** A venda no gestor da loja, na Etsy. */
    url: string;
    etsyStatus: string | null;
    /** Entrou com alguma coisa que só uma pessoa resolve. */
    needsReview: boolean;
    buyerMessage: string | null;
    giftMessage: string | null;
    /** Linhas que não casaram com nenhuma variante do 12studio. */
    unmatchedLines: { sku: string | null; title: string; quantity: number }[];
    grossCents: number | null;
    /** Só a taxa de processamento do pagamento. */
    feesCents: number | null;
    netCents: number | null;
    /** Imposto cobrado ao comprador e entregue pela Etsy. */
    taxCents: number | null;
    /** Quando a Etsy passou a mostrá-la como enviada. */
    shippedOnEtsyAt: string | null;
    /** Quando o envio foi dito à Etsy a partir daqui. */
    shipmentSentAt: string | null;
    /** O que a Etsy respondeu, se recusou o envio. */
    shipmentProblem: string | null;
    /** As transportadoras que a Etsy conhece; as outras vão como "other". */
    carriers: string[];
};

export type OrderDetail = {
    id: number;
    orderNumber: string;
    customerName: string;
    /** Nulo nas vendas em mão — o canal `manual` só pede o nome. */
    email: string | null;
    phone: string | null;
    nif: string | null;
    customerId: number | null;
    /** A ficha do cliente ("Ver cliente"); null sem conta ou com uma conta da equipa. */
    customerHref: string | null;
    status: string;
    paymentStatus: string;
    paymentMethod: string | null;
    salesChannel: string;
    /** De onde chegou quem comprou na montra (UTMs e site); null sem origem. */
    campaignOrigin: CampaignOrigin | null;
    externalOrderReference: string | null;
    createdBy: string | null;
    subtotalCents: number;
    shippingCents: number;
    /** Com sinal: negativo é desconto, positivo é acréscimo. */
    adjustmentCents: number;
    /** Obrigatório sempre que o ajuste não é zero; nulo quando é. */
    adjustmentReason: string | null;
    discountCents: number;
    promoCode: string | null;
    totalCents: number;
    shippingAddress: OrderAddress | null;
    billingAddress: OrderAddress | null;
    shippingMethodName: string | null;
    /** 'hand' é a entrega em mão em Gaia; o seguimento CTT não se aplica. */
    deliveryMethod: 'hand' | 'post';
    /** phone, whatsapp ou email; só na entrega em mão. */
    contactPreference: 'phone' | 'whatsapp' | 'email' | null;
    /** tel:, wa.me ou mailto:; nulo se faltar o dado do meio escolhido. */
    contactLink: string | null;
    /** A última proposta de envio por CTT, aberta ou não; null se nunca houve. */
    shippingOffer: {
        status: 'offered' | 'paid' | 'withdrawn';
        amountCents: number;
        url: string;
        offeredAt: string | null;
    } | null;
    /** O botão "Propor envio por CTT" só aparece quando o servidor a aceitaria. */
    canOfferShipping: boolean;
    /** Os portes que a proposta cobraria ao cliente, em cêntimos. */
    shippingOfferAmountCents: number;
    trackingNumber: string | null;
    trackingUrl: string | null;
    adminNote: string | null;
    /** Nomes, não ids — o campo de etiquetas nunca lida com chaves. */
    tags: string[];
    stockIssue: boolean;
    createdAt: string | null;
    paidAt: string | null;
    shippedAt: string | null;
    deliveredAt: string | null;
    cancelledAt: string | null;
    /** O link /pagar/… para mandar ao cliente; null com o Stripe desligado ou já paga. */
    paymentLink: string | null;
    /** Encomendas do cliente registado, esta incluída; null sem cliente. */
    customerOrdersCount: number | null;
    /** O lado da Etsy, nas encomendas que vieram de lá. */
    etsy: OrderEtsySide | null;
    /** Estados de fulfilment ainda alcançáveis a partir do atual. */
    availableStatuses: string[];
    progress: ProgressStep[];
    items: OrderItemRow[];
    timeline: TimelineEntry[];
};

export type ManualOrderItem = {
    /** null = linha livre (fora do catálogo). */
    variant_id: number | null;
    product_name: string;
    variant_label: string;
    sku: string;
    unit_price: string;
    qty: number;
    price_override_reason: string;
    fulfillment_mode: string;
    vat_rate: number;
};

export type ManualOrderFormData = {
    user_id: number | null;
    customer_name: string;
    email: string;
    phone: string;
    nif: string;
    sales_channel: string;
    external_order_reference: string;
    payment_method: string;
    payment_status: string;
    shipping_price: string;
    shipping_method_name: string;
    promo_code: string;
    line1: string;
    line2: string;
    postal_code: string;
    city: string;
    country: string;
    admin_note: string;
    send_confirmation: boolean;
    items: ManualOrderItem[];
    /** Rascunho de onde o formulário foi retomado; o servidor apaga-o ao criar. */
    draft_id: number | null;
};

export type ApprovedFile = { id: number; name: string; url: string };

/** Encomenda manual guardada a meio — é o formulário inteiro, tal e qual. */
export type DraftQuote = {
    status: 'pending' | 'accepted' | 'expired' | 'revoked' | 'converted';
    expiresAt: string;
    promisedOn: string | null;
    attachmentNames: string[];
    totalCents: number;
    url: string | null;
};

export type OrderDraft = {
    quote?: DraftQuote | null;
    conversation?: {
        url: string;
        reference: string;
        specifications: string;
        files: ApprovedFile[];
    } | null;
    id: number;
    payload: ManualOrderFormData;
};

export type OrderDraftRow = {
    id: number;
    /** null enquanto o nome do cliente estiver por escrever. */
    customerName: string | null;
    itemsCount: number;
    totalCents: number;
    updatedAt: string | null;
};

/** Cartão do quadro de produção. */
export type ProductionCard = {
    id: number;
    orderId: number;
    orderNumber: string;
    customerName: string;
    productName: string;
    variantLabel: string | null;
    qty: number;
    productionStatus: string;
    personalization: { label: string; value: string }[];
    approvedFiles: ApprovedFile[];
    orderedAt: string | null;
    promisedOn: string | null;
    /** Estimativa da variante × quantidade; null quando não está preenchida. */
    estimatedMinutes: number | null;
    /** Hora `HH:MM` da última entrada em "A imprimir". */
    startedPrintingAt: string | null;
    /** Posição entre os artigos em produção da mesma encomenda, 1-based. */
    positionInOrder: number;
    totalInOrder: number;
    /** Todos os artigos em produção da encomenda já estão prontos. */
    orderReadyToShip: boolean;
};
