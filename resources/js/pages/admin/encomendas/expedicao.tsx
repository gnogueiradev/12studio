import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { index, show } from '@/routes/admin/encomendas';
import { etiquetas, registar } from '@/routes/admin/encomendas/expedicao';
import type { Paginated } from '@/types/pagination';

type Row = {
    id: number;
    number: string;
    customer: string;
    address: { line1?: string; city?: string };
    tracking: string | null;
};

export default function Dispatch({ orders }: { orders: Paginated<Row> }) {
    const [selection, setSelection] = useState<number[]>([]);
    const [tracking, setTracking] = useState<Record<number, string>>({});
    const form = useForm({
        shipments: [] as { id: number; tracking: string }[],
    });
    const selected = orders.data.filter((row) => selection.includes(row.id));
    const shipments = selected.map((row) => ({
        id: row.id,
        tracking: (tracking[row.id] ?? row.tracking ?? '').trim(),
    }));
    const labelsUrl = etiquetas({
        query: { ids: selected.map((row) => row.id) },
    }).url;

    return (
        <div className="space-y-4 p-4">
            <Head title="Expedição em lote" />
            <PageHeader
                title="Expedição em lote"
                description="Seleciona encomendas prontas, imprime as moradas e regista o seguimento."
            >
                <Button asChild variant="outline">
                    <Link href={index()}>Encomendas</Link>
                </Button>
            </PageHeader>
            <Panel title="Prontas a expedir">
                {orders.data.length === 0 && (
                    <p className="text-sm text-muted-foreground">
                        Sem encomendas com morada prontas a expedir.
                    </p>
                )}
                <form
                    className="space-y-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.transform(() => ({ shipments }));
                        form.post(registar().url, {
                            preserveScroll: true,
                            onSuccess: () => {
                                setSelection([]);
                                setTracking({});
                            },
                        });
                    }}
                >
                    <div className="divide-y">
                        {orders.data.map((row) => (
                            <div
                                key={row.id}
                                className="grid items-center gap-2 py-3 text-sm sm:grid-cols-[auto_1.2fr_1fr]"
                            >
                                <Checkbox
                                    aria-label={'Selecionar ' + row.number}
                                    checked={selection.includes(row.id)}
                                    onCheckedChange={(checked) =>
                                        setSelection((selectedIds) =>
                                            checked
                                                ? [...selectedIds, row.id]
                                                : selectedIds.filter(
                                                      (id) => id !== row.id,
                                                  ),
                                        )
                                    }
                                />
                                <div>
                                    <Link
                                        className="font-medium underline underline-offset-4"
                                        href={show(row.id)}
                                    >
                                        {row.number}
                                    </Link>
                                    <p>
                                        {row.customer} ·{' '}
                                        {[row.address.line1, row.address.city]
                                            .filter(Boolean)
                                            .join(', ')}
                                    </p>
                                </div>
                                <Input
                                    aria-label={'Seguimento de ' + row.number}
                                    maxLength={100}
                                    placeholder="Número de seguimento"
                                    value={
                                        tracking[row.id] ?? row.tracking ?? ''
                                    }
                                    onChange={(event) =>
                                        setTracking((current) => ({
                                            ...current,
                                            [row.id]: event.target.value,
                                        }))
                                    }
                                />
                            </div>
                        ))}
                    </div>
                    <InputError message={Object.values(form.errors)[0]} />
                    {orders.data.length > 0 && (
                        <div className="flex flex-wrap gap-2">
                            {selected.length > 0 && (
                                <Button asChild variant="outline">
                                    <a
                                        href={labelsUrl}
                                        target="_blank"
                                        rel="noreferrer"
                                    >
                                        Imprimir etiquetas ({selected.length})
                                    </a>
                                </Button>
                            )}
                            <Button
                                type="submit"
                                disabled={
                                    shipments.length === 0 ||
                                    shipments.some((line) => !line.tracking) ||
                                    form.processing
                                }
                            >
                                Marcar selecionadas como enviadas
                            </Button>
                        </div>
                    )}
                </form>
                <Pagination page={orders} noun="encomendas" />
            </Panel>
        </div>
    );
}
