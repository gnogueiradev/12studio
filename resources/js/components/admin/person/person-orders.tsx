import { Link } from '@inertiajs/react';
import { StatusBadge } from '@/components/admin/status-badge';
import { formatCents } from '@/lib/money';
import { label } from '@/lib/options';
import { show as showOrder } from '@/routes/admin/encomendas';
import type { PersonOrder } from '@/types/customer';
import {
    ORDER_STATUSES,
    PAYMENT_STATUSES,
    SALES_CHANNELS,
} from '@/types/order';

/**
 * As encomendas da pessoa, todas, em qualquer estado e canal, com a
 * atribuição. Cada linha leva à encomenda.
 */
export function PersonOrders({ orders }: { orders: PersonOrder[] }) {
    if (orders.length === 0) {
        return (
            <p className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                Nenhuma encomenda.
            </p>
        );
    }

    return (
        <ul className="flex flex-col divide-y divide-border/60">
            {orders.map((order) => (
                <li key={order.id}>
                    <Link
                        href={showOrder(order.id)}
                        className="flex flex-wrap items-center justify-between gap-3 py-3 hover:underline"
                    >
                        <span className="min-w-0">
                            <span className="block font-medium">
                                {order.orderNumber}
                            </span>
                            <span className="block text-xs text-muted-foreground">
                                {order.createdAt ?? '—'} ·{' '}
                                {label(SALES_CHANNELS, order.salesChannel)}
                            </span>
                            {order.attribution !== null && (
                                <span className="block text-xs text-muted-foreground">
                                    veio de: {order.attribution}
                                </span>
                            )}
                        </span>

                        <span className="flex flex-none flex-wrap items-center gap-2">
                            <StatusBadge
                                value={order.status}
                                label={label(ORDER_STATUSES, order.status)}
                            />
                            <StatusBadge
                                value={order.paymentStatus}
                                label={label(
                                    PAYMENT_STATUSES,
                                    order.paymentStatus,
                                )}
                            />
                            <span className="w-20 text-right tabular-nums">
                                {formatCents(order.totalCents)}
                            </span>
                        </span>
                    </Link>
                </li>
            ))}
        </ul>
    );
}
