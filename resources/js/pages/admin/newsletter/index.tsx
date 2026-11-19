import { Head, Link } from '@inertiajs/react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { PageHeader } from '@/components/admin/page-header';
import { StatusBadge } from '@/components/admin/status-badge';
import { Button } from '@/components/ui/button';
import { create, edit } from '@/routes/admin/newsletter';
import { NEWSLETTER_STATUSES } from '@/types/newsletter';
import type { NewsletterRow } from '@/types/newsletter';

type Props = {
    newsletters: NewsletterRow[];
    confirmedCount: number;
    lastSentAt: string | null;
};

export default function NewsletterIndex({
    newsletters,
    confirmedCount,
    lastSentAt,
}: Props) {
    const columns: Column<NewsletterRow>[] = [
        {
            key: 'subject',
            header: 'Assunto',
            cell: (newsletter) => (
                <span className="font-medium">{newsletter.subject}</span>
            ),
        },
        {
            key: 'status',
            header: 'Estado',
            cell: (newsletter) => (
                <StatusBadge
                    value={
                        {
                            sent: 'active',
                            sending: 'pending',
                        }[newsletter.status] ?? 'draft'
                    }
                    label={
                        NEWSLETTER_STATUSES[newsletter.status] ??
                        newsletter.status
                    }
                />
            ),
        },
        {
            key: 'recipients',
            header: 'Enviados',
            className: 'tabular-nums',
            cell: (newsletter) =>
                newsletter.status === 'draft'
                    ? '—'
                    : `${newsletter.sentCount} / ${newsletter.recipientsCount}${newsletter.failedCount > 0 ? ` · ${newsletter.failedCount} falhados` : ''}`,
        },
        {
            key: 'date',
            header: 'Data',
            className: 'tabular-nums text-muted-foreground',
            cell: (newsletter) =>
                newsletter.finishedAt ?? newsletter.createdAt ?? '—',
        },
        {
            key: 'actions',
            header: '',
            className: 'text-right',
            cell: (newsletter) => (
                <Button variant="outline" size="sm" asChild>
                    <Link href={edit(newsletter.id)}>
                        {newsletter.status === 'draft' ? 'Editar' : 'Ver'}
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title="Newsletter" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Newsletter"
                    description={`${confirmedCount} ${confirmedCount === 1 ? 'pessoa inscrita' : 'pessoas inscritas'}. ${lastSentAt === null ? 'Ainda não saiu nenhuma.' : `A última saiu em ${lastSentAt}.`}`}
                >
                    <Button className="rounded-full" asChild>
                        <Link href={create()}>Nova newsletter</Link>
                    </Button>
                </PageHeader>

                <AdminTable
                    columns={columns}
                    rows={newsletters}
                    rowKey={(newsletter) => newsletter.id}
                    empty="Ainda não há newsletters."
                />
            </div>
        </>
    );
}
