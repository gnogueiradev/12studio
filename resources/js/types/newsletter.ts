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

export type NewsletterSection =
    | HeadingSection
    | TextSection
    | ImageSection
    | ButtonSection
    | ProductsSection;

export type SectionType = NewsletterSection['type'];

export const MAX_SECTIONS = 30;
export const MAX_PRODUCTS = 6;

export const SECTION_TYPES: { value: SectionType; label: string }[] = [
    { value: 'heading', label: 'Título' },
    { value: 'text', label: 'Texto' },
    { value: 'image', label: 'Imagem' },
    { value: 'button', label: 'Botão' },
    { value: 'products', label: 'Produtos' },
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
};

export type NewsletterFormData = {
    subject: string;
    preheader: string;
    sections: NewsletterSection[];
};

export type KnownProducts = Record<number, ProductOption>;
export type KnownMedia = Record<number, MediaItem>;
