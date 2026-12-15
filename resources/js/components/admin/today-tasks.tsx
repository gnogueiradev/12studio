import { Link } from '@inertiajs/react';
import type { InertiaLinkProps } from '@inertiajs/react';
import { cn } from '@/lib/utils';
import { index as conversasIndex } from '@/routes/admin/conversas';
import { index as ordersIndex } from '@/routes/admin/encomendas';
import { index as produtosIndex } from '@/routes/admin/produtos';
import type { DashboardAlert, DashboardTodo } from '@/types/dashboard';

type Task = {
    key: string;
    count: number;
    label: string;
    action: string;
    href: NonNullable<InertiaLinkProps['href']>;
    /** Contexto por baixo do rótulo (os produtos em falta, por exemplo). */
    hint?: string;
    /** O stock baixo tinge o número: os outros são trabalho normal. */
    warn?: boolean;
};

type Props = {
    todo: DashboardTodo;
    lowStockCount: number;
    lowStockNames: string[];
    alerts: DashboardAlert[];
};

/**
 * "Para tratar hoje": o topo do painel. Trabalho por fazer, cada caixa um
 * atalho para a lista já filtrada, antes de qualquer métrica de faturação.
 *
 * As quatro caixas fixas aparecem sempre, mesmo a zero (a das entregas em
 * mão só aparece quando há alguma por combinar): se desaparecessem, as
 * outras mudavam de sítio de um dia para o outro e o olho deixava de as
 * encontrar onde as deixou. Os alertas (encomendas paradas, problemas de
 * stock) ficam no rodapé do mesmo bloco, por serem também coisas a tratar.
 */
export function TodayTasks({
    todo,
    lowStockCount,
    lowStockNames,
    alerts,
}: Props) {
    const tasks: Task[] = [
        {
            key: 'to-start',
            count: todo.toStart,
            label:
                todo.toStart === 1
                    ? 'Encomenda paga por começar'
                    : 'Encomendas pagas por começar',
            action: 'Ver encomendas',
            href: ordersIndex({ query: { status: 'paid' } }),
        },
        {
            key: 'to-ship',
            count: todo.toShip,
            label:
                todo.toShip === 1
                    ? 'Pronta para enviar'
                    : 'Prontas para enviar',
            action: 'Ver encomendas',
            href: ordersIndex({ query: { status: 'ready_to_ship' } }),
        },
        // Só aparece quando há alguma por combinar.
        ...(todo.handToArrange > 0
            ? [
                  {
                      key: 'hand-to-arrange',
                      count: todo.handToArrange,
                      label:
                          todo.handToArrange === 1
                              ? 'Entrega em mão por combinar'
                              : 'Entregas em mão por combinar',
                      action: 'Ver encomendas',
                      href: ordersIndex({ query: { delivery: 'hand' } }),
                  },
              ]
            : []),
        // Propostas de CTT por responder: o cliente é que tem de agir.
        ...(todo.handWaiting > 0
            ? [
                  {
                      key: 'hand-waiting',
                      count: todo.handWaiting,
                      label:
                          todo.handWaiting === 1
                              ? 'Parada à espera do cliente'
                              : 'Paradas à espera do cliente',
                      action: 'Ver encomendas',
                      href: ordersIndex({ query: { delivery: 'hand' } }),
                  },
              ]
            : []),
        {
            key: 'conversations',
            count: todo.unreadConversations,
            label:
                todo.unreadConversations === 1
                    ? 'Conversa por ler'
                    : 'Conversas por ler',
            action: 'Abrir conversas',
            href: conversasIndex(),
        },
        {
            key: 'low-stock',
            count: lowStockCount,
            label:
                lowStockCount === 1
                    ? 'Variante com stock baixo'
                    : 'Variantes com stock baixo',
            action: 'Ver produtos',
            href: produtosIndex(),
            hint:
                lowStockNames.length > 0
                    ? lowStockNames.join(' · ')
                    : undefined,
            warn: true,
        },
    ];

    const pending =
        tasks.reduce((sum, task) => sum + task.count, 0) + alerts.length;

    return (
        <section
            aria-labelledby="today-tasks-title"
            className="overflow-hidden rounded-xl border border-border/60 bg-card"
        >
            <div className="flex items-baseline justify-between gap-3 px-4 py-3">
                <h2 id="today-tasks-title" className="text-sm font-semibold">
                    Para tratar hoje
                </h2>
                {pending === 0 && (
                    <span className="text-xs text-muted-foreground">
                        Está tudo em dia.
                    </span>
                )}
            </div>

            {/* gap-px sobre o fundo da borda: separadores de um píxel que
                acompanham a grelha quando passa de 4 para 2 colunas. */}
            <ul
                className={cn(
                    'grid gap-px border-t border-border/60 bg-border/60 sm:grid-cols-2',
                    tasks.length > 4 ? 'xl:grid-cols-5' : 'xl:grid-cols-4',
                )}
            >
                {tasks.map((task) => {
                    const idle = task.count === 0;

                    return (
                        <li key={task.key} className="bg-card">
                            <Link
                                href={task.href}
                                className="group flex h-full flex-col gap-1 px-4 py-4 transition-colors hover:bg-accent focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                            >
                                <span
                                    className={cn(
                                        'text-3xl font-semibold tracking-tight tabular-nums',
                                        idle && 'text-muted-foreground',
                                        !idle && task.warn && 'text-warning',
                                    )}
                                >
                                    {task.count}
                                </span>
                                <span className="text-sm">{task.label}</span>
                                {task.hint && (
                                    <span className="truncate text-xs text-muted-foreground">
                                        {task.hint}
                                    </span>
                                )}
                                {!idle && (
                                    <span className="mt-auto pt-2 text-xs font-medium text-gold-text group-hover:underline">
                                        {task.action} →
                                    </span>
                                )}
                            </Link>
                        </li>
                    );
                })}
            </ul>

            {alerts.length > 0 && (
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-border/60 bg-warning-soft px-4 py-3 text-xs text-warning-soft-foreground">
                    <span className="font-semibold">Atenção:</span>
                    {alerts.map((alert) => (
                        <Link
                            key={alert.label}
                            href={alert.href}
                            className="underline underline-offset-2 hover:no-underline"
                        >
                            {alert.label}
                        </Link>
                    ))}
                </div>
            )}
        </section>
    );
}
