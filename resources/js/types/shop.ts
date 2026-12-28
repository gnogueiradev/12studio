/** Uma linha do carrinho (CartPresenter), já no idioma da página. */
export type CartLine = {
    id: number;
    variantId: number;
    name: string;
    label: string | null;
    href: string;
    image: string | null;
    qty: number;
    maxQty: number | null;
    unitCents: number;
    surchargeCents: number;
    lineCents: number;
    personalization: { label: string; value: string }[];
    /** O que o "Corrigir" da linha abre; null quando não há o que editar. */
    personalizationEdit: {
        fields: PersonalizationField[];
        values: Record<string, string>;
    } | null;
    mode: 'in_stock' | 'made_to_order' | null;
    leadDays: [number, number] | null;
    problem: 'not_for_sale' | 'custom' | 'sold_out' | 'over_stock' | null;
    /** O brinde de uma campanha: a 0 €, sem quantidade nem remover. */
    isGift: boolean;
};

/** Um campo de personalização, como a página do produto o mostra. */
export type PersonalizationField = {
    key: string;
    label: string;
    type: 'text' | 'number' | 'choice' | 'note';
    required: boolean;
    maxLength: number | null;
    /** Só na escolha: o `value` é o que se grava, o `label` o que se mostra. */
    /** O `hex` vem quando a opção tem o nome de uma cor da loja. */
    options?: { value: string; label: string; hex?: string | null }[];
    /**
     * Só na página do produto: as variantes que pedem este campo (as cores do
     * conjunto não se pedem na peça sozinha). Null ou ausente = todas.
     */
    variantIds?: number[] | null;
};

/** O brinde da campanha em vigor (CartPresenter::gift). */
export type CartGift = {
    /** O escalão atingido; null se ainda nenhum. */
    tierMinCents: number | null;
    nextTierMinCents: number | null;
    missingCents: number;
    needsChoice: boolean;
    chosenVariantId: number | null;
    /** O que o cliente já escreveu no brinde escolhido, por chave do campo. */
    chosenPersonalization: Record<string, string> | null;
    line: CartLine | null;
    options: {
        variantId: number;
        name: string;
        label: string | null;
        image: string | null;
        personalization: {
            fields: PersonalizationField[];
            surcharge: number | null;
        } | null;
    }[];
};

/** O carrinho feito conta (CartPresenter::make). Valores em cêntimos. */
export type CartData = {
    lines: CartLine[];
    count: number;
    subtotalCents: number;
    discountCents: number;
    shippingCents: number;
    totalCents: number;
    freeShippingLeftCents: number;
    promo: {
        code: string;
        status: 'applied' | 'pending_email' | 'refused';
        message: string | null;
    } | null;
    /** O código deixa o total abaixo de 0,50 €: não se usa na loja. */
    belowMinimum: boolean;
    canCheckout: boolean;
    gift: CartGift | null;
};

/**
 * A compra no /compra/{token} (PurchaseController). Nunca leva dados pessoais:
 * o link pode ser partilhado.
 */
export type PurchaseData = {
    state: 'confirming' | 'paid' | 'awaiting_payment' | 'expired' | 'closed';
    number: string | null;
    lines: {
        name: string;
        label: string | null;
        qty: number;
        lineCents: number;
        isGift: boolean;
    }[];
    subtotalCents: number;
    discountCents: number;
    shippingCents: number;
    totalCents: number;
    leadDays: [number, number] | null;
    /** `hand`: entrega em mão em Gaia, a combinar. */
    delivery: 'hand' | 'post';
    contactPreference: string | null;
    canSaveAccount: boolean;
    /** A referência por pagar, enquanto ainda serve. */
    multibanco: {
        entity: string;
        reference: string;
        expiresAt: string;
        voucherUrl: string | null;
    } | null;
    /** Paga, com email válido e sem estar inscrito na newsletter. */
    canJoinNewsletter: boolean;
};

/**
 * O que o "Pagar" do /finalizar envia (StartCheckoutRequest). O país não vai:
 * é sempre Portugal. O total é só o que o cliente viu — o servidor recusa
 * cobrar outro.
 */
export type DeliveryChoice = 'post' | 'hand';

export type ContactPreference = 'phone' | 'whatsapp' | 'email';

/** A entrega em mão que o /finalizar oferece (null = desligada). */
export type HandDeliveryData = {
    postalCodes: string[];
    /** O que custa o correio, para o texto de recurso. */
    shippingCents: number;
    /** O mínimo que o Stripe cobra: sem portes, um código pode ficar abaixo. */
    minimumCents: number;
    /** A partir de que subtotal o correio é grátis, para o rótulo do correio. */
    freeAboveCents: number;
} | null;

export type CheckoutFormData = {
    name: string;
    email: string;
    phone: string;
    nif: string;
    line1: string;
    line2: string;
    postal_code: string;
    city: string;
    terms: boolean;
    expected_total_cents: number;
    /** O brinde que o resumo mostrava (0 = nenhum). */
    expected_gift_variant_id: number;
    /** Entrega em mão em Gaia ou correio; o contacto só conta na mão. */
    delivery: DeliveryChoice;
    contact_preference: ContactPreference | '';
};

/**
 * A caixa de novidades, ofertas e lembretes, no 1.º passo do /finalizar.
 * Sem `offered`, a caixa não aparece e vai sempre `false`.
 */
export type CheckoutReminder = {
    offered: boolean;
    checked: boolean;
};

/** O que o 1.º passo manda para /finalizar/email. */
export type CheckoutEmailPayload = {
    email: string;
    reminder: boolean;
};

/** O seguimento de uma encomenda; o link só vem se for http(s). */
export type AccountTracking = {
    number: string | null;
    url: string | null;
} | null;

/** A conta no /conta (CustomerAccountController::show). */
export type AccountData = {
    name: string;
    email: string;
    phone: string;
    nif: string;
    line1: string;
    line2: string;
    postalCode: string;
    city: string;
    /** O interruptor das ofertas: ligado = recebe. */
    offers: boolean;
    /** O interruptor da newsletter mensal: ligado = inscrito. */
    newsletter: boolean;
};

/** Uma linha da lista de encomendas da conta. */
export type AccountOrderSummary = {
    number: string;
    date: string | null;
    totalCents: number;
    status: string;
    delivery: 'hand' | 'post';
    tracking: AccountTracking;
};

/** Uma encomenda da conta (CustomerAccountController::order). */
export type AccountOrder = {
    number: string;
    date: string | null;
    status: string;
    delivery: 'hand' | 'post';
    contactPreference: string | null;
    tracking: AccountTracking;
    shippingOffer: { url: string; amountCents: number } | null;
    lines: {
        name: string;
        label: string | null;
        qty: number;
        lineCents: number;
        isGift: boolean;
        personalization: { label: string; value: string }[];
    }[];
    address: string[] | null;
    subtotalCents: number;
    discountCents: number;
    shippingCents: number;
    totalCents: number;
    canReorder: boolean;
    reviewUrl: string | null;
    /** O link assinado do PDF da fatura, quando já foi carregado. */
    invoiceUrl: string | null;
};
