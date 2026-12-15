import type { Option } from '@/lib/options';

/** A faixa de aviso do topo da montra (StoreSettings::KEY_ANNOUNCEMENT). */
export type AnnouncementForm = {
    enabled: boolean;
    /** Por idioma; todos presentes, vazios quando não há texto. */
    text: Record<string, string>;
    /** Um caminho da montra ("/envios-e-devolucoes"), https://… ou vazio. */
    link: string;
};

/** As ofertas para voltar a comprar (StoreSettings::KEY_OFFERS). */
export type OffersForm = {
    enabled: boolean;
    percent: number;
    days_after_shipping: number;
    valid_days: number;
    reminder_days: number;
};

/** A entrega em mão em Gaia (StoreSettings::KEY_HAND_DELIVERY). */
export type HandDeliveryForm = {
    enabled: boolean;
    /** De 4 dígitos (todo o prefixo) ou de 7 ("4400-123"). */
    postal_codes: string[];
};

/** O formulário inteiro do StoreSettings::toForm(). */
export type StoreForm = {
    open: boolean;
    shop: string;
    contact_email: string;
    phone: string;
    address: string;
    opening_hours: string;
    response_hours: number | null;
    social: Record<string, string>;
    locales: string[];
    announcement: AnnouncementForm;
    offers: OffersForm;
    hand_delivery: HandDeliveryForm;
};

/**
 * As props das três páginas da montra nas Definições (Estado, Montra,
 * Promoções). Vêm todas do mesmo StoreSettingsController, porque gravam todas
 * pelo mesmo pedido: cada uma envia só a sua parte, com a `section`, e o
 * pedido completa o resto com o que está gravado.
 */
export type StoreSettingsProps = {
    store: StoreForm;
    networks: Option[];
    languages: (Option & { locked: boolean })[];
    /** ShopGate::ready(): Stripe e segredo do webhook configurados. */
    shopReady: boolean;
    /** ShopGate::testMode(): produção com uma chave de teste do Stripe. */
    shopTestMode: boolean;
};
