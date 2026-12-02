import { Head } from '@inertiajs/react';
import { NewsletterEditor } from '@/components/admin/newsletter/newsletter-editor';
import { PageHeader } from '@/components/admin/page-header';
import { label } from '@/lib/options';
import { CAMPAIGN_TYPES, NEWSLETTER_STATUSES } from '@/types/newsletter';
import type {
    AudienceEstimate,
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
    /** Quantos recebem com o que está gravado; null depois de sair ou com um segmento que deixou de servir. */
    audience: AudienceEstimate | null;
    audienceError: string | null;
    knownProducts: KnownProducts;
    knownMedia: KnownMedia;
    confirmedCount: number;
    delivery: DeliveryCounts | null;
};

export default function NewsletterEdit({
    campaign,
    types,
    categories,
    audience,
    audienceError,
    knownProducts,
    knownMedia,
    delivery,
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
                <NewsletterEditor
                    key={campaign.id}
                    newsletter={campaign}
                    types={types}
                    categories={categories}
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
