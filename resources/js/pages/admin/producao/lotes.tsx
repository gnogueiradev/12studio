import { Head, Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { formatCents } from '@/lib/money';
import { producao } from '@/routes/admin';
import { destroy, record, store } from '@/routes/admin/producao/lotes';
import type { Paginated } from '@/types/pagination';

type Item = {
    id: number;
    name: string;
    qty: number;
    orderNumber: string;
    promisedOn: string | null;
    estimatedMinutes: number | null;
};
type Group = {
    key: string;
    material: string | null;
    color: string | null;
    items: Item[];
};
type Batch = {
    id: number;
    printer: string;
    spoolLabel: string | null;
    material: string | null;
    color: string | null;
    scheduledAt: string;
    completedAt: string | null;
    items: Item[];
    estimatedMinutes: number | null;
    estimatedGrams: number | null;
    estimatedCostCents: number | null;
    actualMinutes: number | null;
    actualGrams: number | null;
    actualCostCents: number | null;
};
type Props = {
    groups: Group[];
    printers: { id: number; name: string }[];
    spools: {
        id: number;
        label: string;
        group: string;
        availableGrams: number;
    }[];
    planned: Batch[];
    recent: Paginated<Batch>;
};

const selectClass =
    'h-9 w-full rounded-md border border-input bg-background px-2 text-sm';

export default function ProductionBatches({
    groups,
    printers,
    spools,
    planned,
    recent,
}: Props) {
    const [groupKey, setGroupKey] = useState(groups[0]?.key ?? '');
    const [filter, setFilter] = useState('');
    const form = useForm({
        printer_id: '',
        spool_id: '',
        scheduled_at: '',
        item_ids: [] as number[],
        estimated_minutes: '',
    });
    const group =
        groups.find((candidate) => candidate.key === groupKey) ?? groups[0];
    const visible = planned.filter(
        (batch) => filter === '' || batch.printer === filter,
    );
    const printerNames = [...new Set(planned.map((batch) => batch.printer))];

    return (
        <div className="space-y-4 p-4">
            <Head title="Lotes de produção" />
            <PageHeader
                title="Lotes de produção"
                description="Agrupa artigos pelo material e cor e reserva um horário numa impressora."
            >
                <Button asChild variant="outline" className="rounded-full">
                    <Link href={producao()}>Quadro de produção</Link>
                </Button>
            </PageHeader>

            <Panel title="Planear lote">
                {groups.length === 0 || printers.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        {printers.length === 0
                            ? 'É preciso ter uma impressora ativa para planear lotes.'
                            : 'Não há artigos disponíveis para planear.'}
                    </p>
                ) : (
                    <form
                        className="grid gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(store().url, {
                                preserveScroll: true,
                                onSuccess: () =>
                                    form.reset(
                                        'item_ids',
                                        'estimated_minutes',
                                        'spool_id',
                                    ),
                            });
                        }}
                    >
                        <div className="grid gap-3 md:grid-cols-4">
                            <div className="grid gap-1">
                                <Label htmlFor="batch-material">
                                    Material e cor
                                </Label>
                                <select
                                    id="batch-material"
                                    className={selectClass}
                                    value={group?.key}
                                    onChange={(event) => {
                                        setGroupKey(event.target.value);
                                        form.setData((current) => ({
                                            ...current,
                                            item_ids: [],
                                            spool_id: '',
                                        }));
                                    }}
                                >
                                    {groups.map((option) => (
                                        <option
                                            key={option.key}
                                            value={option.key}
                                        >
                                            {option.material && option.color
                                                ? option.material +
                                                  ' · ' +
                                                  option.color
                                                : option.items[0].name +
                                                  ' · Planeamento individual'}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor="batch-printer">
                                    Impressora
                                </Label>
                                <select
                                    id="batch-printer"
                                    className={selectClass}
                                    required
                                    value={form.data.printer_id}
                                    onChange={(event) =>
                                        form.setData(
                                            'printer_id',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="">
                                        Seleciona uma impressora
                                    </option>
                                    {printers.map((printer) => (
                                        <option
                                            key={printer.id}
                                            value={printer.id}
                                        >
                                            {printer.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor="batch-time">
                                    Início previsto (Lisboa)
                                </Label>
                                <Input
                                    id="batch-time"
                                    type="datetime-local"
                                    required
                                    value={form.data.scheduled_at}
                                    onChange={(event) =>
                                        form.setData(
                                            'scheduled_at',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                            <div className="grid gap-1">
                                <Label htmlFor="batch-estimate">
                                    Estimativa em minutos
                                </Label>
                                <Input
                                    id="batch-estimate"
                                    type="number"
                                    min={1}
                                    max={10080}
                                    placeholder="Calcular pelos artigos"
                                    value={form.data.estimated_minutes}
                                    onChange={(event) =>
                                        form.setData(
                                            'estimated_minutes',
                                            event.target.value,
                                        )
                                    }
                                />
                            </div>
                        </div>
                        <div className="grid max-w-sm gap-1">
                            <Label htmlFor="batch-spool">Bobine</Label>
                            <select
                                id="batch-spool"
                                className={selectClass}
                                value={form.data.spool_id}
                                onChange={(event) =>
                                    form.setData('spool_id', event.target.value)
                                }
                            >
                                <option value="">Sem bobine atribuída</option>
                                {spools
                                    .filter(
                                        (spool) => spool.group === group?.key,
                                    )
                                    .map((spool) => (
                                        <option key={spool.id} value={spool.id}>
                                            {spool.label} ·{' '}
                                            {spool.availableGrams} g disponíveis
                                        </option>
                                    ))}
                            </select>
                        </div>
                        <fieldset className="max-h-64 space-y-2 overflow-auto rounded-lg border p-3">
                            <legend className="px-1 text-sm font-medium">
                                Artigos do lote
                            </legend>
                            {group?.items.map((item) => (
                                <label
                                    key={item.id}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <Checkbox
                                        checked={form.data.item_ids.includes(
                                            item.id,
                                        )}
                                        onCheckedChange={(checked) =>
                                            form.setData(
                                                'item_ids',
                                                checked
                                                    ? [
                                                          ...form.data.item_ids,
                                                          item.id,
                                                      ]
                                                    : form.data.item_ids.filter(
                                                          (id) =>
                                                              id !== item.id,
                                                      ),
                                            )
                                        }
                                    />
                                    <span>
                                        {item.qty} × {item.name} ·{' '}
                                        {item.orderNumber}
                                        {item.promisedOn &&
                                            ` · Expedir até ${item.promisedOn}`}
                                        {item.estimatedMinutes !== null &&
                                            ' · ' +
                                                item.estimatedMinutes +
                                                ' min'}
                                    </span>
                                </label>
                            ))}
                        </fieldset>
                        <InputError message={Object.values(form.errors)[0]} />
                        <Button
                            type="submit"
                            className="w-fit rounded-full"
                            disabled={
                                form.processing ||
                                form.data.item_ids.length === 0
                            }
                        >
                            Criar lote
                        </Button>
                    </form>
                )}
            </Panel>

            <Panel
                title="Lotes planeados"
                aside={
                    printerNames.length > 1 && (
                        <select
                            className={selectClass}
                            aria-label="Filtrar por impressora"
                            value={filter}
                            onChange={(event) => setFilter(event.target.value)}
                        >
                            <option value="">Todas as impressoras</option>
                            {printerNames.map((name) => (
                                <option key={name}>{name}</option>
                            ))}
                        </select>
                    )
                }
            >
                {visible.length > 0 ? (
                    <div className="grid gap-3 xl:grid-cols-2">
                        {visible.map((batch) => (
                            <BatchCard key={batch.id} batch={batch} />
                        ))}
                    </div>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        Sem lotes planeados.
                    </p>
                )}
            </Panel>
            <Panel
                title="Histórico de produção"
                description="Os custos incluem a máquina e o filamento quando conhecido."
            >
                {recent.total === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Ainda não há medições registadas.
                    </p>
                ) : (
                    <div className="space-y-3">
                        <div className="grid gap-3 xl:grid-cols-2">
                            {recent.data.map((batch) => (
                                <BatchCard key={batch.id} batch={batch} />
                            ))}
                        </div>
                        <Pagination page={recent} noun="lotes" />
                    </div>
                )}
            </Panel>
        </div>
    );
}

function BatchCard({ batch }: { batch: Batch }) {
    const form = useForm({
        minutes: batch.actualMinutes?.toString() ?? '',
        grams: batch.actualGrams?.toString() ?? '',
    });
    const [cancelling, setCancelling] = useState(false);
    const [cancelError, setCancelError] = useState<string>();
    const cost = (cents: number | null) =>
        cents === null ? '—' : formatCents(cents);

    return (
        <article className="space-y-3 rounded-lg border p-3 text-sm">
            <div className="flex flex-wrap justify-between gap-2">
                <h3 className="font-semibold">
                    {batch.printer} · Lote {batch.id}
                </h3>
                <span className="text-muted-foreground">
                    {batch.scheduledAt}
                </span>
            </div>
            <p className="text-muted-foreground">
                {[batch.material, batch.color].filter(Boolean).join(' · ') ||
                    'Material ou cor por identificar'}
            </p>
            {batch.spoolLabel && <p>Bobine {batch.spoolLabel}</p>}
            <ul className="list-inside list-disc">
                {batch.items.map((item) => (
                    <li key={item.id}>
                        {item.qty} × {item.name} · {item.orderNumber}
                    </li>
                ))}
            </ul>
            <dl className="grid grid-cols-2 gap-3 rounded-md bg-muted p-2">
                <div>
                    <dt>Estimativa</dt>
                    <dd>
                        {batch.estimatedMinutes ?? '—'} min ·{' '}
                        {batch.estimatedGrams ?? '—'} g ·{' '}
                        {cost(batch.estimatedCostCents)}
                    </dd>
                </div>
                <div>
                    <dt>Registado</dt>
                    <dd>
                        {batch.actualMinutes ?? '—'} min ·{' '}
                        {batch.actualGrams ?? '—'} g ·{' '}
                        {cost(batch.actualCostCents)}
                    </dd>
                </div>
            </dl>
            <form
                className="flex flex-wrap items-end gap-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.patch(record(batch.id).url, { preserveScroll: true });
                }}
            >
                <div className="grid gap-1">
                    <Label htmlFor={'minutes-' + batch.id}>Minutos reais</Label>
                    <Input
                        id={'minutes-' + batch.id}
                        className="w-28"
                        type="number"
                        min={1}
                        max={10080}
                        required
                        value={form.data.minutes}
                        onChange={(event) =>
                            form.setData('minutes', event.target.value)
                        }
                    />
                </div>
                {batch.material !== null && (
                    <div className="grid gap-1">
                        <Label htmlFor={'grams-' + batch.id}>
                            Filamento (g)
                        </Label>
                        <Input
                            id={'grams-' + batch.id}
                            className="w-28"
                            type="number"
                            min={0}
                            max={100000}
                            required
                            value={form.data.grams}
                            onChange={(event) =>
                                form.setData('grams', event.target.value)
                            }
                        />
                    </div>
                )}
                <Button
                    type="submit"
                    size="sm"
                    disabled={form.processing || cancelling}
                >
                    {batch.completedAt
                        ? 'Atualizar medições'
                        : 'Registar medições'}
                </Button>
                {!batch.completedAt && (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={cancelling || form.processing}
                        onClick={() =>
                            router.delete(destroy(batch.id).url, {
                                preserveScroll: true,
                                onStart: () => {
                                    setCancelError(undefined);
                                    setCancelling(true);
                                },
                                onError: (errors) =>
                                    setCancelError(errors.batch),
                                onFinish: () => setCancelling(false),
                            })
                        }
                    >
                        Cancelar lote
                    </Button>
                )}
            </form>
            <InputError
                message={cancelError ?? Object.values(form.errors)[0]}
            />
        </article>
    );
}
