import { Head, Link } from '@inertiajs/react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { PageHeader } from '@/components/admin/page-header';
import { StatusBadge } from '@/components/admin/status-badge';
import type { Tone } from '@/components/admin/status-badge';
import { Button } from '@/components/ui/button';
import { cn } from '@/lib/utils';
import { create, edit, index } from '@/routes/admin/brindes';
import type { GiftCampaignRow, GiftCampaignState } from '@/types/gift';
import { GIFT_STATES } from '@/types/gift';

type Props = {
    campaigns: GiftCampaignRow[];
};

const STATE_TONES: Record<GiftCampaignState, Tone> = {
    running: 'success',
    scheduled: 'info',
    ended: 'neutral',
    off: 'neutral',
};

export default function GiftCampaignsIndex({ campaigns }: Props) {
    const columns: Column<GiftCampaignRow>[] = [
        {
            key: 'name',
            header: 'Campanha',
            cell: (campaign) => (
                <span className="font-medium">{campaign.name}</span>
            ),
        },
        {
            key: 'dates',
            header: 'Datas (Lisboa)',
            className: 'tabular-nums text-muted-foreground',
            cell: (campaign) => `${campaign.startsAt} → ${campaign.endsAt}`,
        },
        {
            key: 'tiers',
            header: 'Escalões',
            className: 'tabular-nums',
            cell: (campaign) => campaign.tiers,
        },
        {
            key: 'delivered',
            header: 'Brindes entregues',
            className: 'tabular-nums',
            cell: (campaign) => campaign.delivered,
        },
        {
            key: 'state',
            header: 'Estado',
            cell: (campaign) => (
                <StatusBadge
                    value={campaign.state}
                    tone={STATE_TONES[campaign.state]}
                    label={GIFT_STATES[campaign.state]}
                />
            ),
        },
        {
            key: 'actions',
            header: '',
            className: 'text-right',
            cell: (campaign) => (
                <Button variant="outline" size="sm" asChild>
                    <Link href={edit(campaign.id)}>Editar</Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title="Brindes" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Brindes"
                    description="Campanhas com datas: acima de um valor de compra na loja online, o cliente leva um brinde. Só uma pode estar em vigor de cada vez. Uma campanha não se apaga, desliga-se."
                >
                    <Button className="rounded-full" asChild>
                        <Link href={create()}>Nova campanha</Link>
                    </Button>
                </PageHeader>

                <AdminTable
                    columns={columns}
                    rows={campaigns}
                    rowKey={(campaign) => campaign.id}
                    rowClassName={(campaign) =>
                        cn(
                            (campaign.state === 'off' ||
                                campaign.state === 'ended') &&
                                'opacity-60',
                        )
                    }
                    empty="Nenhuma campanha de brinde."
                />
            </div>
        </>
    );
}

GiftCampaignsIndex.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Brindes', href: index() },
    ],
};
