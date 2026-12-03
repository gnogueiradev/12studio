import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { MarketingResults } from '@/components/admin/marketing-results';
import { PageHeader } from '@/components/admin/page-header';
import { StatusBadge } from '@/components/admin/status-badge';
import type { Tone } from '@/components/admin/status-badge';
import { Button } from '@/components/ui/button';
import { label } from '@/lib/options';
import { create, destroy, edit } from '@/routes/admin/newsletter';
import { CAMPAIGN_TYPES, NEWSLETTER_STATUSES } from '@/types/newsletter';
import type { NewsletterRow } from '@/types/newsletter';

type Props = {
    newsletters: NewsletterRow[];
    confirmedCount: number;
    lastSentAt: string | null;
    clickTracking: boolean;
};

const STATUS_TONES: Record<string, Tone> = {
    draft: 'neutral',
    scheduled: 'info',
    sending: 'warning',
    sent: 'success',
    cancelled: 'neutral',
};

/** Ainda sem envio: rascunho, agendada ou cancelada antes de sair. */
const NOT_SENT = ['draft', 'scheduled', 'cancelled'];

/** Nunca arrancaram, por isso não têm envios: apagam-se. Uma agendada cancela-se primeiro. */
const DELETABLE = ['draft', 'cancelled'];

export default function NewsletterIndex({
    newsletters,
    confirmedCount,
    lastSentAt,
    clickTracking,
}: Props) {
    const [deleting, setDeleting] = useState<NewsletterRow | null>(null);
    const [processing, setProcessing] = useState(false);

    const confirmDelete = () => {
        if (deleting === null) {
            return;
        }

        setProcessing(true);
        router.delete(destroy(deleting.id).url, {
            preserveScroll: true,
            onFinish: () => {
                setProcessing(false);
                setDeleting(null);
            },
        });
    };

    const columns: Column<NewsletterRow>[] = [
        {
            key: 'subject',
            header: 'Assunto',
            cell: (newsletter) => (
                <span className="font-medium">{newsletter.subject}</span>
            ),
        },
        {
            key: 'type',
            header: 'Tipo',
            className: 'text-muted-foreground',
            cell: (newsletter) => label(CAMPAIGN_TYPES, newsletter.type),
        },
        {
            key: 'language',
            header: 'Língua',
            className: 'text-muted-foreground',
            cell: (newsletter) => newsletter.language,
        },
        {
            key: 'status',
            header: 'Estado',
            cell: (newsletter) => (
                <StatusBadge
                    value={newsletter.status}
                    tone={STATUS_TONES[newsletter.status] ?? 'neutral'}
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
                NOT_SENT.includes(newsletter.status) &&
                newsletter.startedAt === null
                    ? '—'
                    : `${newsletter.sentCount} / ${newsletter.recipientsCount}${newsletter.failedCount > 0 ? ` · ${newsletter.failedCount} falhados` : ''}`,
        },
        {
            key: 'results',
            header: 'Resultados',
            className: 'tabular-nums',
            cell: (newsletter) =>
                newsletter.stats === null ? (
                    '—'
                ) : (
                    <MarketingResults
                        stats={newsletter.stats}
                        clickTracking={clickTracking}
                    />
                ),
        },
        {
            key: 'date',
            header: 'Data',
            className: 'tabular-nums text-muted-foreground',
            cell: (newsletter) =>
                newsletter.status === 'scheduled' &&
                newsletter.scheduledAt !== null
                    ? `Agendada para ${newsletter.scheduledAt}`
                    : (newsletter.finishedAt ?? newsletter.createdAt ?? '—'),
        },
        {
            key: 'actions',
            header: '',
            className: 'text-right',
            cell: (newsletter) => (
                <div className="flex justify-end gap-2">
                    {/* Uma parada a meio (com emails já enviados) fica com o histórico. */}
                    {DELETABLE.includes(newsletter.status) &&
                        newsletter.startedAt === null && (
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => setDeleting(newsletter)}
                            >
                                Apagar
                            </Button>
                        )}
                    <Button variant="outline" size="sm" asChild>
                        <Link href={edit(newsletter.id)}>
                            {['draft', 'scheduled'].includes(newsletter.status)
                                ? 'Editar'
                                : 'Ver'}
                        </Link>
                    </Button>
                </div>
            ),
        },
    ];

    return (
        <>
            <Head title="Campanhas" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Campanhas"
                    description={`${confirmedCount} ${confirmedCount === 1 ? 'pessoa inscrita' : 'pessoas inscritas'} na newsletter. ${lastSentAt === null ? 'Ainda não saiu nenhuma campanha.' : `A última saiu em ${lastSentAt}.`}`}
                >
                    <Button className="rounded-full" asChild>
                        <Link href={create()}>Nova campanha</Link>
                    </Button>
                </PageHeader>

                <AdminTable
                    columns={columns}
                    rows={newsletters}
                    rowKey={(newsletter) => newsletter.id}
                    empty="Ainda não há campanhas."
                />

                <ConfirmDialog
                    open={deleting !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setDeleting(null);
                        }
                    }}
                    title="Apagar esta campanha?"
                    description={
                        <p>
                            "{deleting?.subject}" desaparece da lista. Não se
                            pode desfazer.
                        </p>
                    }
                    confirmLabel="Apagar"
                    destructive
                    processing={processing}
                    onConfirm={confirmDelete}
                />
            </div>
        </>
    );
}
