import { Link, router } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { useEffect } from 'react';
import { StatCard } from '@/components/admin/stat-card';
import { stats as visitsPage } from '@/routes/admin/marketing';
import type { DashboardVisits } from '@/types/dashboard';
import { longDate } from '@/types/visits';

/** De quanto em quanto tempo o bloco "agora" se atualiza sozinho. */
const LIVE_INTERVAL_MS = 15_000;

/**
 * Vai buscando só a prop `prop` (o bloco "agora") de 15 em 15 segundos,
 * enquanto a contagem estiver ligada. O servidor só calcula essa prop numa
 * recarga parcial, e o Inertia abranda o ritmo com o separador escondido.
 *
 * `router.poll` e não `usePoll`: o `usePoll` devolve um start/stop novo a cada
 * render, e um efeito que dependa deles recomeçava a contagem dos 15 s sempre
 * que a página se redesenhava.
 */
export function useLiveVisits(prop: string, enabled: boolean): void {
    useEffect(() => {
        if (!enabled) {
            return;
        }

        const poll = router.poll(LIVE_INTERVAL_MS, { only: [prop] });

        return () => poll.destroy();
    }, [prop, enabled]);
}

/**
 * Os dois cartões das visitas: quem está na loja agora e as entradas de hoje
 * (contra ontem à mesma hora). No painel ligam à página "Visitas"; na própria
 * página não (`linked={false}`). Com a contagem desligada dizem-no, em vez de
 * mostrarem zeros que enganam.
 */
export function VisitNowCards({
    visits,
    linked = true,
}: {
    visits: DashboardVisits;
    linked?: boolean;
}) {
    const wrap = (card: ReactNode) =>
        linked ? (
            <Link href={visitsPage()} className="block">
                {card}
            </Link>
        ) : (
            <div>{card}</div>
        );

    if (!visits.enabled) {
        return (
            <div className="grid gap-4 sm:grid-cols-2">
                {wrap(
                    <StatCard
                        label="Online agora"
                        value="—"
                        hint="A contagem está desligada"
                    />,
                )}
                {wrap(
                    <StatCard
                        label="Entradas hoje"
                        value="—"
                        hint={
                            visits.since
                                ? `A contagem está desligada · histórico desde ${longDate(visits.since)}`
                                : 'A contagem está desligada'
                        }
                    />,
                )}
            </div>
        );
    }

    const delta = visits.entriesToday - visits.entriesYesterdaySameHour;

    return (
        <div className="grid gap-4 sm:grid-cols-2">
            {wrap(
                <StatCard
                    label="Online agora"
                    value={String(visits.online.total)}
                    hint={
                        visits.online.product === 1
                            ? '1 numa página de produto'
                            : `${visits.online.product} em páginas de produto`
                    }
                />,
            )}
            {wrap(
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
                />,
            )}
        </div>
    );
}
