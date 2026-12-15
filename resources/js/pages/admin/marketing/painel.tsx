import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { MarketingResults } from '@/components/admin/marketing-results';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { SeasonalCalendar } from '@/components/admin/seasonal-calendar';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { formatCents } from '@/lib/money';
import { label } from '@/lib/options';
import {
    cartReminder as cartReminderRoute,
    rules as rulesRoute,
    tracking,
    viewTracking as viewTrackingRoute,
} from '@/routes/admin/marketing';
import { index as automationsIndex } from '@/routes/admin/marketing/automations';
import { edit as editCampaign } from '@/routes/admin/newsletter';
import type {
    MarketingCalendar,
    MarketingDashboardAutomation,
    MarketingMonth,
} from '@/types/marketing';
import { EMAIL_FAMILIES } from '@/types/marketing';

type Props = {
    month: { current: MarketingMonth; previous: MarketingMonth };
    scheduled: { id: number; subject: string; scheduledAt: string | null }[];
    automations: MarketingDashboardAutomation[];
    calendar: MarketingCalendar;
    statsDays: number;
    clickTracking: boolean;
    viewTracking: boolean;
    cartReminderWithoutConsent: boolean;
    /** Só o dono liga ou desliga a medição e muda as regras de envio. */
    canToggle: boolean;
    sendingRules: SendingRulesProps;
};

type SendingRulesProps = {
    opens: number;
    /** A hora a que se pára: envia-se até às `closes` − 1 h 59. */
    closes: number;
    daily_cap: number;
    limits: {
        opens: [number, number];
        closes: [number, number];
        daily_cap: [number, number];
    };
};

/** "2026-12" → "dezembro de 2026". */
function monthName(value: string): string {
    const [year, month] = value.split('-').map(Number);

    return new Intl.DateTimeFormat('pt-PT', {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, 1)));
}

function sentTotal(month: MarketingMonth): number {
    return Object.values(month.sent_by_family).reduce(
        (sum, count) => sum + count,
        0,
    );
}

/**
 * O painel de Marketing: o mês em curso ao lado do anterior, o que está
 * agendado, as automações ligadas e o interruptor da medição de cliques.
 * Só números: nenhum endereço aparece nesta página.
 */
