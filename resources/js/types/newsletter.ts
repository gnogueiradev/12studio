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

export type NewsletterSection =
    | HeadingSection
    | TextSection
    | ImageSection
    | ButtonSection
    | ProductsSection
    | CouponSection
    | DividerSection;

export type SectionType = NewsletterSection['type'];

export const MAX_SECTIONS = 30;
export const MAX_PRODUCTS = 6;
export const MAX_COUPON_TEXT = 200;
export const MAX_TEMPLATE_NAME = 80;

export const SECTION_TYPES: { value: SectionType; label: string }[] = [
    { value: 'heading', label: 'Título' },
    { value: 'text', label: 'Texto' },
    { value: 'image', label: 'Imagem' },
    { value: 'button', label: 'Botão' },
    { value: 'products', label: 'Produtos' },
    { value: 'coupon', label: 'Cupão' },
    { value: 'divider', label: 'Divisor' },
];

export const NEWSLETTER_STATUSES: Record<string, string> = {
    draft: 'Rascunho',
    sending: 'A enviar',
    sent: 'Enviada',
};

export type NewsletterRow = {
    id: number;
    subject: string;
    status: string;
    recipientsCount: number;
    sentCount: number;
    failedCount: number;
    unknownCount: number;
    createdAt: string | null;
    finishedAt: string | null;
};

export type NewsletterDetail = {
    id: number;
    subject: string;
    preheader: string | null;
    sections: NewsletterSection[];
    status: string;
    editable: boolean;
    startedAt: string | null;
    finishedAt: string | null;
};

/** Os emails de um envio, por estado, contados agora. */
export type DeliveryCounts = {
    recipients: number;
    /** À espera ou a sair. */
    pending: number;
    /** Dos `pending`, os que esperam pelas 09:00 (horas de silêncio ou limite diário). */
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
};

/** Um modelo de newsletter guardado (EmailTemplate do tipo `blocks`). */
export type NewsletterTemplateOption = { id: number; name: string };

export type NewsletterTemplateDetail = NewsletterTemplateOption & {
    subject: string | null;
    preheader: string | null;
    sections: NewsletterSection[];
};

export type KnownProducts = Record<number, ProductOption>;
export type KnownMedia = Record<number, MediaItem>;
