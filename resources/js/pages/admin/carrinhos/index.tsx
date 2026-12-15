import { Head, Link, router, usePoll } from '@inertiajs/react';
import { ChevronDown, ChevronRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { StatCard } from '@/components/admin/stat-card';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatCents } from '@/lib/money';
import { label } from '@/lib/options';
import { index } from '@/routes/admin/carrinhos';
import { show as orderShow } from '@/routes/admin/encomendas';
import { SKIP_REASONS } from '@/types/marketing';
import type { Paginated } from '@/types/pagination';

type Line = {
    name: string;
    variant: string | null;
    qty: number;
    lineCents: number;
};

type CartRow = {
    key: string;
    source: 'checkout' | 'cart';
    id: number;
    startedAt: string | null;
    email: string | null;
    name: string | null;
    userId: number | null;
    /** O lembrete do carrinho de um visitante com email; null sem email. */
    consent: 'granted' | 'none' | 'refused' | null;
    /** Já vem do servidor, sem o email no URL. */
    personHref: string | null;
    lines: Line[];
    valueCents: number | null;
    /** Um carrinho vale o que custa hoje; um checkout, o que se viu. */
    valueIsToday: boolean;
    promoCode: string | null;
    multibanco: boolean;
    paymentFailed: boolean;
    reminder: {
        status: 'sent' | 'queued' | 'skipped' | 'none' | 'off' | 'unreachable';
        at: string | null;
        reason: string | null;
    };
    recovery: {
        orderId: number;
        orderNumber: string;
        at: string | null;
        totalCents: number;
        pending: boolean;
        byEmail: boolean;
    } | null;
};

type Props = {
    rows: Paginated<CartRow>;
    summary: {
        abandonedCount: number;
        abandonedCents: number;
        recoveredCount: number;
        recoveredCents: number;
        anonymousCount: number;
    };
    filters: { separador: string; dias: number };
    tabCounts: { abandoned: number; running: number; recovered: number };
    /** Com 60 dias, avisa que os checkouts guardam-se só 30. */
    checkoutsPrunedNote: boolean;
};

const TABS = [
    { value: 'abandonados', label: 'Abandonados', count: 'abandoned' },
    { value: 'a-decorrer', label: 'A decorrer', count: 'running' },
    { value: 'recuperados', label: 'Recuperados', count: 'recovered' },
] as const;

const PERIODS = [
    { value: '7', label: 'Últimos 7 dias' },
    { value: '30', label: 'Últimos 30 dias' },
    { value: '60', label: 'Últimos 60 dias' },
];

/** "2026-12-15 10:00" -> "10:00". */
function timeOf(value: string): string {
    return value.slice(11, 16);
}

function reminderText(reminder: CartRow['reminder']): string {
    switch (reminder.status) {
        case 'sent':
            return `Enviado${reminder.at === null ? '' : ` ${reminder.at}`}`;
        case 'queued':
            return reminder.at === null
                ? 'Na fila'
                : `Na fila · sai ${timeOf(reminder.at)}`;
        case 'skipped':
            return reminder.reason === null
                ? 'Não saiu'
                : `Não saiu: ${label(SKIP_REASONS, reminder.reason)}`;
        case 'off':
            return 'automação desligada';
        case 'unreachable':
            return 'sem email para avisar';
        default:
            return 'ainda não';
    }
}

/** A caixa do lembrete de um visitante que deu o email; null sem email. */
function consentText(consent: CartRow['consent']): string | null {
    switch (consent) {
        case 'granted':
            return 'Visitante · com caixa';
        case 'refused':
            return 'Visitante · recusou';
        case 'none':
            return 'Visitante · sem caixa';
        default:
            return null;
    }
}

function visit(separador: string, dias: number) {
    router.get(
        index().url,
        { separador, dias },
        { preserveState: true, replace: true },
    );
}

