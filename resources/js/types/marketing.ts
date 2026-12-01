/**
 * Uma linha da lista de contactos (`App\Marketing\ContactRow`). A `key` é a
 * chave cifrada da ficha: o email nunca vai num URL.
 */
export type ContactRow = {
    key: string;
    email: string;
    /** O da conta; sem conta, o da encomenda paga mais recente. */
    name: string | null;
    /** Inscrição na newsletter confirmada. */
    subscribed: boolean;
    /** Na base do "cliente" (`App\Customers\CustomerBase`). */
    inCustomerBase: boolean;
    /** O motivo mais forte da supressão, ou null. */
    suppression: string | null;
    /** Só as pagas, nem canceladas nem reembolsadas. */
    ordersCount: number;
    /** Idem: o total das encomendas pagas. */
    totalCents: number;
    lastOrderAt: string | null;
    /** "09 ago", já formatado pelo servidor. */
    lastOrderAtShort: string | null;
};

/** `''` sem filtro; `'1'` só os que sim; `'0'` só os que não. */
export type ContactFlagFilter = '' | '1' | '0';

export type ContactFilters = {
    q: string;
    subscribed: ContactFlagFilter;
    in_customer_base: ContactFlagFilter;
    suppressed: ContactFlagFilter;
};

export type ContactDetail = ContactRow & {
    /** A conta de cliente com este email, se houver. */
    account: { id: number; name: string; createdAt: string | null } | null;
};

/** A inscrição na newsletter, com a prova do consentimento. */
export type ContactSubscription = {
    status: string;
    source: string;
    consentVersion: number;
    confirmedAt: string | null;
    unsubscribedAt: string | null;
    createdAt: string | null;
};

/** Uma encomenda do email, de qualquer estado. */
export type ContactOrder = {
    id: number;
    orderNumber: string;
    status: string;
    paymentStatus: string;
    totalCents: number;
    createdAt: string | null;
};

/** Uma linha da caixa de saída (`outbound_emails`). */
export type ContactEmail = {
    id: number;
    family: string;
    kind: string;
    status: string;
    /** Porque não saiu de propósito (`App\Email\GateDecision::REASON_*`). */
    skipReason: string | null;
    /** O erro de uma falha. */
    problem: string | null;
    createdAt: string | null;
    sentAt: string | null;
};

export type ContactNote = {
    id: number;
    body: string;
    /** Null quando a conta do autor saiu. */
    author: string | null;
    createdAt: string | null;
};

export const MAX_NOTE_LENGTH = 2000;

export const SUPPRESSION_REASONS = [
    { value: 'hard_bounce', label: 'Bounce' },
    { value: 'complaint', label: 'Queixa de spam' },
    { value: 'manual', label: 'Manual' },
    { value: 'erasure', label: 'Apagamento (RGPD)' },
] as const;

export const SUBSCRIPTION_STATUSES = [
    { value: 'pending', label: 'Por confirmar' },
    { value: 'confirmed', label: 'Confirmada' },
    { value: 'unsubscribed', label: 'Saiu' },
] as const;

export const SUBSCRIPTION_SOURCES = [
    { value: 'login_link', label: 'Link de entrada' },
    { value: 'google', label: 'Google' },
    { value: 'purchase', label: 'Compra' },
    { value: 'account', label: 'Conta' },
    { value: 'waitlist', label: 'Lista de espera' },
] as const;

export const EMAIL_FAMILIES = [
    { value: 'transactional', label: 'Transacional' },
    { value: 'request', label: 'Pedido' },
    { value: 'customer', label: 'Cliente' },
    { value: 'marketing', label: 'Marketing' },
    { value: 'internal', label: 'Interno' },
] as const;

export const EMAIL_STATUSES = [
    { value: 'queued', label: 'Na fila' },
    { value: 'sending', label: 'A enviar' },
    { value: 'sent', label: 'Enviado' },
    { value: 'failed', label: 'Falhou' },
    { value: 'unknown', label: 'Desconhecido' },
    { value: 'skipped', label: 'Não saiu' },
] as const;

export const SKIP_REASONS = [
    { value: 'suppressed', label: 'Endereço suprimido' },
    { value: 'no_consent', label: 'Sem consentimento' },
    { value: 'no_customer_base', label: 'Fora da base de clientes' },
    { value: 'quiet_hours', label: 'Horas de silêncio' },
    { value: 'daily_cap', label: 'Limite diário' },
] as const;
