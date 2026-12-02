import { Head } from '@inertiajs/react';
import { MarketingResults } from '@/components/admin/marketing-results';
import { NewsletterEditor } from '@/components/admin/newsletter/newsletter-editor';
import { PageHeader } from '@/components/admin/page-header';
import { label } from '@/lib/options';
import type { MarketingStats } from '@/types/marketing';
import { CAMPAIGN_TYPES, NEWSLETTER_STATUSES } from '@/types/newsletter';
import type {
    AudienceEstimate,
    CampaignLocaleOption,
    CampaignTypeOption,
    CategoryOption,
    DeliveryCounts,
    KnownMedia,
    KnownProducts,
    NewsletterDetail,
} from '@/types/newsletter';

type Props = {
    campaign: NewsletterDetail;
    types: CampaignTypeOption[];
    categories: CategoryOption[];
    /** As línguas que se podem escolher. */
    locales: CampaignLocaleOption[];
    /** Quantos recebem com o que está gravado; null depois de sair ou com um segmento que deixou de servir. */
    audience: AudienceEstimate | null;
    audienceError: string | null;
    knownProducts: KnownProducts;
    knownMedia: KnownMedia;
    delivery: DeliveryCounts | null;
    /** Cliques e compras; null enquanto a campanha não saiu. */
    stats: MarketingStats | null;
    clickTracking: boolean;
};

export default function NewsletterEdit({
    campaign,
    types,
    categories,
    locales,
    audience,
    audienceError,
    knownProducts,
    knownMedia,
    delivery,
    stats,
    clickTracking,
}: Props) {
    return (
        <>
            <Head title={`Campanha: ${campaign.subject}`} />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title={campaign.subject}
                    description={`${label(CAMPAIGN_TYPES, campaign.type)} · ${
                        NEWSLETTER_STATUSES[campaign.status] ?? campaign.status
                    }`}
                />
                {stats !== null && (
                    <p className="text-sm text-muted-foreground">
                        Resultados:{' '}
                        <MarketingResults
                            stats={stats}
                            clickTracking={clickTracking}
                            className="font-medium text-foreground tabular-nums"
                        />
                    </p>
                )}
                <NewsletterEditor
                    key={campaign.id}
                    newsletter={campaign}
                    types={types}
                    categories={categories}
                    locales={locales}
                    audience={audience}
                    audienceError={audienceError}
                    knownProducts={knownProducts}
                    knownMedia={knownMedia}
                    delivery={delivery}
                />
            </div>
        </>
    );
}
