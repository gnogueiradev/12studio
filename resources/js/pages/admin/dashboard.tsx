import { Head, Link, usePage } from '@inertiajs/react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { NewCustomersCard } from '@/components/admin/new-customers-card';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { StatCard } from '@/components/admin/stat-card';
import { StatusBadge } from '@/components/admin/status-badge';
import { StatusDistribution } from '@/components/admin/status-distribution';
import { TodayTasks } from '@/components/admin/today-tasks';
import { WeeklySalesChart } from '@/components/admin/weekly-sales-chart';
import { Button } from '@/components/ui/button';
import { formatCents } from '@/lib/money';
import { label } from '@/lib/options';
import { cn } from '@/lib/utils';
import { dashboard, producao } from '@/routes/admin';
import { estado as storeSettings } from '@/routes/admin/definicoes';
import {
    create as createOrder,
    index as ordersIndex,
    prazos,
    show as showOrder,
} from '@/routes/admin/encomendas';
import { stats as visitsPage } from '@/routes/admin/marketing';
import { create as novoProduto } from '@/routes/admin/produtos';
import type {
    DashboardAlert,
    DashboardCustomers,
    DashboardKpis,
    DashboardTodo,
    DashboardVisits,
    ProductionSnapshot,
    RecentOrder,
    StatusCount,
    WeekBucket,
} from '@/types/dashboard';
import { ORDER_STATUSES } from '@/types/order';
import { longDate } from '@/types/visits';

type Props = {
    today: string;
    deadlineWarnings: number;
    storeOpen: boolean;
    todo: DashboardTodo;
    kpis: DashboardKpis;
    customers: DashboardCustomers;
    statusCounts: StatusCount[];
    weeklySales: WeekBucket[];
    recentOrders: RecentOrder[];
    production: ProductionSnapshot;
    alerts: DashboardAlert[];
    visits: DashboardVisits;
};

