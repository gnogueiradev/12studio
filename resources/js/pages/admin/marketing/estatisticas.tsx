import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import {
    VisitNowCards,
    useLiveVisits,
} from '@/components/admin/visit-now-cards';
import { VisitsChart } from '@/components/admin/visits-chart';
import { RankedList, formatCount } from '@/components/admin/visits-lists';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { stats } from '@/routes/admin/marketing';
import {
    counting as countingRoute,
    journeys as journeysRoute,
} from '@/routes/admin/marketing/stats';
import type { DashboardVisits } from '@/types/dashboard';
import type { VisitFunnel, VisitReportData, VisitSample } from '@/types/visits';
import {
    countryLabel,
    deviceLabel,
    longDate,
    pathLabel,
    sourceLabel,
} from '@/types/visits';

type Props = {
    days: number;
    report: VisitReportData;
    /** O bloco "agora": vai-se buscando sozinho de 15 em 15 segundos. */
    live: DashboardVisits;
    /** Só o dono liga ou desliga a contagem e o percurso. */
    canToggle: boolean;
};

const RANGES = [7, 30, 90];

/** 150 → "2 min 30 s". */
function duration(seconds: number): string {
    const minutes = Math.floor(seconds / 60);
    const rest = seconds % 60;

    return minutes > 0 ? `${minutes} min ${rest} s` : `${rest} s`;
}

/**
 * As visitas da loja: entradas por dia, páginas, origens, aparelhos, países, o
 * funil e o percurso de quem aceitou "Estatísticas". Só números agregados.
 */
export default function Visits({ days, report, live, canToggle }: Props) {
    const hasHistory = report.enabled || report.since !== null;
    useLiveVisits('live', live.enabled);

    return (
        <>
            <Head title="Visitas" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Visitas"
                    description="Quantas pessoas entram na loja, por onde andam e onde desistem. Só números totais, sem identificar ninguém."
                >
                    <nav aria-label="Período" className="flex gap-1">
                        {RANGES.map((range) => (
                            <Button
                                key={range}
                                asChild
                                size="sm"
                                variant={range === days ? 'default' : 'outline'}
                            >
                                <Link
                                    href={stats({ query: { dias: range } })}
                                    preserveScroll
                                    aria-current={
                                        range === days ? 'true' : undefined
                                    }
                                >
                                    {range} dias
                                </Link>
                            </Button>
                        ))}
                    </nav>
                </PageHeader>

                <div className="grid gap-4 lg:grid-cols-2">
                    <StatsSwitch
                        title="Contar visitas"
                        enabled={report.enabled}
                        canToggle={canToggle}
                        url={countingRoute().url}
                        onText="Contamos entradas, páginas vistas, origem, aparelho e país, só em números totais, sem cookies e sem guardar o IP."
                        offText="Desligado, a loja não conta nada e os números ficam parados."
                        reminder="Liga só depois de a política de privacidade falar das estatísticas (pontos 1 a 3 das alterações às páginas legais)."
                    />
                    <StatsSwitch
                        title="Percurso das visitas (com consentimento)"
                        enabled={report.journeys}
                        canToggle={canToggle}
                        blocked={!report.enabled}
                        url={journeysRoute().url}
                        onText="De quem aceitar «Estatísticas» no aviso de cookies, guardamos as páginas que viu, por ordem. Saem aos 90 dias."
                        offText="Desligado, o aviso de cookies não oferece «Estatísticas» e não se guarda nenhum percurso."
                        reminder="Liga só depois de a política de privacidade falar do percurso e dos cookies opcionais «Estatísticas» (ponto 4). Só se liga com a contagem ligada."
                    />
                </div>

                {live.enabled && <VisitNowCards visits={live} linked={false} />}

                {!report.enabled && (
                    <Panel title="A contagem está desligada">
                        <p className="text-sm text-muted-foreground">
                            {report.since !== null
                                ? `Os números abaixo são do histórico, desde ${longDate(report.since)}. Não entra nada de novo.`
                                : 'Liga «Contar visitas» para começar a ver números aqui.'}
                        </p>
                    </Panel>
                )}

                {hasHistory && (
                    <>
                        <Panel
                            title="Entradas por dia"
                            aside={
                                <span className="text-muted-foreground">
                                    últimos {days} dias
                                </span>
                            }
                        >
                            <VisitsChart days={report.days} />
                        </Panel>

                        <Funnel funnel={report.funnel} />

                        <div className="grid items-start gap-4 lg:grid-cols-2">
                            <RankedList
                                title="Páginas mais vistas"
                                unit="Vistas"
                                rows={report.pages.map((page) => ({
                                    key: page.path,
                                    label: pathLabel(page.path),
                                    value: page.views,
                                }))}
                            />
                            <RankedList
                                title="De onde vêm"
                                unit="Entradas"
                                rows={report.sources.map((row) => ({
                                    key: row.source,
                                    label: sourceLabel(row.source),
                                    value: row.entries,
                                }))}
                            />
                            <RankedList
                                title="Aparelhos"
                                unit="Entradas"
                                rows={report.devices.map((row) => ({
                                    key: row.device,
                                    label: deviceLabel(row.device),
                                    value: row.entries,
                                }))}
                            />
                            <RankedList
                                title="Países"
                                unit="Entradas"
                                rows={report.countries.map((row) => ({
                                    key: row.country,
                                    label: countryLabel(row.country),
                                    value: row.entries,
                                }))}
                            />
                        </div>

                        <Journeys
                            journeys={report.journeys}
                            sample={report.sample}
                            entries={report.funnel.entries}
                        />
                    </>
                )}
            </div>
        </>
    );
}

