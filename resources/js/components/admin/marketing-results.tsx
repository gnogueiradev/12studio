import { formatCents } from '@/lib/money';
import type { MarketingStats } from '@/types/marketing';

type Props = {
    stats: MarketingStats;
    /** O interruptor da medição de cliques (`marketing.click_tracking`). */
    clickTracking: boolean;
    className?: string;
};

/**
 * "N pessoas clicaram · M compras · X €". Com a medição desligada e sem
 * cliques, um "—" e a razão, e não zeros que parecem uma campanha que ninguém
 * abriu. Com cliques de antes de a desligar, mostram-se.
 */
export function MarketingResults({ stats, clickTracking, className }: Props) {
    if (!clickTracking && stats.clicks === 0) {
        return (
            <span className={className}>
                —
                <span className="block text-xs text-muted-foreground">
                    a medição de cliques está desligada
                </span>
            </span>
        );
    }

    const people =
        stats.clickers === 1
            ? '1 pessoa clicou'
            : `${stats.clickers} pessoas clicaram`;
    const orders = stats.orders === 1 ? '1 compra' : `${stats.orders} compras`;

    return (
        <span className={className}>
            {people} · {orders} · {formatCents(stats.revenue_cents)}
        </span>
    );
}
