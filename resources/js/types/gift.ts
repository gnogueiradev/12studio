/** O estado de uma campanha de brinde (GiftCampaign::state). */
export type GiftCampaignState = 'off' | 'scheduled' | 'running' | 'ended';

/** Uma linha da lista de campanhas (GiftCampaignController::index). */
export type GiftCampaignRow = {
    id: number;
    name: string;
    /** Hora de Lisboa, "AAAA-MM-DD HH:MM". */
    startsAt: string;
    endsAt: string;
    state: GiftCampaignState;
    isActive: boolean;
    tiers: number;
    delivered: number;
};

/** Uma variante que se pode oferecer: "Produto — cor · material". */
export type GiftVariantOption = {
    id: number;
    label: string;
    archived: boolean;
};

/** Uma variante que hoje não seria oferecida, e porquê (razão do Buyable). */
export type GiftUnavailable = {
    tier_min_cents: number;
    variant_id: number;
    label: string;
    reason: string;
};

/** O formulário (SaveGiftCampaignRequest). Datas no formato do datetime-local. */
export type GiftCampaignFormData = {
    name: string;
    starts_at: string;
    ends_at: string;
    is_active: boolean;
    tiers: { min: string; variant_ids: number[] }[];
};

export type GiftCampaignDetail = {
    id: number;
    name: string;
    startsAt: string;
    endsAt: string;
    isActive: boolean;
    state: GiftCampaignState;
    delivered: number;
    tiers: { min: string; variantIds: number[] }[];
};

export const GIFT_STATES: Record<GiftCampaignState, string> = {
    off: 'Desligada',
    scheduled: 'Agendada',
    running: 'Em vigor',
    ended: 'Terminada',
};
