import { Head, Link, router } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useEffect, useState } from 'react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { StatusBadge } from '@/components/admin/status-badge';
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
import { index, show } from '@/routes/admin/marketing/contacts';
import type {
    ContactFilters,
    ContactFlagFilter,
    ContactRow,
} from '@/types/marketing';
import { SUPPRESSION_REASONS } from '@/types/marketing';
import type { Paginated } from '@/types/pagination';

type Props = {
    contacts: Paginated<ContactRow>;
    filters: ContactFilters;
};

type FlagName = Exclude<keyof ContactFilters, 'q'>;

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
        name: 'subscribed',
        label: 'Newsletter',
        yes: 'Inscritos',
        no: 'Não inscritos',
    },
    {
        name: 'in_customer_base',
        label: 'Base de clientes',
        yes: 'Na base',
        no: 'Fora da base',
    },
    {
        name: 'suppressed',
        label: 'Supressão',
        yes: 'Suprimidos',
        no: 'Não suprimidos',
    },
];

/** Filtros vazios saem da query string em vez de irem como `?q=`. */
function visit(filters: ContactFilters) {
    router.get(
        index().url,
        Object.fromEntries(
            Object.entries(filters).filter(([, value]) => value !== ''),
        ),
        { preserveState: true, replace: true },
    );
}

export default function ContactsIndex({ contacts, filters }: Props) {
    const [search, setSearch] = useState(filters.q);

    /*
     * Pesquisa ao vivo, como nos Clientes. A guarda `search.trim() ===
     * filters.q` trava o pedido na montagem e depois de cada resposta — sem
     * ela a página que volta do servidor voltava a disparar a pesquisa que a
     * produziu. O `trim()` porque o servidor devolve o termo aparado: com um
     * espaço no fim, a comparação nunca batia e a pesquisa repetia-se em ciclo.
     */
    useEffect(() => {
        if (search.trim() === filters.q) {
            return;
        }

        const timer = setTimeout(
            () => visit({ ...filters, q: search }),
            SEARCH_DEBOUNCE_MS,
        );

        return () => clearTimeout(timer);
    }, [search, filters]);

    const columns: Column<ContactRow>[] = [
        {
            key: 'email',
            header: 'Email',
            cell: (contact) => (
                <Link
                    href={show(contact.key)}
                    className="font-medium break-all hover:underline"
                >
                    {contact.email}
                </Link>
            ),
        },
        {
            key: 'name',
            header: 'Nome',
            className: 'text-muted-foreground',
            cell: (contact) => contact.name ?? '—',
        },
        {
            key: 'subscribed',
            header: 'Newsletter',
            cell: (contact) =>
                contact.subscribed ? (
                    <StatusBadge
                        value="subscribed"
                        label="Inscrito"
                        tone="success"
                    />
                ) : (
                    <span className="text-muted-foreground">—</span>
                ),
        },
        {
            key: 'customer',
            header: 'Cliente',
            cell: (contact) =>
                contact.inCustomerBase ? (
                    <StatusBadge
                        value="in_customer_base"
                        label="Na base"
                        tone="info"
                    />
                ) : (
                    <span className="text-muted-foreground">—</span>
                ),
        },
        {
            key: 'suppression',
            header: 'Supressão',
            cell: (contact) =>
                contact.suppression === null ? (
                    <span className="text-muted-foreground">—</span>
                ) : (
                    <StatusBadge
                        value={contact.suppression}
                        label={label(SUPPRESSION_REASONS, contact.suppression)}
                        tone="danger"
                    />
                ),
        },
        {
            key: 'orders',
            header: 'Encomendas',
            className: 'text-right tabular-nums',
            cell: (contact) => contact.ordersCount,
        },
        {
            key: 'total',
            header: 'Total',
            className: 'text-right tabular-nums',
            cell: (contact) => formatCents(contact.totalCents),
        },
        {
            key: 'last',
            header: 'Última',
            className: 'text-muted-foreground tabular-nums',
            cell: (contact) => (
                <span title={contact.lastOrderAt ?? undefined}>
                    {contact.lastOrderAtShort ?? '—'}
                </span>
            ),
        },
    ];

    return (
        <>
            <Head title="Contactos" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Contactos"
                    description="Toda a gente com email, uma pessoa por email: clientes com conta, inscritos na newsletter e quem comprou. Serve o marketing; as fichas de compra estão nos Clientes. Encomendas e total contam só as pagas."
                />

                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative min-w-60 flex-1 sm:max-w-85">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            type="search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder="Email ou nome"
                            aria-label="Procurar contactos"
                            className="pl-9"
                        />
                    </div>

                    {FLAG_FILTERS.map((flag) => (
                        <Select
                            key={flag.name}
                            value={filters[flag.name] || ALL}
                            onValueChange={(value) =>
                                visit({
                                    ...filters,
                                    q: search,
                                    [flag.name]: (value === ALL
                                        ? ''
                                        : value) as ContactFlagFilter,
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

                    <span className="ml-auto text-xs text-muted-foreground">
                        {contacts.total}{' '}
                        {contacts.total === 1 ? 'contacto' : 'contactos'}
                    </span>
                </div>

                <AdminTable
                    columns={columns}
                    rows={contacts.data}
                    rowKey={(contact) => contact.email}
                    rowHref={(contact) => show(contact.key).url}
                    empty="Nenhum contacto com estes filtros."
                />

                <Pagination page={contacts} noun="contactos" />
            </div>
        </>
    );
}

ContactsIndex.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Contactos', href: index() },
    ],
};
