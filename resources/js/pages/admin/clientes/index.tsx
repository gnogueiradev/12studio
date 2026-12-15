import { Head, Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { CustomerDialog } from '@/components/admin/customer-dialog';
import { FilterChip } from '@/components/admin/filter-chip';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { PrivacyRequestCard } from '@/components/admin/privacy-request-card';
import { StatCard } from '@/components/admin/stat-card';
import { StatusBadge } from '@/components/admin/status-badge';
import { TagChips } from '@/components/admin/tag-chips';
import { TagFilter } from '@/components/admin/tag-filter';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { formatCents } from '@/lib/money';
import { label } from '@/lib/options';
import type { Option } from '@/lib/options';
import { index } from '@/routes/admin/clientes';
import type {
    CustomerEditing,
    PersonOrigin,
    PersonRow,
} from '@/types/customer';
import { CUSTOMER_TYPES, PERSON_ORIGINS } from '@/types/customer';
import { SUPPRESSION_REASONS } from '@/types/marketing';
import { SALES_CHANNELS } from '@/types/order';
import type { Paginated } from '@/types/pagination';

/** `''` sem filtro; `'1'` só os que sim; `'0'` só os que não. */
type Flag = '' | '1' | '0';

type Filters = {
    search: string;
    /** O valor de `?origem=`, ou '' sem filtro. */
    origem: string;
    newsletter: Flag;
    base: Flag;
    suprimido: Flag;
    customer_type: string;
    sales_channel: string;
    /** Slug da etiqueta, ou '' sem filtro. */
    tag: string;
    ordem: 'recente' | 'nome' | 'criacao';
};

type Props = {
    customers: Paginated<PersonRow>;
    filters: Filters;
    /** Pessoas por origem, já sem o filtro da origem aplicado. */
    originCounts: Record<PersonOrigin, number>;
    stats: {
        total: number;
        recurring: number;
        newThisMonth: number;
        /** Média por cliente que já pagou alguma coisa. */
        averagePaidCents: number;
    };
    /** Vocabulário do âmbito `customer`, para o modal de criar. */
    tagSuggestions: string[];
    /** Só as que algum cliente usa — as outras dariam zero resultados. */
    tagOptions: Option[];
    /** O cliente pedido por `?editar={id}`, ou null a criar. */
    editing: CustomerEditing | null;
    /** O pedido RGPD por email é só do dono (as rotas também o exigem). */
    canErase: boolean;
};

type FlagName = 'newsletter' | 'base' | 'suprimido';

// O Radix Select não aceita value="" — sentinela para "sem filtro".
const ALL = 'all';

/** Tempo de silêncio antes de a pesquisa ir ao servidor. */
const SEARCH_DEBOUNCE_MS = 350;

const FLAG_FILTERS: {
    name: FlagName;
    label: string;
    yes: string;
    no: string;
}[] = [
    {
        name: 'newsletter',
        label: 'Newsletter',
        yes: 'Inscritos',
        no: 'Não inscritos',
    },
    {
        name: 'base',
        label: 'Base de clientes',
        yes: 'Na base',
        no: 'Fora da base',
    },
    {
        name: 'suprimido',
        label: 'Supressão',
        yes: 'Suprimidos',
        no: 'Não suprimidos',
    },
];

const DASH = <span className="text-muted-foreground">—</span>;

/** Filtros vazios (e a ordem por omissão) saem da query string. */
function visit(filters: Filters) {
    router.get(
        index().url,
        Object.fromEntries(
            Object.entries(filters).filter(
                ([name, value]) =>
                    value !== '' && !(name === 'ordem' && value === 'recente'),
            ),
        ),
        { preserveState: true, replace: true },
    );
}

export default function CustomersIndex({
    customers,
    filters,
    originCounts,
    stats,
    tagSuggestions,
    tagOptions,
    editing,
    canErase,
}: Props) {
    const [search, setSearch] = useState(filters.search);
    const [creating, setCreating] = useState(false);

    /*
     * `?editar={id}` põe o modal de edição no URL (as linhas levam à ficha,
     * `admin.clientes.show`, mas o servidor ainda pode voltar aqui com ele),
     * e é isso que o faz reabrir no cliente certo depois de gravar e
     * sobreviver a uma recarga.
     *
     * O id é estado local e o cliente é uma prop: separá-los é o que impede o
     * modal de abrir com os dados do cliente anterior. O efeito abre o modal
     * quando chega um `editing` novo (a visita à linha), sem reabrir quando o
     * admin o fecha.
     */
    const [editingId, setEditingId] = useState<number | null>(
        editing?.customer.id ?? null,
    );

    const [seenEditing, setSeenEditing] = useState(editing);

    if (editing !== seenEditing) {
        setSeenEditing(editing);

        if (editing !== null) {
            setEditingId(editing.customer.id);
        }
    }

    const applyFilters = (changes: Partial<Filters>) =>
        visit({ ...filters, search, ...changes });

    /*
     * Pesquisa ao vivo, como no design. A guarda `search.trim() ===
     * filters.search` trava o pedido na montagem e, sobretudo, depois de cada
     * resposta — sem ela a página que volta do servidor voltava a disparar a
     * pesquisa que a produziu, em ciclo. O `trim()` porque o servidor devolve o
     * termo aparado: com um espaço no fim, a comparação nunca batia.
     */
    useEffect(() => {
        if (search.trim() === filters.search) {
            return;
        }

        const timer = setTimeout(
            () => visit({ ...filters, search }),
            SEARCH_DEBOUNCE_MS,
        );

        return () => clearTimeout(timer);
    }, [search, filters]);

    const totalPeople = Object.values(originCounts).reduce(
        (sum, count) => sum + count,
        0,
    );

    const columns: Column<PersonRow>[] = [
        {
            key: 'name',
            header: 'Nome / email',
            cell: (person) => (
                <div>
                    <Link
                        href={person.href}
                        className="font-medium break-all hover:underline"
                    >
                        {person.name ?? person.email ?? 'Sem nome'}
                    </Link>
                    {person.name !== null || person.email === null ? (
                        <div className="text-xs break-all text-muted-foreground">
                            {person.email ?? 'Sem email'}
                        </div>
                    ) : null}
                    {person.suppression !== null && (
                        <StatusBadge
                            value={person.suppression}
                            label={label(
                                SUPPRESSION_REASONS,
                                person.suppression,
                            )}
                            tone="danger"
                        />
                    )}
                </div>
            ),
        },
        {
            key: 'origin',
            header: 'Origem',
            cell: (person) => {
                const origin = PERSON_ORIGINS.find(
                    (option) => option.value === person.origin,
                );

                return (
                    <span title={origin?.hint}>
                        <StatusBadge
                            value={person.origin}
                            label={origin?.label ?? person.origin}
                            tone={origin?.tone ?? 'neutral'}
                            className="whitespace-nowrap"
                        />
                    </span>
                );
            },
        },
        {
            key: 'created',
            header: 'Ficha criada',
            className: 'text-muted-foreground tabular-nums whitespace-nowrap',
            cell: (person) =>
                person.createdAtShort === null ? (
                    DASH
                ) : (
                    <span title={person.createdAt ?? undefined}>
                        {person.createdAtShort}
                    </span>
                ),
        },
        {
            key: 'newsletter',
            header: 'Newsletter',
            cell: (person) =>
                person.subscribed ? (
                    <StatusBadge
                        value="subscribed"
                        label="Inscrito"
                        tone="success"
                    />
                ) : (
                    DASH
                ),
        },
        {
            key: 'orders',
            header: 'Encomendas',
            className: 'text-right tabular-nums',
            cell: (person) =>
                person.ordersCount > 0 ? person.ordersCount : DASH,
        },
        {
            key: 'total',
            header: 'Total',
            className: 'text-right tabular-nums',
            cell: (person) =>
                person.ordersCount > 0 ? formatCents(person.totalCents) : DASH,
        },
        {
            key: 'last',
            header: 'Última',
            className: 'text-muted-foreground tabular-nums',
            cell: (person) => (
                <span title={person.lastOrderAt ?? undefined}>
                    {person.lastOrderAtShort ?? '—'}
                </span>
            ),
        },
        {
            key: 'tags',
            header: 'Etiquetas',
            cell: (person) => <TagChips tags={person.tags} />,
        },
    ];

    return (
        <>
            <Head title="Clientes" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Clientes"
                    description="Toda a gente que a loja conhece: quem tem ficha, quem comprou sem conta e quem só se inscreveu na newsletter. Encomendas e total contam só as pagas."
                >
                    <Button
                        className="rounded-full"
                        onClick={() => setCreating(true)}
                    >
                        Novo cliente
                    </Button>
                </PageHeader>

                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <StatCard label="Total" value={String(stats.total)} />
                    <StatCard
                        label="Recorrentes"
                        value={String(stats.recurring)}
                        hint="Mais do que uma compra"
                    />
                    <StatCard
                        label="Novos este mês"
                        value={String(stats.newThisMonth)}
                    />
                    <StatCard
                        label="Valor médio"
                        value={formatCents(stats.averagePaidCents)}
                        hint="Por cliente que já pagou"
                    />
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative min-w-60 flex-1 sm:max-w-85">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Nome, email ou NIF"
                            aria-label="Procurar clientes"
                            className="pl-9"
                        />
                    </div>

                    {FLAG_FILTERS.map((flag) => (
                        <Select
                            key={flag.name}
                            value={filters[flag.name] || ALL}
                            onValueChange={(value) =>
                                applyFilters({
                                    [flag.name]: (value === ALL
                                        ? ''
                                        : value) as Flag,
                                })
                            }
                        >
                            <SelectTrigger
                                className="w-44"
                                aria-label={flag.label}
                            >
                                <SelectValue placeholder={flag.label} />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {flag.label}: todos
                                </SelectItem>
                                <SelectItem value="1">{flag.yes}</SelectItem>
                                <SelectItem value="0">{flag.no}</SelectItem>
                            </SelectContent>
                        </Select>
                    ))}

                    <Select
                        value={filters.customer_type || ALL}
                        onValueChange={(value) =>
                            applyFilters({
                                customer_type: value === ALL ? '' : value,
                            })
                        }
                    >
                        <SelectTrigger className="w-40" aria-label="Tipo">
                            <SelectValue placeholder="Tipo" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>Tipo: todos</SelectItem>
                            {CUSTOMER_TYPES.map((type) => (
                                <SelectItem key={type.value} value={type.value}>
                                    {type.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <Select
                        value={filters.sales_channel || ALL}
                        onValueChange={(value) =>
                            applyFilters({
                                sales_channel: value === ALL ? '' : value,
                            })
                        }
                    >
                        <SelectTrigger className="w-44" aria-label="Canal">
                            <SelectValue placeholder="Canal" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>Todos os canais</SelectItem>
                            {SALES_CHANNELS.map((channel) => (
                                <SelectItem
                                    key={channel.value}
                                    value={channel.value}
                                >
                                    {channel.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>

                    <TagFilter
                        value={filters.tag}
                        options={tagOptions}
                        onChange={(tag) => applyFilters({ tag })}
                    />

                    <Select
                        value={filters.ordem}
                        onValueChange={(value) =>
                            applyFilters({ ordem: value as Filters['ordem'] })
                        }
                    >
                        <SelectTrigger className="w-44" aria-label="Ordem">
                            <SelectValue placeholder="Ordem" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value="recente">
                                Mais recentes
                            </SelectItem>
                            <SelectItem value="nome">Nome</SelectItem>
                            <SelectItem value="criacao">
                                Fichas mais novas
                            </SelectItem>
                        </SelectContent>
                    </Select>

                    <span className="ml-auto text-xs text-muted-foreground">
                        {customers.total}{' '}
                        {customers.total === 1 ? 'pessoa' : 'pessoas'}
                    </span>
                </div>

                <div className="flex flex-wrap gap-2 border-b border-border/60 pb-3.5">
                    <FilterChip
                        text="Todos"
                        count={totalPeople}
                        active={filters.origem === ''}
                        onClick={() => applyFilters({ origem: '' })}
                    />
                    {PERSON_ORIGINS.map((origin) => (
                        <FilterChip
                            key={origin.value}
                            text={origin.label}
                            title={origin.hint}
                            count={originCounts[origin.value]}
                            active={filters.origem === origin.param}
                            onClick={() =>
                                applyFilters({ origem: origin.param })
                            }
                        />
                    ))}
                </div>

                <AdminTable
                    columns={columns}
                    rows={customers.data}
                    rowKey={(person) => person.key}
                    rowHref={(person) => person.href}
                    empty="Ninguém com estes filtros."
                />

                <Pagination page={customers} noun="pessoas" />

                {canErase && <PrivacyRequestCard />}
            </div>

            {/*
             * A `key` muda com o alvo para o modal remontar e o `useForm` voltar
             * a ler a semente — é o que evita um `useEffect` a competir com o
             * que o admin está a escrever.
             */}
            <CustomerDialog
                key={editingId ?? 'new'}
                open={
                    creating ||
                    (editingId !== null && editing?.customer.id === editingId)
                }
                onOpenChange={(open) => {
                    if (!open) {
                        setCreating(false);
                        setEditingId(null);
                    }
                }}
                editing={editingId === null ? null : editing}
                tagSuggestions={tagSuggestions}
            />
        </>
    );
}

CustomersIndex.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Clientes', href: index() },
    ],
};
