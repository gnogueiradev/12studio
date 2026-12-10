import { Head, useForm } from '@inertiajs/react';
import { GiftCampaignForm } from '@/components/admin/gift-campaign-form';
import { PageHeader } from '@/components/admin/page-header';
import { index, update } from '@/routes/admin/brindes';
import type {
    GiftCampaignDetail,
    GiftCampaignFormData,
    GiftUnavailable,
    GiftVariantOption,
} from '@/types/gift';
import { GIFT_STATES } from '@/types/gift';

type Props = {
    campaign: GiftCampaignDetail;
    unavailable: GiftUnavailable[];
    variantOptions: GiftVariantOption[];
};

export default function GiftCampaignsEdit({
    campaign,
    unavailable,
    variantOptions,
}: Props) {
    const form = useForm<GiftCampaignFormData>({
        name: campaign.name,
        starts_at: campaign.startsAt,
        ends_at: campaign.endsAt,
        is_active: campaign.isActive,
        tiers: campaign.tiers.map((tier) => ({
            min: tier.min,
            variant_ids: tier.variantIds,
        })),
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.patch(update(campaign.id).url, { preserveScroll: true });
    };

    return (
        <>
            <Head title={`Editar ${campaign.name}`} />
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <PageHeader
                    title={campaign.name}
                    description={`${GIFT_STATES[campaign.state]} · ${campaign.delivered} ${campaign.delivered === 1 ? 'brinde entregue' : 'brindes entregues'}.`}
                />
                <GiftCampaignForm
                    form={form}
                    variantOptions={variantOptions}
                    unavailable={unavailable}
                    onSubmit={submit}
                    submitLabel="Guardar alterações"
                />
            </div>
        </>
    );
}

GiftCampaignsEdit.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Brindes', href: index() },
        { title: 'Editar', href: '#' },
    ],
};
