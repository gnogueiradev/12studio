import { Head, useForm } from '@inertiajs/react';
import { GiftCampaignForm } from '@/components/admin/gift-campaign-form';
import { PageHeader } from '@/components/admin/page-header';
import { index, store } from '@/routes/admin/brindes';
import type { GiftCampaignFormData, GiftVariantOption } from '@/types/gift';

type Props = {
    variantOptions: GiftVariantOption[];
};

export default function GiftCampaignsCreate({ variantOptions }: Props) {
    const form = useForm<GiftCampaignFormData>({
        name: '',
        starts_at: '',
        ends_at: '',
        is_active: false,
        tiers: [{ min: '', variant_ids: [] }],
    });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(store().url);
    };

    return (
        <>
            <Head title="Nova campanha de brinde" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <PageHeader title="Nova campanha de brinde" />
                <GiftCampaignForm
                    form={form}
                    variantOptions={variantOptions}
                    onSubmit={submit}
                    submitLabel="Criar campanha"
                />
            </div>
        </>
    );
}

GiftCampaignsCreate.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Brindes', href: index() },
        { title: 'Nova', href: '#' },
    ],
};
