import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { Button } from '@/components/ui/button';
import { formatCentsIn } from '@/lib/money';
import { index, show } from '@/routes/admin/encomendas';
import { refresh } from '@/routes/admin/encomendas/reconciliacao';

type Difference = {
    chargeId: string;
    orderId: number | null;
    orderNumber: string | null;
    orderTotalCents: number | null;
    orderCurrency: string | null;
    capturedCents: number;
    refundedCents: number;
    currency: string;
    issues: string[];
    stripeUrl: string;
};

type Props = {
    enabled: boolean;
    testMode: boolean;
    windowDays: number;
    report: {
        checkedAt?: string;
        checkedCount?: number;
        rows?: Difference[];
        failedAt: string | null;
    } | null;
};

const dateTime = new Intl.DateTimeFormat('pt-PT', {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'Europe/Lisbon',
});

export default function StripeReconciliation({
    enabled,
    testMode,
    windowDays,
    report,
}: Props) {
    const [requesting, setRequesting] = useState(false);
    const rows = report?.rows ?? [];

    return (
        <div className="space-y-4 p-4">
            <Head title="Reconciliação Stripe" />
            <PageHeader
                title="Reconciliação Stripe"
                description={
                    'Pagamentos e reembolsos dos últimos ' +
                    windowDays +
                    ' dias comparados com as encomendas.'
                }
            >
                <Button asChild variant="outline" className="rounded-full">
                    <Link href={index()}>Encomendas</Link>
                </Button>
                {enabled && (
                    <Button
                        variant="outline"
                        className="rounded-full"
                        onClick={() => router.reload({ only: ['report'] })}
                    >
                        Atualizar resultados
                    </Button>
                )}
                {enabled && (
                    <Button
                        className="rounded-full"
                        disabled={requesting}
                        onClick={() =>
                            router.post(
                                refresh().url,
                                {},
                                {
                                    onStart: () => setRequesting(true),
                                    onFinish: () => setRequesting(false),
                                },
                            )
                        }
                    >
                        Pedir verificação
                    </Button>
                )}
            </PageHeader>
            <Panel
                title={
                    testMode
                        ? 'Conta Stripe em modo de teste'
                        : 'Última verificação'
                }
            >
                {!enabled ? (
                    <p className="text-sm text-muted-foreground">
                        A integração Stripe está desligada.
                    </p>
                ) : (
                    <div className="space-y-3">
                        {report?.failedAt && (
                            <p
                                role="status"
                                className="text-sm text-destructive"
                            >
                                A última tentativa falhou em{' '}
                                {dateTime.format(new Date(report.failedAt))}. Os
                                resultados abaixo são da última verificação
                                concluída.
                            </p>
                        )}
                        <p className="text-sm text-muted-foreground">
                            {report?.checkedAt
                                ? dateTime.format(new Date(report.checkedAt)) +
                                  ' · ' +
                                  report.checkedCount +
                                  ' cobranças verificadas · ' +
                                  rows.length +
                                  ' divergências'
                                : 'Ainda não há uma verificação concluída.'}
                        </p>
                        {rows.length > 0 && (
                            <div className="divide-y rounded-lg border">
                                {rows.map((row) => (
                                    <div
                                        key={row.chargeId}
                                        className="grid gap-3 p-4 text-sm sm:grid-cols-[minmax(0,1.4fr)_1fr_auto]"
                                    >
                                        <div>
                                            {row.orderId ? (
                                                <Link
                                                    className="font-medium underline underline-offset-4"
                                                    href={show(row.orderId)}
                                                >
                                                    {row.orderNumber}
                                                </Link>
                                            ) : (
                                                <p className="font-medium">
                                                    Cobrança sem encomenda
                                                </p>
                                            )}
                                            <p className="mt-1 text-muted-foreground">
                                                {row.issues.join(' · ')}
                                            </p>
                                        </div>
                                        <div>
                                            <p>
                                                Cobrado no Stripe{' '}
                                                {formatCentsIn(
                                                    row.capturedCents,
                                                    row.currency,
                                                )}
                                            </p>
                                            {row.refundedCents > 0 && (
                                                <p>
                                                    Reembolsado{' '}
                                                    {formatCentsIn(
                                                        row.refundedCents,
                                                        row.currency,
                                                    )}
                                                </p>
                                            )}
                                            {row.orderTotalCents !== null &&
                                                row.orderCurrency && (
                                                    <p>
                                                        Total da encomenda{' '}
                                                        {formatCentsIn(
                                                            row.orderTotalCents,
                                                            row.orderCurrency,
                                                        )}
                                                    </p>
                                                )}
                                        </div>
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                        >
                                            <a
                                                href={row.stripeUrl}
                                                target="_blank"
                                                rel="noreferrer"
                                            >
                                                Abrir no Stripe
                                            </a>
                                        </Button>
                                    </div>
                                ))}
                            </div>
                        )}
                    </div>
                )}
            </Panel>
        </div>
    );
}