export default function MarketingDashboard({
    month,
    scheduled,
    automations,
    calendar,
    statsDays,
    clickTracking,
    viewTracking,
    cartReminderWithoutConsent,
    canToggle,
    sendingRules,
}: Props) {
    return (
        <>
            <Head title="Marketing" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Marketing"
                    description="O mês em curso e o anterior, o que está agendado e as automações ligadas."
                />

                <TrackingSwitch enabled={clickTracking} canToggle={canToggle} />

                <ViewTrackingSwitch
                    enabled={viewTracking}
                    canToggle={canToggle}
                />

                <CartReminderSwitch
                    enabled={cartReminderWithoutConsent}
                    canToggle={canToggle}
                />

                <SendingRulesPanel rules={sendingRules} canToggle={canToggle} />

                <SeasonalCalendar calendar={calendar} />

                <div className="grid gap-4 lg:grid-cols-2">
                    <MonthPanel
                        title={monthName(month.current.label)}
                        month={month.current}
                    />
                    <MonthPanel
                        title={monthName(month.previous.label)}
                        month={month.previous}
                    />
                </div>

                <Panel
                    title="Campanhas agendadas"
                    description="Saem sozinhas à hora marcada (hora de Lisboa)."
                >
                    {scheduled.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Nenhuma campanha agendada.
                        </p>
                    ) : (
                        <ul className="flex flex-col gap-2 text-sm">
                            {scheduled.map((campaign) => (
                                <li
                                    key={campaign.id}
                                    className="flex flex-wrap items-baseline justify-between gap-2"
                                >
                                    <Link
                                        href={editCampaign(campaign.id)}
                                        className="font-medium hover:underline"
                                    >
                                        {campaign.subject}
                                    </Link>
                                    <span className="text-muted-foreground tabular-nums">
                                        {campaign.scheduledAt ?? '—'}
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>

                <Panel
                    title="Automações ligadas"
                    description={`Os últimos ${statsDays} dias.`}
                    aside={
                        <Link
                            href={automationsIndex()}
                            className="text-muted-foreground hover:underline"
                        >
                            Ver todas
                        </Link>
                    }
                >
                    {automations.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            Nenhuma automação ligada.
                        </p>
                    ) : (
                        <ul className="flex flex-col gap-3 text-sm">
                            {automations.map((automation) => (
                                <li
                                    key={automation.key}
                                    className="flex flex-col gap-1"
                                >
                                    <span className="font-medium">
                                        {automation.label}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {automation.stats.sent} saíram ·{' '}
                                        {automation.stats.waiting} à espera
                                    </span>
                                    <MarketingResults
                                        stats={automation.results}
                                        clickTracking={clickTracking}
                                        className="tabular-nums"
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>
        </>
    );
}

function MonthPanel({
    title,
    month,
}: {
    title: string;
    month: MarketingMonth;
}) {
    const families = EMAIL_FAMILIES.filter(
        (family) => (month.sent_by_family[family.value] ?? 0) > 0,
    );

    return (
        <Panel title={title} aside={`${sentTotal(month)} emails enviados`}>
            <div className="flex flex-col gap-3 text-sm">
                <dl className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                    <Figure
                        title="Pessoas que clicaram"
                        value={month.clickers}
                    />
                    <Figure title="Compras atribuídas" value={month.orders} />
                    <Figure
                        title="Receita atribuída"
                        value={formatCents(month.revenue_cents)}
                    />
                    <Figure
                        title="Inscrições novas"
                        value={month.new_subscriptions}
                    />
                    <Figure title="Cancelamentos" value={month.unsubscribes} />
                </dl>
                <p className="text-xs text-muted-foreground">
                    {families.length === 0
                        ? 'Nenhum email enviado.'
                        : `Enviados: ${families
                              .map(
                                  (family) =>
                                      `${label(EMAIL_FAMILIES, family.value)} ${month.sent_by_family[family.value]}`,
                              )
                              .join(', ')}.`}
                </p>
            </div>
        </Panel>
    );
}

function Figure({ title, value }: { title: string; value: number | string }) {
    return (
        <div className="rounded-lg bg-muted/50 px-3 py-2">
            <dt className="text-xs text-muted-foreground">{title}</dt>
            <dd className="text-lg font-semibold tabular-nums">{value}</dd>
        </div>
    );
}

/**
 * O interruptor da medição de cliques. Só o dono o muda (o servidor pede-lhe
 * a password); os outros veem o estado.
 */
function TrackingSwitch({
    enabled,
    canToggle,
}: {
    enabled: boolean;
    canToggle: boolean;
}) {
    const [busy, setBusy] = useState(false);

    const toggle = () => {
        setBusy(true);
        router.post(
            tracking().url,
            { enabled: !enabled },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <Panel
            title="Medição de cliques"
            description="Liga só depois de a política de privacidade falar dos cliques nos emails."
            aside={enabled ? 'Ligada' : 'Desligada'}
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    {enabled
                        ? 'Os links dos emails de marketing e de cliente contam os cliques.'
                        : 'Desligada, os emails saem como sempre e não se contam cliques novos. Os links já enviados continuam a abrir. As compras até 7 dias depois de cliques já registados continuam a ser atribuídas.'}
                </p>
                {canToggle ? (
                    <Button
                        size="sm"
                        variant={enabled ? 'outline' : 'default'}
                        disabled={busy}
                        onClick={toggle}
                    >
                        {busy && <Spinner />}
                        {enabled ? 'Desligar' : 'Ligar'}
                    </Button>
                ) : (
                    <p className="text-xs text-muted-foreground">
                        Só o dono a pode mudar.
                    </p>
                )}
            </div>
        </Panel>
    );
}

/**
 * O interruptor do registo das visitas a produtos (o "Viu e não comprou").
 * Só o dono o muda (o servidor pede-lhe a password); os outros veem o estado.
 */
function ViewTrackingSwitch({
    enabled,
    canToggle,
}: {
    enabled: boolean;
    canToggle: boolean;
}) {
    const [busy, setBusy] = useState(false);

    const toggle = () => {
        setBusy(true);
        router.post(
            viewTrackingRoute().url,
            { enabled: !enabled },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <Panel
            title="Visitas a produtos"
            description="Liga só depois de a política de privacidade falar das visitas a produtos."
            aside={enabled ? 'Ligado' : 'Desligado'}
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    {enabled
                        ? 'Guardamos que produtos viu cada cliente com sessão iniciada, quantas vezes e quando. Sem cookies, sem endereço IP e sem convidados. Saem aos 90 dias.'
                        : 'Desligado, não se regista nenhuma visita. As já registadas saem aos 90 dias. Serve ao lembrete "Viu e não comprou".'}
                </p>
                {canToggle ? (
                    <Button
                        size="sm"
                        variant={enabled ? 'outline' : 'default'}
                        disabled={busy}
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
        </Panel>
    );
}

/**
 * O interruptor do lembrete do carrinho a quem não recusou. Só o dono o muda
 * (o servidor pede-lhe a password); os outros veem o estado.
 */
function CartReminderSwitch({
    enabled,
    canToggle,
}: {
    enabled: boolean;
    canToggle: boolean;
}) {
    const [busy, setBusy] = useState(false);

    const toggle = () => {
        setBusy(true);
        router.post(
            cartReminderRoute().url,
            { enabled: !enabled },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <Panel
            title="Lembrete a quem não recusou"
            description="Ligar só com parecer jurídico. Trata o lembrete como mensagem de serviço."
            aside={enabled ? 'Ligado' : 'Desligado'}
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    {enabled
                        ? 'O lembrete vai a quem deu o email e não recusou. A caixa do finalizar passa a ser de recusa.'
                        : 'O lembrete só vai a quem marcou a caixa, a clientes e a inscritos.'}
                </p>
                {canToggle ? (
                    <Button
                        size="sm"
                        variant={enabled ? 'outline' : 'default'}
                        disabled={busy}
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
        </Panel>
    );
}

/** As horas inclusivas de `min` a `max`. */
function range([min, max]: [number, number]): number[] {
    return Array.from({ length: max - min + 1 }, (_, i) => min + i);
}

/**
 * As horas e o limite de envio dos emails de marketing e de cliente. Qualquer
 * admin os vê; só o dono os muda (o servidor pede-lhe a password).
 */
function SendingRulesPanel({
    rules: current,
    canToggle,
}: {
    rules: SendingRulesProps;
    canToggle: boolean;
}) {
    const [opens, setOpens] = useState(current.opens);
    const [closes, setCloses] = useState(current.closes);
    const [dailyCap, setDailyCap] = useState(current.daily_cap);
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const save = () => {
        setBusy(true);
        setErrors({});
        router.post(
            rulesRoute().url,
            { opens, closes, daily_cap: dailyCap },
            {
                preserveScroll: true,
                onError: setErrors,
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Panel
            title="Horas e limite de envio"
            description="Valem para os emails de marketing e de cliente. Os de encomenda e de conta saem sempre logo."
            aside={`${current.opens}h00–${current.closes - 1}h59 · ${current.daily_cap} por dia`}
        >
            {canToggle ? (
                <div className="flex flex-col gap-3">
                    <div className="flex flex-wrap items-start gap-4">
                        <div className="grid gap-2">
                            <Label htmlFor="rules-opens">Começa às</Label>
                            <Select
                                value={String(opens)}
                                onValueChange={(v) => setOpens(Number(v))}
                            >
                                <SelectTrigger
                                    id="rules-opens"
                                    className="w-28"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {range(current.limits.opens).map((h) => (
                                        <SelectItem key={h} value={String(h)}>
                                            {h}h00
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.opens} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="rules-closes">Pára às</Label>
                            <Select
                                value={String(closes)}
                                onValueChange={(v) => setCloses(Number(v))}
                            >
                                <SelectTrigger
                                    id="rules-closes"
                                    className="w-28"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {range(current.limits.closes).map((h) => (
                                        <SelectItem key={h} value={String(h)}>
                                            {h}h00
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.closes} />
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="rules-cap">
                                Por pessoa e por dia
                            </Label>
                            <Select
                                value={String(dailyCap)}
                                onValueChange={(v) => setDailyCap(Number(v))}
                            >
                                <SelectTrigger id="rules-cap" className="w-32">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {range(current.limits.daily_cap).map(
                                        (n) => (
                                            <SelectItem
                                                key={n}
                                                value={String(n)}
                                            >
                                                {n}{' '}
                                                {n === 1 ? 'email' : 'emails'}
                                            </SelectItem>
                                        ),
                                    )}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.daily_cap} />
                        </div>
                        <Button
                            size="sm"
                            className="mt-[1.625rem]"
                            disabled={busy}
                            onClick={save}
                        >
                            {busy && <Spinner />}
                            Gravar
                        </Button>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Os emails que já estão à espera saem à hora que tinham
                        marcada e passam então pelas regras novas. As campanhas
                        novas só se agendam dentro destas horas.
                    </p>
                </div>
            ) : (
                <p className="text-xs text-muted-foreground">
                    Só o dono as pode mudar.
                </p>
            )}
        </Panel>
    );
}
