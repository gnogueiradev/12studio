import { Link } from '@inertiajs/react';
import { Star } from 'lucide-react';
import { useT } from '@/lib/i18n';

export type PublicReviews = {
    data: { id: number; rating: number; comment: string | null }[];
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

export function ProductReviews({ reviews }: { reviews: PublicReviews }) {
    const t = useT();

    return (
        <section
            id="avaliacoes"
            className="mx-auto w-full max-w-5xl space-y-4 px-4 py-8"
            aria-labelledby="product-reviews"
        >
            <h2 id="product-reviews" className="text-xl font-semibold">
                {t('reviews.title')} ({reviews.total})
            </h2>
            <ul className="divide-y rounded-lg border">
                {reviews.data.map((review) => (
                    <li key={review.id} className="space-y-1 p-4">
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <span className="inline-flex items-center gap-1 font-medium">
                                <Star
                                    aria-hidden="true"
                                    className="size-4 fill-current"
                                />
                                {review.rating}/5
                            </span>
                            <span className="text-muted-foreground">
                                {t('reviews.verified')}
                            </span>
                        </div>
                        {review.comment && (
                            <p className="text-sm [overflow-wrap:anywhere] whitespace-pre-wrap">
                                {review.comment}
                            </p>
                        )}
                    </li>
                ))}
            </ul>
            <nav className="flex gap-4 text-sm" aria-label={t('reviews.title')}>
                {reviews.prev_page_url && (
                    <Link
                        href={reviews.prev_page_url + '#avaliacoes'}
                        className="underline underline-offset-4"
                    >
                        {t('reviews.previous')}
                    </Link>
                )}
                {reviews.next_page_url && (
                    <Link
                        href={reviews.next_page_url + '#avaliacoes'}
                        className="underline underline-offset-4"
                    >
                        {t('reviews.next')}
                    </Link>
                )}
            </nav>
        </section>
    );
}