export default function AbandonedCarts({
    rows,
    summary,
    filters,
    tabCounts,
    checkoutsPrunedNote,
}: Props) {
    const [open, setOpen] = useState<ReadonlySet<string>>(new Set());

    // Ao vivo: com "A decorrer" aberto, as linhas e os numeros refrescam-se
    // sozinhos. Os outros separadores mudam devagar e ficam quietos.
    // A pagina nao se remonta ao mudar de separador (preserveState), por isso
    // o refresco segue o separador em vez de so o arranque.
    const live = filters.separador === 'a-decorrer';
    const { start, stop } = usePoll(
        30_000,
        { only: ['rows', 'summary', 'tabCounts'] },
        { autoStart: false },
    );

    useEffect(() => {
        if (live) {
            start();
        } else {
            stop();
        }

        return stop;
    }, [live, start, stop]);

    const toggle = (key: string) =>
        setOpen((current) => {
            const next = new Set(current);

            if (!next.delete(key)) {
                next.add(key);
            }

            return next;
        });

    const columns: Column<CartRow>[] = [
        {
            key: 'when',
            header: 'Quando',
            className: 'whitespace-nowrap text-muted-foreground tabular-nums',
            cell: (row) => row.startedAt ?? '—',
        },
        {
            key: 'who',
            header: 'Quem',
            cell: (row) => {
                const shown =
                    row.name ??
                    row.email ??
                    (row.userId === null ? 'Visitante sem conta' : 'Sem nome');

                return (
                    <div>
                        {row.personHref !== null ? (
                            <Link
                                href={row.personHref}
                                className="font-medium hover:underline"
                            >
                                {shown}
                            </Link>
                        ) : (
                            <span className="font-medium">{shown}</span>
                        )}
                        {row.name !== null && row.email !== null && (
                            <div className="text-xs text-muted-foreground">
                                {row.email}
                            </div>
                        )}
                        {row.userId === null &&
                            consentText(row.consent) !== null && (
                                <div className="text-xs text-muted-foreground">
                                    {consentText(row.consent)}
                                </div>
                            )}
                    </div>
                );
            },
        },
        {
            key: 'items',
            header: 'Levava',
            cell: (row) => {
                const expanded = open.has(row.key);
                const shown = row.lines.slice(0, 2);
                const extra = row.lines.length - shown.length;

                return (
                    <div>
                        <button
                            type="button"
                            onClick={() => toggle(row.key)}
                            aria-expanded={expanded}
                            className="flex items-start gap-1.5 text-left hover:underline"
                        >
                            {expanded ? (
                                <ChevronDown className="mt-0.5 size-3.5 shrink-0" />
                            ) : (
                                <ChevronRight className="mt-0.5 size-3.5 shrink-0" />
                            )}
                            <span>
                                {shown.length === 0 && (
                                    <span className="text-muted-foreground">
                                        Sem linhas
                                    </span>
                                )}
                                {shown.map((line, i) => (
                                    <span key={i} className="block">
                                        {line.qty}× {line.name}
                                        {line.variant !== null &&
                                            ` · ${line.variant}`}
                                    </span>
                                ))}
                                {extra > 0 && (
                                    <span className="block text-xs text-muted-foreground">
                                        +{extra}
                                    </span>
                                )}
                            </span>
                        </button>

                        {expanded && (
                            <div className="mt-2 flex flex-col gap-1 rounded-lg border border-border/60 p-2 text-xs">
                                {row.lines.map((line, i) => (
                                    <div
                                        key={i}
                                        className="flex justify-between gap-4"
                                    >
                                        <span>
                                            {line.qty}× {line.name}
                                            {line.variant !== null &&
                                                ` · ${line.variant}`}
                                        </span>
                                        <span className="tabular-nums">
                                            {formatCents(line.lineCents)}
                                        </span>
                                    </div>
                                ))}
                                {row.promoCode !== null && (
                                    <div className="text-muted-foreground">
                                        Código de desconto: {row.promoCode}
                                    </div>
                                )}
                                {row.paymentFailed && (
                                    <div className="text-muted-foreground">
                                        O pagamento falhou.
                                    </div>
                                )}
                                {row.multibanco && (
                                    <div className="text-muted-foreground">
                                        Multibanco
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'value',
            header: 'Valor',
            className: 'text-right whitespace-nowrap tabular-nums',
            cell: (row) =>
                row.valueCents === null ? (
                    '—'
                ) : (
                    <div>
                        {formatCents(row.valueCents)}
                        {row.valueIsToday && (
                            <div className="text-xs text-muted-foreground">
                                valor hoje
                            </div>
                        )}
                    </div>
                ),
        },
        {
            key: 'reminder',
            header: 'Recuperação',
            className: 'text-muted-foreground',
            cell: (row) => reminderText(row.reminder),
        },
        {
            key: 'result',
            header: 'Resultado',
            cell: (row) =>
                row.recovery === null ? (
                    <span className="text-muted-foreground">—</span>
                ) : (
                    <span>
                        <Link
                            href={orderShow(row.recovery.orderId)}
                            className="font-medium hover:underline"
                        >
                            {row.recovery.orderNumber}
                        </Link>
                        <span className="text-muted-foreground tabular-nums">
                            {' '}
                            · {formatCents(row.recovery.totalCents)}
                        </span>
                        {row.recovery.pending && (
                            <span className="text-muted-foreground">
                                {' '}
                                · à espera do Multibanco
                            </span>
                        )}
                        {row.recovery.byEmail && (
                            <span className="text-muted-foreground">
                                {' '}
                                · pelo email
                            </span>
                        )}
                    </span>
                ),
        },
    ];

    return (
        <>
            <Head title="Carrinhos abandonados" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Carrinhos abandonados"
                    description="Compras que ficaram a meio e o que aconteceu a seguir. A equipa não aparece."
                />

                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <StatCard
                        label="Agora"
                        value={String(tabCounts.running)}
                        hint="A escolher ou a pagar neste momento."
                    />
                    <StatCard
                        label="Abandonados"
                        value={String(summary.abandonedCount)}
                        hint={formatCents(summary.abandonedCents)}
                    />
                    <StatCard
                        label="Recuperados"
                        value={String(summary.recoveredCount)}
                        hint={formatCents(summary.recoveredCents)}
                    />
                    <StatCard
                        label="Sem email"
                        value={String(summary.anonymousCount)}
                        hint="Visitantes sem conta e sem email: estão na lista, mas não dá para os contactar. Um visitante que deu o email só recebe um lembrete (um só) se marcou a caixa, ou com o interruptor «Lembrete a quem não recusou» ligado."
                    />
                    <div className="flex items-start justify-end">
                        <Select
                            value={String(filters.dias)}
                            onValueChange={(value) =>
                                visit(filters.separador, Number(value))
                            }
                        >
                            <SelectTrigger
                                className="w-48"
                                aria-label="Período"
                            >
                                <SelectValue placeholder="Período" />
                            </SelectTrigger>
                            <SelectContent>
                                {PERIODS.map((period) => (
                                    <SelectItem
                                        key={period.value}
                                        value={period.value}
                                    >
                                        {period.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                </div>

                <div className="flex flex-wrap gap-2" role="tablist">
                    {TABS.map((tab) => (
                        <Button
                            key={tab.value}
                            role="tab"
                            aria-selected={filters.separador === tab.value}
                            variant={
                                filters.separador === tab.value
                                    ? 'default'
                                    : 'outline'
                            }
                            size="sm"
                            onClick={() => visit(tab.value, filters.dias)}
                        >
                            {tab.label} · {tabCounts[tab.count]}
                        </Button>
                    ))}
                </div>

                <AdminTable
                    columns={columns}
                    rows={rows.data}
                    rowKey={(row) => row.key}
                    empty="Nenhuma compra neste separador e período."
                />

                <Pagination page={rows} noun="compras" />

                {checkoutsPrunedNote && (
                    <p className="text-xs text-muted-foreground">
                        Os pagamentos por fazer só ficam guardados 30 dias.
                    </p>
                )}
            </div>
        </>
    );
}