type SwitchProps = {
    title: string;
    enabled: boolean;
    canToggle: boolean;
    /** Sem a contagem ligada, o percurso não se pode ligar. */
    blocked?: boolean;
    url: string;
    onText: string;
    offText: string;
    /** O que tem de estar nos textos legais antes de ligar. */
    reminder: string;
};

function StatsSwitch({
    title,
    enabled,
    canToggle,
    blocked = false,
    url,
    onText,
    offText,
    reminder,
}: SwitchProps) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string>();

    const toggle = () => {
        setBusy(true);
        setError(undefined);
        router.post(
            url,
            { enabled: !enabled },
            {
                preserveScroll: true,
                onError: (errors) => setError(errors.enabled),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Panel
            title={title}
            description={reminder}
            aside={enabled ? 'Ligado' : 'Desligado'}
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    {enabled ? onText : offText}
                </p>
                {canToggle ? (
                    <Button
                        size="sm"
                        variant={enabled ? 'outline' : 'default'}
                        disabled={busy || (blocked && !enabled)}
                        onClick={toggle}
                    >
                        {busy && <Spinner />}
                        {enabled ? 'Desligar' : 'Ligar'}
                    </Button>
                ) : (
                    <p className="text-xs text-muted-foreground">
                        Só o dono o pode mudar.
                    </p>
                )}
            </div>
            <InputError message={error} className="mt-2" />
        </Panel>
    );
}

const FUNNEL_STEPS: { key: keyof VisitFunnel; label: string }[] = [
    { key: 'entries', label: 'Entraram' },
    { key: 'productViews', label: 'Viram um produto' },
    { key: 'carts', label: 'Puseram no carrinho' },
    { key: 'emails', label: 'Deram o email' },
    { key: 'accounts', label: 'Criaram conta' },
    { key: 'checkouts', label: 'Foram pagar' },
    { key: 'orders', label: 'Encomendaram' },
];

function Funnel({ funnel }: { funnel: VisitFunnel }) {
    const max = Math.max(...FUNNEL_STEPS.map((step) => funnel[step.key]), 1);

    return (
        <Panel
            title="Funil"
            description="Compara totais do mesmo período, não segue as mesmas pessoas."
        >
            <ul className="flex flex-col gap-3 text-sm">
                {FUNNEL_STEPS.map((step, index) => {
                    const value = funnel[step.key];

                    return (
                        <li key={step.key} className="flex flex-col gap-1">
                            <div className="flex items-baseline justify-between gap-3">
                                <span>
                                    {step.label}
                                    {step.key === 'productViews' && (
                                        <span className="text-xs text-muted-foreground">
                                            {' '}
                                            · páginas de produto vistas
                                        </span>
                                    )}
                                    {step.key === 'orders' && (
                                        <span className="text-xs text-muted-foreground">
                                            {' '}
                                            · inclui as à espera de pagamento
                                        </span>
                                    )}
                                </span>
                                <span className="flex-none tabular-nums">
                                    {formatCount(value)}
                                    {index > 0 && funnel.entries > 0 && (
                                        <span className="ml-2 text-xs text-muted-foreground">
                                            {Math.round(
                                                (value / funnel.entries) * 100,
                                            )}
                                            %
                                        </span>
                                    )}
                                </span>
                            </div>
                            <span
                                aria-hidden
                                className={cn(
                                    'h-2 rounded-full',
                                    index === 0
                                        ? 'bg-gold'
                                        : 'bg-secondary-hover',
                                )}
                                style={{ width: `${(value / max) * 100}%` }}
                            />
                        </li>
                    );
                })}
            </ul>
        </Panel>
    );
}

function Journeys({
    journeys,
    sample,
    entries,
}: {
    journeys: boolean;
    sample: VisitSample;
    entries: number;
}) {
    if (!journeys && sample.visits === 0) {
        return (
            <Panel title="Percurso (com consentimento)">
                <p className="text-sm text-muted-foreground">
                    Mostra a página onde as pessoas saem e os percursos mais
                    comuns, só de quem aceitar «Estatísticas» no aviso de
                    cookies. Liga «Percurso das visitas» acima para o ver aqui.
                </p>
            </Panel>
        );
    }

    return (
        <Panel
            title="Percurso (com consentimento)"
            description={`Com base em ${formatCount(sample.visits)} de ${formatCount(entries)} visitas (quem aceitou estatísticas).`}
            aside={
                sample.visits > 0 ? (
                    <span className="text-muted-foreground">
                        Tempo médio: {duration(sample.avgSeconds)}
                    </span>
                ) : undefined
            }
        >
            {sample.visits === 0 ? (
                <p className="text-sm text-muted-foreground">
                    Ainda ninguém aceitou «Estatísticas» neste período.
                </p>
            ) : (
                <div className="grid items-start gap-6 lg:grid-cols-2">
                    <div>
                        <h3 className="mb-2 text-xs font-medium text-muted-foreground">
                            Onde saem
                        </h3>
                        <ul className="flex flex-col gap-2 text-sm">
                            {sample.exits.map((row) => (
                                <li
                                    key={row.path}
                                    className="flex items-baseline justify-between gap-3"
                                >
                                    <span className="min-w-0 truncate">
                                        {pathLabel(row.path)}
                                    </span>
                                    <span className="flex-none tabular-nums">
                                        {formatCount(row.visits)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                    <div>
                        <h3 className="mb-2 text-xs font-medium text-muted-foreground">
                            Percursos mais comuns (as 3 primeiras páginas)
                        </h3>
                        <ul className="flex flex-col gap-2 text-sm">
                            {sample.paths.map((row) => (
                                <li
                                    key={row.steps.join('>')}
                                    className="flex items-baseline justify-between gap-3"
                                >
                                    <span className="min-w-0 truncate">
                                        {row.steps.map(pathLabel).join(' → ')}
                                    </span>
                                    <span className="flex-none tabular-nums">
                                        {formatCount(row.visits)}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    </div>
                </div>
            )}
        </Panel>
    );
}
