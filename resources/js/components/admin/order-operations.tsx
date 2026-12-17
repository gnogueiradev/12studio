import { router, useForm } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { centsToInput, formatCentsIn, inputToCents } from '@/lib/money';
import { dadosFaturacao, faturacao, operacao } from '@/routes/admin/encomendas';
import faturaPdf from '@/routes/admin/encomendas/fatura-pdf';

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
        /** Há um PDF carregado (o caminho nunca vem). */
        hasPdf: boolean;
        /** DD/MM/AAAA em que o link seguiu por email. */
        emailedAt: string | null;
        /** Tem email e não é da Etsy. */
        canNotify: boolean;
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

const OTHER_PROVIDER_FIELDS = [
    ['invoice_external_id', 'Referência externa', 100],
    ['invoice_url', 'Link da fatura (HTTPS)', 255],
] as const;

function BillingPanel({
    id,
    billing,
}: {
    id: number;
    billing: OrderOperationsData['billing'];
}) {
    const fileInput = useRef<HTMLInputElement>(null);
    const form = useForm<{
        invoice_provider: string;
        invoice_number: string;
        invoice_external_id: string;
        invoice_url: string;
        invoiced_on: string;
        invoice_pdf: File | null;
        notify_customer: boolean;
    }>({
        // As faturas emitem-se no Portal das Finanças: vem preenchido.
        invoice_provider: billing.provider || 'Portal das Finanças',
        invoice_number: billing.number ?? '',
        invoice_external_id: billing.externalId ?? '',
        invoice_url: billing.url ?? '',
        invoiced_on: billing.date ?? '',
        invoice_pdf: null,
        notify_customer: false,
    });
    const hasPdf = billing.hasPdf || form.data.invoice_pdf !== null;
    const [confirmingRemoval, setConfirmingRemoval] = useState(false);
    const [removing, setRemoving] = useState(false);

    return (
        <Panel
            title="Faturação"
            description="Exporta os dados da encomenda ou regista a fatura emitida, com o PDF para o cliente descarregar."
        >
            {billing.available || billing.number ? (
                <form
                    className="grid gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        // Multipart só vai num POST: o Laravel lê o `_method`.
                        form.transform((values) => ({
                            ...values,
                            _method: 'patch',
                        }));
                        form.post(faturacao(id).url, {
                            forceFormData: true,
                            preserveScroll: true,
                            onSuccess: () => {
                                form.setData((values) => ({
                                    ...values,
                                    invoice_pdf: null,
                                    notify_customer: false,
                                }));

                                if (fileInput.current) {
                                    fileInput.current.value = '';
                                }
                            },
                        });
                    }}
                >
                    <div className="grid gap-2 sm:grid-cols-2">
                        <div className="grid gap-1">
                            <Label htmlFor="invoice_provider">Fornecedor</Label>
                            <Input
                                id="invoice_provider"
                                maxLength={30}
                                value={form.data.invoice_provider}
                                required
                                onChange={(event) =>
                                    form.setData(
                                        'invoice_provider',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="invoice_number">
                                Número do documento
                            </Label>
                            <Input
                                id="invoice_number"
                                maxLength={60}
                                value={form.data.invoice_number}
                                required
                                onChange={(event) =>
                                    form.setData(
                                        'invoice_number',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="invoiced_on">Data da fatura</Label>
                            <Input
                                id="invoiced_on"
                                type="date"
                                value={form.data.invoiced_on}
                                required
                                onChange={(event) =>
                                    form.setData(
                                        'invoiced_on',
                                        event.target.value,
                                    )
                                }
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor="invoice_pdf">PDF da fatura</Label>
                            <Input
                                id="invoice_pdf"
                                ref={fileInput}
                                type="file"
                                accept="application/pdf"
                                onChange={(event) => {
                                    const file =
                                        event.target.files?.[0] ?? null;
                                    form.setData((values) => ({
                                        ...values,
                                        invoice_pdf: file,
                                        // Marcada à primeira fatura enviada.
                                        notify_customer:
                                            file !== null &&
                                            billing.emailedAt === null,
                                    }));
                                }}
                            />
                        </div>
                    </div>
                    {billing.hasPdf && (
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                            <Button asChild size="sm" variant="outline">
                                <a
                                    href={faturaPdf.show(id).url}
                                    target="_blank"
                                    rel="noreferrer"
                                >
                                    Ver PDF
                                </a>
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => setConfirmingRemoval(true)}
                            >
                                Remover PDF
                            </Button>
                            {billing.emailedAt && (
                                <span className="text-muted-foreground">
                                    Email da fatura enviado em{' '}
                                    {billing.emailedAt}
                                </span>
                            )}
                        </div>
                    )}
                    {billing.canNotify && hasPdf && (
                        <Label className="flex items-center gap-2 font-normal">
                            <Checkbox
                                checked={form.data.notify_customer}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'notify_customer',
                                        checked === true,
                                    )
                                }
                            />
                            Enviar o link ao cliente por email
                        </Label>
                    )}
                    <details
                        className="text-sm"
                        open={Boolean(billing.externalId || billing.url)}
                    >
                        <summary className="cursor-pointer text-muted-foreground hover:text-foreground">
                            Outro programa de faturação
                        </summary>
                        <div className="mt-2 grid gap-2 sm:grid-cols-2">
                            {OTHER_PROVIDER_FIELDS.map(
                                ([key, name, maxLength]) => (
                                    <div className="grid gap-1" key={key}>
                                        <Label htmlFor={key}>{name}</Label>
                                        <Input
                                            id={key}
                                            type={
                                                key === 'invoice_url'
                                                    ? 'url'
                                                    : 'text'
                                            }
                                            maxLength={maxLength}
                                            value={form.data[key]}
                                            onChange={(event) =>
                                                form.setData(
                                                    key,
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                ),
                            )}
                        </div>
                    </details>
                    <InputError message={Object.values(form.errors)[0]} />
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            className="rounded-full"
                            disabled={form.processing}
                        >
                            Guardar fatura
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
            <ConfirmDialog
                open={confirmingRemoval}
                onOpenChange={setConfirmingRemoval}
                title="Remover o PDF da fatura"
                description="O link que o cliente tem deixa de funcionar. A referência da fatura fica guardada."
                confirmLabel="Remover PDF"
                destructive
                processing={removing}
                onConfirm={() =>
                    router.delete(faturaPdf.destroy(id).url, {
                        preserveScroll: true,
                        onStart: () => setRemoving(true),
                        onFinish: () => {
                            setRemoving(false);
                            setConfirmingRemoval(false);
                        },
                    })
                }
            />
        </Panel>
    );
}