export default function AdminDashboard({
    today,
    deadlineWarnings,
    storeOpen,
    todo,
    kpis,
    customers,
    statusCounts,
    weeklySales,
    recentOrders,
    production,
    alerts,
    visits,
}: Props) {
    const { brand } = usePage().props;
    const openOrders = statusCounts.reduce(
        (sum, entry) => sum + entry.count,
        0,
    );

    const columns: Column<RecentOrder>[] = [
        {
            key: 'number',
            header: 'Encomenda',
            cell: (order) => (
                <>
                    <Link
                        href={showOrder(order.id)}
                        className="font-medium tabular-nums hover:underline"
                    >
                        {order.orderNumber}
                    </Link>
                    <div className="text-xs text-muted-foreground">
                        {order.summary}
                    </div>
                </>
            ),
        },
        {
            key: 'customer',
            header: 'Cliente',
            className: 'text-muted-foreground',
            cell: (order) => order.customerName,
        },
        {
            key: 'status',
            header: 'Estado',
            cell: (order) => (
                <StatusBadge
                    value={order.status}
                    label={label(ORDER_STATUSES, order.status)}
                />
            ),
        },
        {
            key: 'total',
            header: 'Total',
            className: 'text-right tabular-nums',
            cell: (order) => formatCents(order.totalCents),
        },
    ];

    return (
        <>
            <Head title="Backoffice" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <PageHeader
                    title={`Backoffice ${brand.name}`}
                    description={today}
                >
                    <Link
                        href={storeSettings()}
                        className="flex items-center gap-2 rounded-full border border-border px-3 py-1.5 text-xs text-muted-foreground transition-colors hover:text-foreground"
                    >
                        <span
                            className={cn(
                                'size-1.5 rounded-full',
                                storeOpen ? 'bg-success' : 'bg-warning',
                            )}
                        />
                        {storeOpen ? 'Loja aberta' : 'Loja em pré-lançamento'}
                    </Link>
                    <Button asChild variant="outline">
                        <Link href={createOrder()}>Nova encomenda</Link>
                    </Button>
                    <Button asChild>
                        <Link href={novoProduto()}>Novo produto</Link>
                    </Button>
                </PageHeader>

                {deadlineWarnings > 0 && (
                    <Link
                        href={prazos()}
                        className="w-fit rounded-lg border px-3 py-2 text-sm font-medium hover:bg-muted"
                    >
                        {deadlineWarnings}{' '}
                        {deadlineWarnings === 1
                            ? 'prazo em risco ou em atraso'
                            : 'prazos em risco ou em atraso'}
                    </Link>
                )}

                <TodayTasks
                    todo={todo}
                    lowStockCount={kpis.lowStockCount}
                    lowStockNames={kpis.lowStockNames}
                    alerts={alerts}
                />

                {/* Quatro métricas e os clientes novos: o stock baixo passou
                    para o "Para tratar hoje", e a receita de 30 dias vive
                    agora na linha de contexto do valor médio, que é calculado
                    a partir dela. Os clientes ocupam duas colunas até haver
                    largura para cinco lado a lado: são três números. */}
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-5">
                    <StatCard
                        label={`Faturação · ${kpis.month}`}
                        value={formatCents(kpis.revenueMonthCents)}
                        hint={
                            kpis.paidOrdersMonth === 1
                                ? `1 encomenda paga em ${kpis.month}`
                                : `${kpis.paidOrdersMonth} encomendas pagas em ${kpis.month}`
                        }
                    />
                    <StatCard
                        label={`Faturação · ${kpis.year}`}
                        value={formatCents(kpis.revenueYearCents)}
                        hint={
                            kpis.paidOrdersYear === 1
                                ? `1 encomenda paga em ${kpis.year}`
                                : `${kpis.paidOrdersYear} encomendas pagas em ${kpis.year}`
                        }
                    />
                    <StatCard
                        label="Encomendas · esta semana"
                        value={String(kpis.ordersThisWeek)}
                        hint={
                            kpis.awaitingPayment === 1
                                ? '1 à espera de pagamento'
                                : `${kpis.awaitingPayment} à espera de pagamento`
                        }
                    />
                    <StatCard
                        label="Valor médio · 30 dias"
                        value={formatCents(kpis.avgOrderCents)}
                        hint={
                            <>
                                <span>
                                    {formatCents(kpis.revenue30Cents)} em{' '}
                                    {kpis.paidOrders30 === 1
                                        ? '1 encomenda'
                                        : `${kpis.paidOrders30} encomendas`}
                                </span>
                                {kpis.revenueDeltaPercent !== null && (
                                    <span
                                        className={
                                            kpis.revenueDeltaPercent >= 0
                                                ? 'text-success'
                                                : 'text-destructive'
                                        }
                                    >
                                        {kpis.revenueDeltaPercent >= 0 && '+'}
                                        {kpis.revenueDeltaPercent}% vs. 30 dias
                                        antes
                                    </span>
                                )}
                            </>
                        }
                    />
                    <NewCustomersCard
                        customers={customers}
                        month={kpis.month}
                        className="sm:col-span-2 2xl:col-span-1"
                    />
                </div>

                <VisitCards visits={visits} />

                <div className="grid gap-4 lg:grid-cols-2">
                    <Panel
                        title="Vendas por semana"
                        aside={
                            <span className="text-muted-foreground">
                                últimas 12 semanas
                            </span>
                        }
                    >
                        <WeeklySalesChart weeks={weeklySales} />
                    </Panel>

                    <Panel
                        title="Encomendas por estado"
                        aside={
                            <span className="text-muted-foreground">
                                {openOrders === 1
                                    ? '1 aberta'
                                    : `${openOrders} abertas`}
                            </span>
                        }
                    >
                        <StatusDistribution counts={statusCounts} />
                    </Panel>
                </div>

                <div className="grid items-start gap-4 lg:grid-cols-2">
                    <section className="flex flex-col gap-4">
                        <div className="flex items-baseline justify-between gap-3">
                            <h2 className="text-sm font-semibold">
                                Encomendas recentes
                            </h2>
                            <Link
                                href={ordersIndex()}
                                className="text-xs font-medium hover:underline"
                            >
                                Ver todas
                            </Link>
                        </div>
                        <AdminTable
                            columns={columns}
                            rows={recentOrders}
                            rowKey={(order) => order.id}
                            empty="Ainda não há encomendas."
                        />
                    </section>

                    <Panel
                        title="Em produção agora"
                        aside={
                            <Link
                                href={producao()}
                                className="font-medium hover:underline"
                            >
                                Ver quadro
                            </Link>
                        }
                    >
                        {production.printing.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                Nada na impressora neste momento.
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-3">
                                {production.printing.map((item) => (
                                    <li
                                        key={item.id}
                                        className="flex items-baseline justify-between gap-3"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate text-sm">
                                                {item.productName}
                                                {item.variantLabel && (
                                                    <span className="text-muted-foreground">
                                                        {' · '}
                                                        {item.variantLabel}
                                                    </span>
                                                )}
                                                {item.qty > 1 && (
                                                    <span className="text-muted-foreground tabular-nums">
                                                        {' × '}
                                                        {item.qty}
                                                    </span>
                                                )}
                                            </p>
                                            <p className="truncate text-xs text-muted-foreground">
                                                {item.customerName}
                                            </p>
                                        </div>
                                        <Link
                                            href={showOrder(item.orderId)}
                                            className="flex-none text-xs font-medium tabular-nums hover:underline"
                                        >
                                            {item.orderNumber}
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )}

                        {production.queued > 0 && (
                            <p className="mt-4 border-t border-border/60 pt-3 text-xs text-muted-foreground">
                                {production.queued === 1
                                    ? '1 item à espera de entrar na impressora'
                                    : `${production.queued} itens à espera de entrar na impressora`}
                            </p>
                        )}
                    </Panel>
                </div>
            </div>
        </>
    );
}

AdminDashboard.layout = {
    breadcrumbs: [
        {
            title: 'Backoffice',
            href: dashboard(),
        },
    ],
};

/**
 * Os dois cartões das visitas: quem está na loja agora e as entradas de hoje
 * (contra ontem à mesma hora). Cada um liga à página "Visitas". Com a
 * contagem desligada dizem-no, em vez de mostrarem zeros que enganam.
 */
function VisitCards({ visits }: { visits: DashboardVisits }) {
    if (!visits.enabled) {
        return (
            <div className="grid gap-4 sm:grid-cols-2">
                <Link href={visitsPage()} className="block">
                    <StatCard
                        label="Online agora"
                        value="—"
                        hint="A contagem está desligada"
                    />
                </Link>
                <Link href={visitsPage()} className="block">
                    <StatCard
                        label="Entradas hoje"
                        value="—"
                        hint={
                            visits.since
                                ? `A contagem está desligada · histórico desde ${longDate(visits.since)}`
                                : 'A contagem está desligada'
                        }
                    />
                </Link>
            </div>
        );
    }

    const delta = visits.entriesToday - visits.entriesYesterdaySameHour;

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            <Link href={visitsPage()} className="block">
                <StatCard
                    label="Online agora"
                    value={String(visits.online.total)}
                    hint={
                        visits.online.product === 1
                            ? '1 numa página de produto'
                            : `${visits.online.product} em páginas de produto`
                    }
                />
            </Link>
            <Link href={visitsPage()} className="block">
                <StatCard
                    label="Entradas hoje"
                    value={String(visits.entriesToday)}
                    hint={
                        <>
                            <span>
                                Ontem à mesma hora:{' '}
                                {visits.entriesYesterdaySameHour}
                            </span>
                            {delta !== 0 && (
                                <span
                                    className={
                                        delta > 0
                                            ? 'text-success'
                                            : 'text-destructive'
                                    }
                                >
                                    {delta > 0 && '+'}
                                    {delta}
                                </span>
                            )}
                        </>
                    }
                />
            </Link>
        </div>
    );
}
