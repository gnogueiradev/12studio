import { Head, useForm, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { formatCentsIn } from '@/lib/money';
import type { ApprovedFile } from '@/types/order';

type Props = {
    status: 'pending' | 'accepted' | 'expired' | 'converted';
    scope: string | null;
    expiresAt: string;
    promisedOn: string | null;
    files: ApprovedFile[];
    action: string;
    snapshot: {
        items: {
            name: string;
            label: string | null;
            qty: number;
            unitCents: number;
            totalCents: number;
            vatRate: number;
        }[];
        shippingMethod: string | null;
        subtotalCents: number;
        shippingCents: number;
        discountCents: number;
        totalCents: number;
    };
};

const statusLabel: Record<Props['status'], string> = {
    pending: 'A aguardar a tua aprovação',
    accepted: 'Orçamento aprovado',
    expired: 'Validade terminada',
    converted: 'Orçamento convertido em encomenda',
};

const format = (cents: number) => formatCentsIn(cents, 'EUR');

export default function OrderQuote({
    status,
    scope,
    snapshot,
    expiresAt,
    promisedOn,
    files,
    action,
}: Props) {
    const form = useForm({});
    const { brand } = usePage().props;
    const dateTime = new Intl.DateTimeFormat('pt-PT', {
        dateStyle: 'medium',
        timeStyle: 'short',
        timeZone: 'Europe/Lisbon',
    });

    return (
        <main className="mx-auto flex min-h-screen max-w-2xl flex-col justify-center px-4 py-10 sm:px-8">
            <Head title="Orçamento" />
            <div className="space-y-6 rounded-2xl border bg-card p-5 sm:p-8">
                <header className="space-y-2">
                    {brand?.name && (
                        <p className="text-sm font-medium text-muted-foreground">
                            {brand.name}
                        </p>
                    )}
                    <h1 className="text-3xl font-semibold">Orçamento</h1>
                    <p role="status" className="text-sm font-medium">
                        {statusLabel[status]}
                    </p>
                    {status === 'pending' && (
                        <p className="text-sm text-muted-foreground">
                            Válido até {dateTime.format(new Date(expiresAt))}{' '}
                            (Lisboa)
                        </p>
                    )}
                    {promisedOn && (
                        <p className="text-sm">
                            Data prevista de expedição{' '}
                            <time dateTime={promisedOn}>
                                {promisedOn.split('-').reverse().join('/')}
                            </time>
                        </p>
                    )}
                </header>
                {scope && (
                    <p className="rounded-lg bg-muted p-3 text-sm whitespace-pre-wrap">
                        {scope}
                    </p>
                )}
                {files.length > 0 && (
                    <section
                        className="space-y-2 text-sm"
                        aria-label="Ficheiros do orçamento"
                    >
                        <h2 className="font-medium">
                            Ficheiros incluídos na aprovação
                        </h2>
                        <ul className="space-y-1">
                            {files.map((file) => (
                                <li key={file.id}>
                                    <a
                                        href={file.url}
                                        download
                                        className="break-all underline underline-offset-4"
                                    >
                                        {file.name}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                <div className="divide-y border-y">
                    {snapshot.items.map((item, index) => (
                        <div
                            key={index}
                            className="flex justify-between gap-4 py-3 text-sm"
                        >
                            <div>
                                <p className="font-medium">
                                    {item.name}
                                    {item.label && ' · ' + item.label}
                                </p>
                                <p className="text-muted-foreground">
                                    {item.qty} × {format(item.unitCents)} · IVA{' '}
                                    {item.vatRate}%
                                </p>
                            </div>
                            <p className="shrink-0">
                                {format(item.totalCents)}
                            </p>
                        </div>
                    ))}
                </div>
                <dl className="space-y-2 text-sm">
                    <div className="flex justify-between">
                        <dt>Subtotal</dt>
                        <dd>{format(snapshot.subtotalCents)}</dd>
                    </div>
                    <div className="flex justify-between gap-4">
                        <dt>
                            Portes
                            {snapshot.shippingMethod &&
                                ' · ' + snapshot.shippingMethod}
                        </dt>
                        <dd>{format(snapshot.shippingCents)}</dd>
                    </div>
                    {snapshot.discountCents > 0 && (
                        <div className="flex justify-between">
                            <dt>Desconto</dt>
                            <dd>−{format(snapshot.discountCents)}</dd>
                        </div>
                    )}
                    <div className="flex justify-between border-t pt-2 text-base font-semibold">
                        <dt>Total com IVA</dt>
                        <dd>{format(snapshot.totalCents)}</dd>
                    </div>
                </dl>
                {status === 'pending' && (
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(action);
                        }}
                    >
                        <Button
                            type="submit"
                            className="rounded-full"
                            disabled={form.processing}
                        >
                            Aprovar orçamento
                        </Button>
                    </form>
                )}
            </div>
        </main>
    );
}
