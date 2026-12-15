import { Head, Link, router, usePage } from '@inertiajs/react';
import { ExternalLink, Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { StatusBadge } from '@/components/admin/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { EMAIL_STATUS_TONES } from '@/lib/email-status';
import { label } from '@/lib/options';
import { show as contactShow } from '@/routes/admin/marketing/contacts';
import { index } from '@/routes/admin/marketing/emails';
import type {
    SentEmailDetail,
    SentEmailFilters,
    SentEmailRow,
    SentEmailSources,
} from '@/types/marketing';
import {
    EMAIL_FAMILIES,
    EMAIL_KINDS,
    EMAIL_LOCALES,
    EMAIL_STATUSES,
    SKIP_REASONS,
    SUPPRESSION_REASONS,
} from '@/types/marketing';
import type { Paginated } from '@/types/pagination';

type Props = {
    emails: Paginated<SentEmailRow>;
    filters: SentEmailFilters;
    sources: SentEmailSources;
    /** Sem a medição de cliques ligada, a coluna não aparece. */
    clickTracking: boolean;
    /** O email de `?ver={id}`; null sem ele. */
    detail: SentEmailDetail | null;
};

// O Radix Select não aceita value="" — sentinela para "sem filtro".
const ALL = 'all';

/** Tempo de silêncio antes de a pesquisa ir ao servidor. */
const SEARCH_DEBOUNCE_MS = 350;

/** A família interna nunca aparece nesta página. */
const FAMILIES = EMAIL_FAMILIES.filter((family) => family.value !== 'internal');

/** Filtros vazios saem da query string em vez de irem como `?q=`. */
function visit(filters: SentEmailFilters) {
    router.get(
        index().url,
        Object.fromEntries(
            Object.entries(filters).filter(([, value]) => value !== ''),
        ),
        { preserveState: true, replace: true },
    );
}

/** "2026-12-15 10:00" -> "10:00". */
function timeOf(value: string): string {
    return value.slice(11, 16);
}

/** O que se lê por baixo do estado: a hora de saída, o motivo ou o problema. */
function statusNote(row: SentEmailRow): string | null {
    if (row.status === 'queued' && row.nextAttemptAt !== null) {
        return `Na fila · sai ${timeOf(row.nextAttemptAt)}`;
    }

    if (row.status === 'skipped' && row.skipReason !== null) {
        return `Não saiu: ${label(SKIP_REASONS, row.skipReason)}`;
    }

    if (row.status === 'failed' && row.problem !== null) {
        return `Falhou: ${label(SUPPRESSION_REASONS, row.problem)}`;
    }

    return null;
}

export default function SentEmails({
    emails,
    filters,
    sources,
    clickTracking,
    detail,
}: Props) {
    const [search, setSearch] = useState(filters.q);

    /*
     * `?ver={id}` põe a gaveta no URL: sobrevive a uma recarga e o id é estado
     * local para a gaveta só abrir quando o detalhe desse id já chegou.
     */
    const { url } = usePage();
    const [openId, setOpenId] = useState<number | null>(
        () => Number(url.match(/[?&]ver=(\d+)/)?.[1]) || null,
    );

    const openDetail = (id: number) => {
        if (detail?.id === id) {
            setOpenId(id);

            return;
        }

        router.reload({
            only: ['detail'],
            data: { ver: id },
            onSuccess: () => setOpenId(id),
        });
    };

    const applyFilters = (changes: Partial<SentEmailFilters>) =>
        visit({ ...filters, q: search, ...changes });

    // A guarda `search.trim() === filters.q` trava o pedido na montagem e
    // depois de cada resposta (o servidor devolve o termo aparado e em
    // minúsculas, por isso compara-se sem maiúsculas).
    useEffect(() => {
        if (search.trim().toLowerCase() === filters.q) {
            return;
        }

        const timer = setTimeout(
            () => visit({ ...filters, q: search.trim() }),
            SEARCH_DEBOUNCE_MS,
        );

        return () => clearTimeout(timer);
    }, [search, filters]);

    const opened =
        openId === null ? null : emails.data.find((row) => row.id === openId);

    const columns: Column<SentEmailRow>[] = [
        {
            key: 'when',
            header: 'Quando',
            className: 'whitespace-nowrap text-muted-foreground tabular-nums',
            cell: (row) => (
                <button
                    type="button"
                    onClick={() => openDetail(row.id)}
                    className="text-left hover:underline"
                >
                    {row.sentAt ?? row.createdAt ?? '—'}
                </button>
            ),
        },
        {
            key: 'to',
            header: 'Para',
            cell: (row) => (
                <div>
                    {row.contactKey !== null ? (
                        <Link
                            href={contactShow(row.contactKey)}
                            className="font-medium hover:underline"
                        >
                            {row.name ?? row.email}
                        </Link>
                    ) : (
                        <span className="font-medium">{row.email}</span>
                    )}
                    {row.contactKey !== null && row.name !== null && (
                        <div className="text-xs text-muted-foreground">
                            {row.email}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'what',
            header: 'O quê',
            cell: (row) => (
                <div>
                    <div>{label(EMAIL_KINDS, row.kind)}</div>
                    {row.sourceLabel !== null && (
                        <div className="text-xs text-muted-foreground">
                            {row.sourceLabel}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'family',
            header: 'Família',
            className: 'text-muted-foreground',
            cell: (row) => label(EMAIL_FAMILIES, row.family),
        },
        {
            key: 'status',
            header: 'Estado',
            cell: (row) => {
                const note = statusNote(row);

                return (
                    <div className="flex flex-col items-start gap-1">
                        <StatusBadge
                            value={row.status}
                            label={label(EMAIL_STATUSES, row.status)}
                            tone={EMAIL_STATUS_TONES[row.status] ?? 'neutral'}
                        />
                        {note !== null && (
                            <span className="text-xs text-muted-foreground">
                                {note}
                            </span>
                        )}
                    </div>
                );
            },
        },
        ...(clickTracking
            ? [
                  {
                      key: 'clicks',
                      header: 'Cliques',
                      className: 'text-right tabular-nums',
                      cell: (row: SentEmailRow) => row.clicks ?? 0,
                  },
              ]
            : []),
    ];

    return (
        <>
            <Head title="Emails enviados" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Emails enviados"
                    description="Tudo o que a loja mandou, do mais recente para o mais antigo: encomendas, pedidos, clientes e marketing. Os da equipa não aparecem."
                />

                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative min-w-60 flex-1 sm:max-w-85">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Email (ou o início)"
                            aria-label="Procurar por email"
                            className="pl-9"
                        />
                    </div>

                    <Select
                        value={filters.familia || ALL}
                        onValueChange={(value) =>
                            applyFilters({
                                familia: value === ALL ? '' : value,
                            })
                        }
                    >
                        <SelectTrigger className="w-40" aria-label="Família">
                            <SelectValue placeholder="Família" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                Todas as famílias
                            </SelectItem>
                            {FAMILIES.map((family) => (
                                <SelectItem
                                    key={family.value}
                                    value={family.value}
                                >
                                    {family.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        value={filters.estado || ALL}
                        onValueChange={(value) =>
                            applyFilters({ estado: value === ALL ? '' : value })
                        }
                    >
                        <SelectTrigger className="w-40" aria-label="Estado">
                            <SelectValue placeholder="Estado" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                Todos os estados
                            </SelectItem>
                            {EMAIL_STATUSES.map((status) => (
                                <SelectItem
                                    key={status.value}
                                    value={status.value}
                                >
                                    {status.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        value={filters.tipo || ALL}
                        onValueChange={(value) =>
                            applyFilters({ tipo: value === ALL ? '' : value })
                        }
                    >
                        <SelectTrigger className="w-52" aria-label="Tipo">
                            <SelectValue placeholder="Tipo" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>Todos os tipos</SelectItem>
                            {EMAIL_KINDS.map((kind) => (
                                <SelectItem key={kind.value} value={kind.value}>
                                    {kind.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        value={filters.origem || ALL}
                        onValueChange={(value) =>
                            applyFilters({ origem: value === ALL ? '' : value })
                        }
                    >
                        <SelectTrigger className="w-52" aria-label="Origem">
                            <SelectValue placeholder="Origem" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                Todas as origens
                            </SelectItem>
                            <SelectGroup>
                                <SelectLabel>Automações</SelectLabel>
                                {sources.automations.map((source) => (
                                    <SelectItem
                                        key={source.value}
                                        value={source.value}
                                    >
                                        {source.label}
                                    </SelectItem>
                                ))}
                            </SelectGroup>
                            {sources.newsletters.length > 0 && (
                                <SelectGroup>
                                    <SelectLabel>Newsletters</SelectLabel>
                                    {sources.newsletters.map((source) => (
                                        <SelectItem
                                            key={source.value}
                                            value={source.value}
                                        >
                                            {source.label}
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                            )}
                        </SelectContent>
                    </Select>

                    <label className="flex items-center gap-1.5 text-xs text-muted-foreground">
                        De
                        <Input
                            type="date"
                            value={filters.de}
                            onChange={(event) =>
                                applyFilters({ de: event.target.value })
                            }
                            className="w-40"
                        />
                    </label>
                    <label className="flex items-center gap-1.5 text-xs text-muted-foreground">
                        Até
                        <Input
                            type="date"
                            value={filters.ate}
                            onChange={(event) =>
                                applyFilters({ ate: event.target.value })
                            }
                            className="w-40"
                        />
                    </label>

                    {filters.pessoa !== '' && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => applyFilters({ pessoa: '' })}
                        >
                            Só uma pessoa · limpar
                        </Button>
                    )}

                    <span className="ml-auto text-xs text-muted-foreground">
                        {emails.total} {emails.total === 1 ? 'email' : 'emails'}
                    </span>
                </div>

                <AdminTable
                    columns={columns}
                    rows={emails.data}
                    rowKey={(row) => row.id}
                    empty="Nenhum email com estes filtros."
                />

                <Pagination page={emails} noun="emails" />

                <p className="text-xs text-muted-foreground">
                    Os registos com mais de 24 meses saem sozinhos.
                </p>
            </div>

            <Sheet
                open={openId !== null && detail?.id === openId}
                onOpenChange={(open) => {
                    if (!open) {
                        setOpenId(null);
                    }
                }}
            >
                <SheetContent className="overflow-y-auto sm:max-w-md">
                    <SheetHeader>
                        <SheetTitle>
                            {opened === null || opened === undefined
                                ? 'Detalhe do email'
                                : label(EMAIL_KINDS, opened.kind)}
                        </SheetTitle>
                        <SheetDescription>
                            {opened?.email ?? 'O que se sabe deste envio.'}
                        </SheetDescription>
                    </SheetHeader>

                    {detail !== null && (
                        <div className="flex flex-col gap-4 px-4 pb-6 text-sm">
                            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1.5">
                                <dt className="text-muted-foreground">
                                    Tentativas
                                </dt>
                                <dd>{detail.attempts}</dd>
                                <dt className="text-muted-foreground">
                                    Id do servidor
                                </dt>
                                <dd className="break-all">
                                    {detail.providerMessageId ?? '—'}
                                </dd>
                                <dt className="text-muted-foreground">
                                    Versão do template
                                </dt>
                                <dd>{detail.templateVersion ?? '—'}</dd>
                                <dt className="text-muted-foreground">
                                    Língua
                                </dt>
                                <dd>
                                    {detail.locale === null
                                        ? '—'
                                        : label(EMAIL_LOCALES, detail.locale)}
                                </dd>
                                <dt className="text-muted-foreground">
                                    Variante
                                </dt>
                                <dd>{detail.variant ?? '—'}</dd>
                            </dl>

                            <div>
                                <h3 className="mb-1.5 font-medium">Links</h3>
                                {detail.links.length === 0 ? (
                                    <p className="text-muted-foreground">
                                        Sem links medidos neste email.
                                    </p>
                                ) : (
                                    <ul className="flex flex-col gap-2">
                                        {detail.links.map((link) => (
                                            <li
                                                key={link.url}
                                                className="rounded-lg border border-border/60 p-2"
                                            >
                                                <div className="break-all">
                                                    {link.url}
                                                </div>
                                                <div className="text-xs text-muted-foreground">
                                                    {link.clicks}{' '}
                                                    {link.clicks === 1
                                                        ? 'clique'
                                                        : 'cliques'}
                                                    {link.firstClickedAt !==
                                                        null &&
                                                        ` · o primeiro a ${link.firstClickedAt}`}
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>

                            {detail.templatePreviewUrl !== null && (
                                <div className="flex flex-col gap-1.5">
                                    <Button variant="outline" size="sm" asChild>
                                        <a
                                            href={detail.templatePreviewUrl}
                                            target="_blank"
                                            rel="noopener noreferrer"
                                        >
                                            <ExternalLink />
                                            Ver o template
                                        </a>
                                    </Button>
                                    <p className="text-xs text-muted-foreground">
                                        A pré-visualização mostra o template de
                                        hoje, que pode não ser igual ao que
                                        saiu.
                                    </p>
                                </div>
                            )}
                        </div>
                    )}
                </SheetContent>
            </Sheet>
        </>
    );
}

SentEmails.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Emails enviados', href: index() },
    ],
};
