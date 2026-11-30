import { Head } from '@inertiajs/react';
import { NewsletterEditor } from '@/components/admin/newsletter/newsletter-editor';
import { PageHeader } from '@/components/admin/page-header';
import { NEWSLETTER_STATUSES } from '@/types/newsletter';
import type {
    DeliveryCounts,
    KnownMedia,
    KnownProducts,
    NewsletterDetail,
} from '@/types/newsletter';

type Props = {
    newsletter: NewsletterDetail;
    knownProducts: KnownProducts;
    knownMedia: KnownMedia;
    confirmedCount: number;
    delivery: DeliveryCounts | null;
};

export default function NewsletterEdit({
    newsletter,
    knownProducts,
    knownMedia,
    confirmedCount,
    delivery,
}: Props) {
    return (
        <>
            <Head title={`Newsletter: ${newsletter.subject}`} />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title={newsletter.subject}
                    description={
                        NEWSLETTER_STATUSES[newsletter.status] ??
                        newsletter.status
                    }
                />
                <NewsletterEditor
                    key={newsletter.id}
                    newsletter={newsletter}
                    knownProducts={knownProducts}
                    knownMedia={knownMedia}
                    confirmedCount={confirmedCount}
                    delivery={delivery}
                />
            </div>
        </>
    );
}
