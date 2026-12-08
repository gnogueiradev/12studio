import { useForm } from '@inertiajs/react';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { centsToInput, formatCentsIn, inputToCents } from '@/lib/money';
import { dadosFaturacao, faturacao, operacao } from '@/routes/admin/encomendas';

const deadlineLabels: Record<string, string> = {
    none: 'Sem prazo',
    late: 'Em atraso',
    risk: 'Em risco',
    unplanned: 'Planeamento por completar',
    on_track: 'Dentro do prazo',
};

export type OrderOperationsData = {
    currency: string;
    promisedOn: string | null;
    shippingCostCents: number | null;
    paymentFeeCents: number | null;
    otherCostCents: number | null;
    margin: {
        estimatedProductionCents: number | null;
        actualProductionCents: number | null;
        estimatedBalanceCents: number | null;
        actualBalanceCents: number | null;
    };
    deadline: { state: string; plannedFinish: string | null };
    billing: {
        available: boolean;
        provider: string | null;
        number: string | null;
        externalId: string | null;
        url: string | null;
        date: string | null;
    };
};

export function OrderOperations({
    id,
    data,
}: {
    id: number;
    data: OrderOperationsData;
}) {
    const initial = (cents: number | null) =>
        cents === null ? '' : centsToInput(cents);
    const form = useForm({
        promised_ship_on: data.promisedOn ?? '',
        shipping_cost_cents: initial(data.shippingCostCents),
        payment_fee_cents: initial(data.paymentFeeCents),
        other_cost_cents: initial(data.otherCostCents),
    });
    const display = (amount: number | null) =>
        amount === null ? 'Por apurar' : formatCentsIn(amount, data.currency);
    const costFields = [
        ['shipping_cost_cents', 'Portes pagos'],
        ['payment_fee_cents', 'Comissões'],
        ['other_cost_cents', 'Outros custos'],
    ] as const;

    return (
        <div className="grid items-start gap-4 lg:grid-cols-2 print:hidden">
            <Panel
                title="Prazo e margem"
                description="Saldo sobre o total com IVA. O custo de lote é repartido pelas unidades."
            >
                <dl className="mb-3 grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt>Produção estimada</dt>
                        <dd className="font-medium">
                            {display(data.margin.estimatedProductionCents)}
                        </dd>
                    </div>
                    <div>
                        <dt>Produção registada</dt>
                        <dd className="font-medium">
                            {display(data.margin.actualProductionCents)}
                        </dd>
                    </div>
                    <div>
                        <dt>Saldo estimado</dt>
                        <dd className="font-medium">
                            {display(data.margin.estimatedBalanceCents)}
                        </dd>
                    </div>
                    <div>
                        <dt>Saldo apurado</dt>
                        <dd className="font-medium">
                            {display(data.margin.actualBalanceCents)}
                        </dd>
                    </div>
                </dl>
                {data.promisedOn && (
                    <p className="mb-3 text-sm text-muted-foreground">
                        {deadlineLabels[data.deadline.state]}
                        {data.deadline.plannedFinish &&
                            ' · fim planeado ' + data.deadline.plannedFinish}
                    </p>
                )}
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        const optionalCents = (value: string) =>
                            value.trim() === '' ? null : inputToCents(value);
                        form.transform((values) => ({
                            ...values,
                            shipping_cost_cents: optionalCents(
                                values.shipping_cost_cents,
                            ),
                            payment_fee_cents: optionalCents(
                                values.payment_fee_cents,
                            ),
                            other_cost_cents: optionalCents(
                                values.other_cost_cents,
                            ),
                        }));
                        form.patch(operacao(id).url, { preserveScroll: true });
                    }}
                >
                    <div className="grid max-w-60 gap-1">
                        <Label htmlFor="ops-promise">Expedição prometida</Label>
                        <Input
                            id="ops-promise"
                            type="date"
                            value={form.data.promised_ship_on}
                            onChange={(event) =>
                                form.setData(
                                    'promised_ship_on',
                                    event.target.value,
                                )
                            }
                        />
                    </div>
                    <div className="grid gap-2 sm:grid-cols-3">
                        {costFields.map(([key, name]) => (
                            <div key={key} className="grid gap-1">
                                <Label htmlFor={key}>{name}</Label>
                                <Input
                                    id={key}
                                    inputMode="decimal"
                                    pattern="[0-9]+([.,][0-9]{1,2})?"
                                    placeholder="Por registar"
                                    value={form.data[key]}
                                    onChange={(event) =>
                                        form.setData(key, event.target.value)
                                    }
                                />
                            </div>
                        ))}
                    </div>
                    <InputError message={Object.values(form.errors)[0]} />
                    <Button
                        type="submit"
                        className="w-fit rounded-full"
                        disabled={form.processing}
                    >
                        Guardar prazo e custos
                    </Button>
                </form>
            </Panel>
            <BillingPanel id={id} billing={data.billing} />
        </div>
    );
}

function BillingPanel({
    id,
    billing,
}: {
    id: number;
    billing: OrderOperationsData['billing'];
}) {
    const form = useForm({
        invoice_provider: billing.provider ?? '',
        invoice_number: billing.number ?? '',
        invoice_external_id: billing.externalId ?? '',
        invoice_url: billing.url ?? '',
        invoiced_on: billing.date ?? '',
    });
    const fields = [
        ['invoice_provider', 'Fornecedor', 30],
        ['invoice_number', 'Número do documento', 60],
        ['invoice_external_id', 'Referência externa', 100],
        ['invoice_url', 'Link da fatura (HTTPS)', 255],
    ] as const;

    return (
        <Panel
            title="Faturação"
            description="Exporta os dados da encomenda ou regista uma fatura emitida no teu fornecedor."
        >
            {billing.available || billing.number ? (
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.patch(faturacao(id).url, { preserveScroll: true });
                    }}
                >
                    <div className="grid gap-2 sm:grid-cols-2">
                        {fields.map(([key, name, maxLength], i) => (
                            <div className="grid gap-1" key={key}>
                                <Label htmlFor={key}>{name}</Label>
                                <Input
                                    id={key}
                                    type={
                                        key === 'invoice_url' ? 'url' : 'text'
                                    }
                                    maxLength={maxLength}
                                    value={form.data[key]}
                                    required={i < 2}
                                    onChange={(event) =>
                                        form.setData(key, event.target.value)
                                    }
                                />
                            </div>
                        ))}
                    </div>
                    <div className="grid max-w-60 gap-1">
                        <Label htmlFor="invoiced_on">Data da fatura</Label>
                        <Input
                            id="invoiced_on"
                            type="date"
                            value={form.data.invoiced_on}
                            required
                            onChange={(event) =>
                                form.setData('invoiced_on', event.target.value)
                            }
                        />
                    </div>
                    <InputError message={Object.values(form.errors)[0]} />
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            className="rounded-full"
                            disabled={form.processing}
                        >
                            Guardar referência
                        </Button>
                        {billing.available && (
                            <Button asChild variant="outline">
                                <a href={dadosFaturacao(id).url}>
                                    Exportar dados
                                </a>
                            </Button>
                        )}
                        {billing.url?.startsWith('https://') && (
                            <Button asChild variant="outline">
                                <a
                                    href={billing.url}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Abrir fatura
                                </a>
                            </Button>
                        )}
                    </div>
                </form>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Disponível após o registo do pagamento.
                </p>
            )}
        </Panel>
    );
}
