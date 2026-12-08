import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Panel } from '@/components/admin/panel';
import { Button } from '@/components/ui/button';
import { index, update } from '@/routes/admin/avaliacoes';
import type { Paginated } from '@/types/pagination';

const statuses = {
    pending: 'Pendentes',
    approved: 'Publicadas',
    rejected: 'Recusadas',
};

type Status = keyof typeof statuses;
type Review = {
    id: number;
    product: string;
    orderUrl: string;
    rating: number;
    comment: string | null;
};

export default function Reviews({
    status,
    reviews,
}: {
    status: Status;
    reviews: Paginated<Review>;
}) {
    const [busy, setBusy] = useState<number | null>(null);

    function moderate(review: Review, next: 'approved' | 'rejected') {
        setBusy(review.id);
        router.patch(
            update(review.id).url,
            { status: next, expected_status: status },
            {
                preserveScroll: true,
                onFinish: () => setBusy(null),
            },
        );
    }

    return (
        <div className="space-y-4 p-4">
            <Head title="Avaliações de produtos" />
            <PageHeader title="Avaliações de produtos" />
            <nav
                aria-label="Estado das avaliações"
                className="flex flex-wrap gap-2"
            >
                {(Object.keys(statuses) as Status[]).map((state) => (
                    <Button
                        key={state}
                        asChild
                        variant={status === state ? 'default' : 'outline'}
                    >
                        <Link
                            href={index({ query: { estado: state } })}
                            aria-current={status === state ? 'page' : undefined}
                        >
                            {statuses[state]}
                        </Link>
                    </Button>
                ))}
            </nav>
            <Panel title={statuses[status]}>
                {reviews.data.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        Sem avaliações neste estado.
                    </p>
                )}
                <ul className="divide-y">
                    {reviews.data.map((review) => (
                        <li key={review.id} className="space-y-2 py-3">
                            <div className="flex flex-wrap justify-between gap-2">
                                <p className="font-medium">
                                    {review.product} · {review.rating}/5
                                </p>
                                <Link
                                    href={review.orderUrl}
                                    className="text-sm underline underline-offset-4"
                                >
                                    Abrir encomenda
                                </Link>
                            </div>
                            {review.comment && (
                                <p className="text-sm [overflow-wrap:anywhere] whitespace-pre-wrap">
                                    {review.comment}
                                </p>
                            )}
                            <div className="flex flex-wrap gap-2">
                                {status !== 'approved' && (
                                    <Button
                                        size="sm"
                                        disabled={busy !== null}
                                        onClick={() =>
                                            moderate(review, 'approved')
                                        }
                                    >
                                        Publicar
                                    </Button>
                                )}
                                {status !== 'rejected' && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy !== null}
                                        onClick={() =>
                                            moderate(review, 'rejected')
                                        }
                                    >
                                        {status === 'approved'
                                            ? 'Retirar da loja'
                                            : 'Recusar'}
                                    </Button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
                <Pagination page={reviews} noun="avaliações" />
            </Panel>
        </div>
    );
}
