import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { MarketingResults } from '@/components/admin/marketing-results';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { StatusBadge } from '@/components/admin/status-badge';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { label } from '@/lib/options';
import {
    disable,
    enable,
    settings,
} from '@/routes/admin/marketing/automations';
import { edit as editTemplate } from '@/routes/admin/marketing/templates';
import type { AutomationRow } from '@/types/marketing';
import { EMAIL_FAMILIES, SKIP_REASONS } from '@/types/marketing';

type Props = {
    automations: AutomationRow[];
    statsDays: number;
    clickTracking: boolean;
};

/** "1 email" / "3 emails". */
function emails(count: number): string {
    return count === 1 ? '1 email' : `${count} emails`;
}

function stateText(automation: AutomationRow): string {
    if (automation.external) {
        return 'Liga-se aqui ou nas definições da montra.';
    }

    if (automation.enabled) {
        return `Ligada desde ${automation.enabledAt ?? '—'}${automation.changedBy ? ` por ${automation.changedBy}` : ''}.`;
    }

    return automation.changedBy
        ? `Desligada por ${automation.changedBy}.`
        : 'Nunca foi ligada.';
}

/**
 * As famílias, por extenso. Cliente e marketing juntas são a regra do
 * carrinho e do pagamento abandonados: marketing só a quem não é cliente.
 */
function familiesText(families: string[]): string | null {
    if (families.length === 0) {
        return null;
    }

    if (
        families.length === 3 &&
        families.includes('customer') &&
        families.includes('marketing') &&
        families.includes('reminder')
    ) {
        return `${label(EMAIL_FAMILIES, 'reminder')} a quem marcou a caixa do checkout, ou ${label(EMAIL_FAMILIES, 'customer')}, ou ${label(EMAIL_FAMILIES, 'marketing')} a quem ainda não é cliente`;
    }

    if (
        families.length === 2 &&
        families.includes('customer') &&
        families.includes('marketing')
    ) {
        return `${label(EMAIL_FAMILIES, 'customer')}, ou ${label(EMAIL_FAMILIES, 'marketing')} a quem ainda não é cliente`;
    }

    return families.map((family) => label(EMAIL_FAMILIES, family)).join(', ');
}

/**
 * As automações: os emails que a loja manda sozinha. Todas nascem
 * desligadas; ligar mostra antes quantos emails saem já. Nenhum endereço
 * aparece nesta página.
 */
export default function AutomationsIndex({
    automations,
    statsDays,
    clickTracking,
}: Props) {
    const [confirming, setConfirming] = useState<string | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    // O erro é deste diálogo: não passa para o de outra automação.
    const [enableError, setEnableError] = useState<string | null>(null);
    const pending =
        automations.find((automation) => automation.key === confirming) ?? null;

    const openDialog = (key: string | null) => {
        setEnableError(null);
        setConfirming(key);
    };

    const turnOn = () => {
        // Sem contagem não se liga: quem liga vê sempre quantos saem.
        if (pending === null || pending.dueCount === null) {
            return;
        }

        setBusy(pending.key);
        setEnableError(null);
        router.post(
            enable(pending.key).url,
            { expected: pending.dueCount },
            {
                preserveScroll: true,
                // Com erro, o diálogo fica aberto com o número novo.
                onSuccess: () => openDialog(null),
                onError: (errors) => setEnableError(errors.expected ?? null),
                onFinish: () => setBusy(null),
            },
        );
    };

    const turnOff = (automation: AutomationRow) => {
        setBusy(automation.key);
        router.post(
            disable(automation.key).url,
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusy(null),
            },
        );
    };

    return (
        <>
            <Head title="Automações" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Automações"
                    description="Os emails que a loja manda sozinha. Todas nascem desligadas, e cada email passa pelas mesmas regras da caixa de saída."
                />

                {automations.map((automation) => (
                    <AutomationPanel
                        key={automation.key}
                        automation={automation}
                        statsDays={statsDays}
                        clickTracking={clickTracking}
                        busy={busy === automation.key}
                        onEnable={() => openDialog(automation.key)}
                        onDisable={() => turnOff(automation)}
                    />
                ))}

                <ConfirmDialog
                    open={pending !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            openDialog(null);
                        }
                    }}
                    title={
                        pending === null ? 'Ligar' : `Ligar: ${pending.label}`
                    }
                    description={
                        pending === null ? null : (
                            <div className="flex flex-col gap-2">
                                <p>
                                    {pending.dueCount === null
                                        ? 'Não deu para contar os emails desta automação. Tenta outra vez mais tarde.'
                                        : pending.dueCount === 0
                                          ? 'Ao ligar, não sai nenhum email já. Os próximos saem quando houver a quem os mandar.'
                                          : `Ao ligar, saem já ${emails(pending.dueCount)}.`}
                                </p>
                                <InputError
                                    message={enableError ?? undefined}
                                />
                            </div>
                        )
                    }
                    confirmLabel="Ligar"
                    processing={pending !== null && busy === pending.key}
                    onConfirm={turnOn}
                />
            </div>
        </>
    );
}

