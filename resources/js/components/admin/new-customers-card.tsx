import { Link } from '@inertiajs/react';
import { cn } from '@/lib/utils';
import { index as customersIndex } from '@/routes/admin/clientes';
import type { DashboardCustomers } from '@/types/dashboard';

type Props = {
    customers: DashboardCustomers;
    /** Mês corrente por extenso ("dezembro"), o mesmo dos outros cartões. */
    month: string;
    className?: string;
};

/**
 * As fichas de cliente novas no painel: hoje, este mês e o total, lado a
 * lado. Leva aos Clientes ordenados pela ficha mais nova, onde se vê quem
 * são. Mesma moldura do `StatCard`, com três números em vez de um.
 */
export function NewCustomersCard({ customers, month, className }: Props) {
    const figures = [
        { label: 'Hoje', value: customers.today },
        {
            label: month.charAt(0).toUpperCase() + month.slice(1),
            value: customers.month,
        },
        { label: 'Total', value: customers.total },
    ];

    return (
        <div
            className={cn(
                'rounded-xl border border-border/60 bg-card p-4',
                className,
            )}
        >
            <div className="flex items-baseline justify-between gap-3">
                <p className="text-xs text-muted-foreground">
                    Clientes · fichas novas
                </p>
                <Link
                    href={customersIndex({ query: { ordem: 'criacao' } })}
                    className="text-xs font-medium hover:underline"
                >
                    Ver
                </Link>
            </div>
            <dl className="mt-2 grid grid-cols-3 gap-3">
                {figures.map((figure) => (
                    // O `dt` vem antes no HTML (a regra do `dl`), mas lê-se
                    // por baixo do número, como a linha de contexto do StatCard.
                    <div
                        key={figure.label}
                        className="flex min-w-0 flex-col-reverse"
                    >
                        <dt className="mt-2 truncate text-xs text-muted-foreground">
                            {figure.label}
                        </dt>
                        <dd className="text-3xl font-semibold tracking-tight tabular-nums">
                            {figure.value}
                        </dd>
                    </div>
                ))}
            </dl>
        </div>
    );
}