function AutomationPanel({
    automation,
    statsDays,
    clickTracking,
    busy,
    onEnable,
    onDisable,
}: {
    automation: AutomationRow;
    statsDays: number;
    clickTracking: boolean;
    busy: boolean;
    onEnable: () => void;
    onDisable: () => void;
}) {
    const families = familiesText(automation.families);

    return (
        <Panel
            title={automation.label}
            description={automation.description}
            aside={
                <StatusBadge
                    value={automation.enabled ? 'on' : 'off'}
                    label={automation.enabled ? 'Ligada' : 'Desligada'}
                    tone={automation.enabled ? 'success' : 'neutral'}
                />
            }
        >
            <div className="flex flex-col gap-4">
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="text-sm text-muted-foreground">
                        {stateText(automation)}
                        {families !== null &&
                            ` ${automation.families.length === 1 ? 'Família' : 'Famílias'}: ${families}.`}
                    </p>
                    {automation.enabled ? (
                        <Button
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={onDisable}
                        >
                            {busy && <Spinner />}
                            Desligar
                        </Button>
                    ) : (
                        <Button
                            size="sm"
                            disabled={busy || automation.dueCount === null}
                            onClick={onEnable}
                        >
                            Ligar
                        </Button>
                    )}
                </div>

                <Numbers
                    automation={automation}
                    statsDays={statsDays}
                    clickTracking={clickTracking}
                />

                {automation.templates.length > 0 && (
                    <div className="flex flex-wrap items-center gap-2 text-sm">
                        <span className="text-muted-foreground">
                            {automation.templates.length === 1
                                ? 'Template:'
                                : 'Templates:'}
                        </span>
                        {automation.templates.map((template) => (
                            <Button
                                key={template.key}
                                variant="outline"
                                size="sm"
                                asChild
                            >
                                <Link href={editTemplate(template.key)}>
                                    {template.label}
                                </Link>
                            </Button>
                        ))}
                    </div>
                )}

                {automation.settings !== null && (
                    <ReviewUrlForm
                        automationKey={automation.key}
                        url={automation.settings.url}
                    />
                )}
            </div>
        </Panel>
    );
}

function Numbers({
    automation,
    statsDays,
    clickTracking,
}: {
    automation: AutomationRow;
    statsDays: number;
    clickTracking: boolean;
}) {
    const { stats } = automation;
    const skipped = Object.entries(stats.skipped);

    return (
        <div className="flex flex-col gap-2 text-sm">
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <Figure title="Agendados" value={stats.scheduled} />
                <Figure title="Saíram" value={stats.sent} />
                <Figure title="À espera" value={stats.waiting} />
                <Figure
                    title={
                        automation.enabled ? 'Por agendar' : 'Se ligares agora'
                    }
                    value={automation.dueCount}
                />
            </dl>
            <p className="text-sm">
                <MarketingResults
                    stats={automation.results}
                    clickTracking={clickTracking}
                    className="tabular-nums"
                />
                <span className="text-xs text-muted-foreground">
                    {' '}
                    (nos últimos {statsDays} dias)
                </span>
            </p>
            <p className="text-xs text-muted-foreground">
                Agendados, saíram e à espera: nos últimos {statsDays} dias.{' '}
                {automation.dueCount === null
                    ? 'Não deu para contar os emails por sair; o erro ficou registado.'
                    : automation.enabled
                      ? `Por agendar no próximo varrimento: ${emails(automation.dueCount)}.`
                      : `Se ligares agora, saem ${emails(automation.dueCount)}.`}
            </p>
            {skipped.length > 0 && (
                <p className="text-xs text-muted-foreground">
                    Não saíram:{' '}
                    {skipped
                        .map(
                            ([reason, count]) =>
                                `${label(SKIP_REASONS, reason)} (${count})`,
                        )
                        .join(', ')}
                    .
                </p>
            )}
        </div>
    );
}

/** Um número; null é um "—" (a contagem falhou). */
function Figure({ title, value }: { title: string; value: number | null }) {
    return (
        <div className="rounded-lg bg-muted/50 px-3 py-2">
            <dt className="text-xs text-muted-foreground">{title}</dt>
            <dd className="text-lg font-semibold tabular-nums">
                {value ?? '—'}
            </dd>
        </div>
    );
}

/** Link externo para encomendas sem produtos do catálogo ou sem entrega registada. */
function ReviewUrlForm({
    automationKey,
    url,
}: {
    automationKey: string;
    url: string | null;
}) {
    const form = useForm<{ url: string }>({ url: url ?? '' });

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.put(settings(automationKey).url, {
            preserveScroll: true,
            // O que ficou gravado (sem os espaços das pontas), não o escrito.
            onSuccess: (page) => {
                const rows = page.props.automations as AutomationRow[];
                const saved =
                    rows.find((row) => row.key === automationKey)?.settings
                        ?.url ?? '';

                form.setData('url', saved);
                form.setDefaults('url', saved);
            },
        });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-2">
            <Label htmlFor={`${automationKey}-url`}>
                Link externo de opinião (opcional)
            </Label>
            <div className="flex flex-wrap gap-2">
                <Input
                    id={`${automationKey}-url`}
                    type="text"
                    inputMode="url"
                    placeholder="https://"
                    value={form.data.url}
                    onChange={(event) =>
                        form.setData('url', event.target.value)
                    }
                    maxLength={500}
                    className="min-w-0 flex-1"
                />
                <Button
                    type="submit"
                    variant="outline"
                    disabled={form.processing}
                >
                    {form.processing && <Spinner />}
                    Gravar
                </Button>
            </div>
            <p className="text-xs text-muted-foreground">
                Aplica-se a encomendas sem produtos do catálogo ou sem entrega
                registada. Se ficar vazio, o convite pede uma resposta por
                email.
            </p>
            <InputError message={form.errors.url} />
        </form>
    );
}
