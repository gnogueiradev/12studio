import { Head, Link, router, useForm } from '@inertiajs/react';
import { AlertTriangle, ChevronDown, Printer } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { OrderOperations } from '@/components/admin/order-operations';
import type { OrderOperationsData } from '@/components/admin/order-operations';
import { OrderProgress } from '@/components/admin/order-progress';
import { OrderTimeline } from '@/components/admin/order-timeline';
import {
    paymentTone,
    StatusBadge,
    StatusText,
} from '@/components/admin/status-badge';
import { TagInput } from '@/components/admin/tag-input';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import {
    centsToInput,
    formatCents,
    formatCentsIn,
    inputToCents,
} from '@/lib/money';
import { label } from '@/lib/options';
import { postJson } from '@/lib/post-json';
import { shippingMethodLabel } from '@/lib/shipping-method-label';
import { cn } from '@/lib/utils';
import {
    ajuste,
    detalhes,
    estado,
    index,
    linkPagamento,
    pagamento,
} from '@/routes/admin/encomendas';
import { envio as sendShipmentToEtsy } from '@/routes/admin/encomendas/etsy';
import { propor, retirar } from '@/routes/admin/encomendas/proposta-ctt';
import { producao } from '@/routes/admin/itens';
import type {
    ApprovedFile,
    OrderDetail,
    OrderEtsySide,
    OrderItemRow,
} from '@/types/order';
import {
    ORDER_STATUSES,
    nextProductionStatus,
    PAYMENT_METHODS,
    PAYMENT_STATUSES,
    PRODUCTION_STATUSES,
    SALES_CHANNELS,
} from '@/types/order';
import type { FlashToast } from '@/types/ui';

type Props = {
    order: OrderDetail;
    operations: OrderOperationsData;
    tagSuggestions: string[];
    approvedQuote?: {
        files: ApprovedFile[];
        scope: string | null;
        acceptedAt: string | null;
        totalCents: number;
    } | null;
};

/** "Inês Alves" → "IA". */
function initials(name: string): string {
    const parts = name.trim().split(/\s+/);

    return (
        (parts[0]?.[0] ?? '') + (parts.length > 1 ? parts.at(-1)![0] : '')
    ).toUpperCase();
}

function Card({
    title,
    action,
    children,
    className,
}: {
    title: ReactNode;
    action?: ReactNode;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section
            className={cn(
                'flex flex-col gap-3 rounded-xl border border-border/60 bg-card px-4 py-4',
                className,
            )}
        >
            <div className="flex items-center justify-between gap-2.5">
                <h2 className="text-sm font-semibold">{title}</h2>
                {action}
            </div>
            {children}
        </section>
    );
}

/** O "Editar / Fechar" dos cartões laterais. */
function EditToggle({ open, onClick }: { open: boolean; onClick: () => void }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-expanded={open}
            className="text-[13px] font-medium underline-offset-4 hover:underline print:hidden"
        >
            {open ? 'Fechar' : 'Editar'}
        </button>
    );
}

function Row({ term, children }: { term: string; children: ReactNode }) {
    return (
        <div className="flex justify-between gap-2.5 text-[13px]">
            <dt className="text-muted-foreground">{term}</dt>
            <dd className="text-right">{children}</dd>
        </div>
    );
}

/** Como o cliente prefere ser contactado na entrega em mão. */
const CONTACT_PREFERENCE_LABELS: Record<string, string> = {
    phone: 'Telefone',
    whatsapp: 'WhatsApp',
    email: 'Email',
};

export default function OrdersShow({
    order,
    tagSuggestions,
    approvedQuote,
    operations,
}: Props) {
    const isPaid = order.paymentStatus === 'paid';
    // A entrega em mão já feita: o bloco deixa de ser "a combinar".
    const delivered = order.status === 'delivered';

    // Cancelada ou reembolsada não muda de valor. Espelha a guarda do
    // OrderService::setAdjustment — quem recusa continua a ser o servidor;
    // isto só evita mostrar um formulário que ia rebentar.
    const isClosed =
        order.status === 'cancelled' || order.status === 'refunded';

    const statusForm = useForm({
        status: '',
        note: '',
        force: false,
        tracking_number: '',
        tracking_url: '',
    });

    // Ao marcar "Enviada" pede-se logo o seguimento: grava-se no mesmo passo
    // e o aviso ao cliente já o leva. Na entrega em mão não há envio.
    const asksTracking =
        statusForm.data.status === 'shipped' && order.deliveryMethod !== 'hand';

    const [statusMenuOpen, setStatusMenuOpen] = useState(false);

    /*
     * O formulário enche-se a partir da encomenda de AGORA, cada vez que o
     * menu abre — e não uma vez só, quando a página monta. Era esse o bug do
     * "Avançar estado": o useForm guardava o primeiro estado disponível do
     * carregamento inicial; depois de avançar, a página recebia estados novos
     * mas o formulário continuava com o antigo, que já era o atual. O select
     * ficava em branco e voltar a aplicar pedia um estado onde a encomenda já
     * estava.
     */
    const openStatusMenu = () => {
        statusForm.clearErrors();
        statusForm.setData({
            status: order.availableStatuses[0] ?? '',
            note: '',
            force: false,
            tracking_number: order.trackingNumber ?? '',
            tracking_url: order.trackingUrl ?? '',
        });
        setStatusMenuOpen(true);
    };

    const applyStatus = () => {
        // Fora do "Enviada" o seguimento não segue: o servidor ignorava-o, e
        // assim nem chega a ser validado.
        statusForm.transform(({ tracking_number, tracking_url, ...data }) =>
            asksTracking ? { ...data, tracking_number, tracking_url } : data,
        );
        statusForm.patch(estado(order.id).url, {
            preserveScroll: true,
            onSuccess: () => setStatusMenuOpen(false),
        });
    };

    const paymentForm = useForm({
        payment_status: order.paymentStatus,
        payment_method: order.paymentMethod ?? '',
        note: '',
    });

    const adjustmentForm = useForm({
        adjustment_price: centsToInput(order.adjustmentCents),
        adjustment_reason: order.adjustmentReason ?? '',
    });

    const detailsForm = useForm({
        admin_note: order.adminNote ?? '',
        tracking_number: order.trackingNumber ?? '',
        tracking_url: order.trackingUrl ?? '',
        shipping_method_name: order.shippingMethodName ?? '',
        tags: order.tags,
    });

    const [editingPayment, setEditingPayment] = useState(false);
    const [editingShipping, setEditingShipping] = useState(false);

    // Total ao vivo enquanto se escreve, como no formulário de criação. O
    // servidor é que manda: isto é só para o admin ver onde vai parar antes
    // de gravar. A mesma conta do OrderTotalsCalculator — o desconto do
    // código também sai.
    const adjustedTotalCents =
        order.subtotalCents -
        order.discountCents +
        order.shippingCents +
        inputToCents(adjustmentForm.data.adjustment_price);

    const forms = [paymentForm, adjustmentForm, detailsForm] as const;
    const dirty = forms.some((form) => form.isDirty);
    const saving = forms.some((form) => form.processing);

    /*
     * Um só "Guardar" para os três formulários, mas três pedidos: cada um tem
     * a sua rota e as suas regras no servidor. Vão em fila e param no
     * primeiro que falhe, para o erro aparecer ao lado do campo certo.
     *
     * O `setDefaults` depois de cada sucesso é a mesma lição do bug do estado:
     * sem ele o useForm continuava a comparar com os valores do carregamento
     * inicial e a barra de "alterações por guardar" nunca desaparecia.
     */
    const save = () => {
        const queue: (() => void)[] = [];
        const next = () => queue.shift()?.();

        const step = (form: (typeof forms)[number], url: string) => () =>
            form.patch(url, {
                preserveScroll: true,
                onSuccess: (page) => {
                    // As recusas do OrderService voltam como redirect com um
                    // toast de erro — para o Inertia isso é sucesso. Parar
                    // aqui deixa o formulário aberto e por guardar.
                    if (
                        (page.flash?.toast as FlashToast | undefined)?.type ===
                        'error'
                    ) {
                        return;
                    }

                    form.setDefaults();
                    next();
                },
            });

        if (paymentForm.isDirty) {
            queue.push(step(paymentForm, pagamento(order.id).url));
        }

        if (adjustmentForm.isDirty && !isClosed) {
            queue.push(step(adjustmentForm, ajuste(order.id).url));
        }

        if (detailsForm.isDirty) {
            queue.push(step(detailsForm, detalhes(order.id).url));
        }

        queue.push(() => {
            setEditingPayment(false);
            setEditingShipping(false);
        });
        next();
    };

    const discard = () => {
        // Um a um e não num forEach: os três têm campos diferentes e o
        // TypeScript não consegue chamar o `reset` da união.
        paymentForm.reset();
        paymentForm.clearErrors();
        adjustmentForm.reset();
        adjustmentForm.clearErrors();
        detailsForm.reset();
        detailsForm.clearErrors();
        setEditingPayment(false);
        setEditingShipping(false);
    };

    const [advancing, setAdvancing] = useState<number | null>(null);

    const advanceItem = (item: OrderItemRow) => {
        const next = nextProductionStatus(item.productionStatus);

        if (next === null) {
            return;
        }

        setAdvancing(item.id);
        router.patch(
            producao(item.id).url,
            { production_status: next },
            { preserveScroll: true, onFinish: () => setAdvancing(null) },
        );
    };

    const pieces = order.items.reduce((sum, item) => sum + item.qty, 0);
    const toProduce = order.items.filter(
        (item) =>
            item.productionStatus !== 'not_required' &&
            item.productionStatus !== 'ready',
    ).length;
    const vatRates = [...new Set(order.items.map((item) => item.vatRate))];

    const meta = [
        order.customerName,
        label(SALES_CHANNELS, order.salesChannel),
        order.createdAt,
        order.externalOrderReference
            ? `ref. ${order.externalOrderReference}`
            : null,
        order.createdBy ? `registada por ${order.createdBy}` : null,
    ].filter(Boolean);

    return (
        <>
            <Head title={`Encomenda ${order.orderNumber}`} />
            <div className="flex h-full flex-1 flex-col gap-5 p-4 pb-10">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div className="flex flex-col gap-1.5">
                        <div className="flex flex-wrap items-center gap-2.5">
                            <h1 className="text-2xl font-semibold tracking-tight">
                                Encomenda {order.orderNumber}
                            </h1>
                            <StatusBadge
                                value={order.status}
                                label={label(ORDER_STATUSES, order.status)}
                            />
                        </div>
                        <p className="text-[13px] text-muted-foreground">
                            {meta.join(' · ')}
                        </p>
                    </div>
                    <div className="flex items-center gap-2 print:hidden">
                        <Button
                            variant="outline"
                            className="rounded-full"
                            onClick={() => window.print()}
                        >
                            <Printer />
                            Imprimir
                        </Button>
                        {order.availableStatuses.length > 0 && (
                            <Button
                                className="rounded-full"
                                aria-expanded={statusMenuOpen}
                                onClick={() =>
                                    statusMenuOpen
                                        ? setStatusMenuOpen(false)
                                        : openStatusMenu()
                                }
                            >
                                Mudar estado
                                <ChevronDown />
                            </Button>
                        )}
                    </div>
                </div>

                {/* No topo: é o que falta fazer nesta encomenda. */}
                {order.deliveryMethod === 'hand' && (
                    <div className="flex flex-col gap-1 rounded-xl border border-gold/40 bg-secondary/50 p-4 text-sm">
                        <p className="font-semibold">
                            {delivered
                                ? 'Entregue em mão'
                                : 'Entrega em mão — a combinar'}
                        </p>
                        <p className="text-muted-foreground">
                            {order.contactPreference === null ? (
                                'O cliente não indicou como prefere ser contactado.'
                            ) : (
                                <>
                                    Prefere{' '}
                                    {CONTACT_PREFERENCE_LABELS[
                                        order.contactPreference
                                    ] ?? order.contactPreference}
                                    :{' '}
                                    {order.contactLink !== null ? (
                                        <a
                                            href={order.contactLink}
                                            target={
                                                order.contactPreference ===
                                                'whatsapp'
                                                    ? '_blank'
                                                    : undefined
                                            }
                                            rel="noreferrer"
                                            className="font-medium text-foreground underline underline-offset-4"
                                        >
                                            {order.contactPreference === 'email'
                                                ? order.email
                                                : order.phone}
                                        </a>
                                    ) : (
                                        <>
                                            sem esse contacto na encomenda
                                            {[order.phone, order.email].filter(
                                                Boolean,
                                            ).length > 0 &&
                                                ` (tem ${[
                                                    order.phone,
                                                    order.email,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')})`}
                                        </>
                                    )}
                                </>
                            )}
                        </p>
                        {!delivered && <ShippingOffer order={order} />}
                    </div>
                )}

                {approvedQuote && (
                    <Card title="Orçamento aprovado">
                        <p className="text-sm text-muted-foreground">
                            {approvedQuote.acceptedAt} ·{' '}
                            {formatCentsIn(approvedQuote.totalCents, 'EUR')}
                        </p>
                        {approvedQuote.scope && (
                            <p className="mt-2 text-sm whitespace-pre-wrap">
                                {approvedQuote.scope}
                            </p>
                        )}
                        {approvedQuote.files.length > 0 && (
                            <ul className="mt-2 space-y-1 text-sm">
                                {approvedQuote.files.map((file) => (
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
                        )}
                    </Card>
                )}

                <OrderOperations id={order.id} data={operations} />

                {statusMenuOpen && order.availableStatuses.length > 0 && (
                    <form
                        onSubmit={(event) => {
                            event.preventDefault();
                            applyStatus();
                        }}
                        className="flex flex-col gap-3 rounded-xl border border-border bg-card px-4 py-3.5 print:hidden"
                    >
                        <div className="flex flex-wrap items-end gap-2.5">
                            <div className="grid gap-1.5">
                                <Label
                                    htmlFor="next_status"
                                    className="text-xs font-normal text-muted-foreground"
                                >
                                    Novo estado
                                </Label>
                                <Select
                                    value={statusForm.data.status}
                                    onValueChange={(value) =>
                                        statusForm.setData('status', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="next_status"
                                        className="min-w-48"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {order.availableStatuses.map(
                                            (status) => (
                                                <SelectItem
                                                    key={status}
                                                    value={status}
                                                >
                                                    {label(
                                                        ORDER_STATUSES,
                                                        status,
                                                    )}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="grid min-w-56 flex-1 gap-1.5">
                                <Label
                                    htmlFor="status_note"
                                    className="text-xs font-normal text-muted-foreground"
                                >
                                    Nota (fica no histórico)
                                </Label>
                                <Input
                                    id="status_note"
                                    value={statusForm.data.note}
                                    onChange={(event) =>
                                        statusForm.setData(
                                            'note',
                                            event.target.value,
                                        )
                                    }
                                    placeholder={
                                        statusForm.data.force
                                            ? 'Obrigatória ao forçar'
                                            : 'Opcional'
                                    }
                                />
                            </div>
                            <Button
                                type="submit"
                                className="rounded-full"
                                disabled={
                                    statusForm.processing ||
                                    statusForm.data.status === ''
                                }
                            >
                                {statusForm.processing && <Spinner />}
                                Aplicar
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                className="rounded-full text-muted-foreground"
                                onClick={() => setStatusMenuOpen(false)}
                            >
                                Cancelar
                            </Button>
                        </div>
                        {asksTracking && (
                            <div className="flex flex-wrap items-start gap-2.5">
                                <div className="grid min-w-48 gap-1.5">
                                    <Label
                                        htmlFor="status_tracking_number"
                                        className="text-xs font-normal text-muted-foreground"
                                    >
                                        Nº de seguimento
                                    </Label>
                                    <Input
                                        id="status_tracking_number"
                                        value={statusForm.data.tracking_number}
                                        onChange={(event) =>
                                            statusForm.setData(
                                                'tracking_number',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="Ex.: RR123456789PT"
                                        autoComplete="off"
                                    />
                                    <InputError
                                        message={
                                            statusForm.errors.tracking_number
                                        }
                                    />
                                </div>
                                <div className="grid min-w-56 flex-1 gap-1.5">
                                    <Label
                                        htmlFor="status_tracking_url"
                                        className="text-xs font-normal text-muted-foreground"
                                    >
                                        Link de seguimento
                                    </Label>
                                    <Input
                                        id="status_tracking_url"
                                        type="url"
                                        value={statusForm.data.tracking_url}
                                        onChange={(event) =>
                                            statusForm.setData(
                                                'tracking_url',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="Opcional"
                                        autoComplete="off"
                                    />
                                    <InputError
                                        message={statusForm.errors.tracking_url}
                                    />
                                </div>
                                <p className="basis-full text-xs text-muted-foreground">
                                    {order.email
                                        ? 'Vai no email de envio ao cliente.'
                                        : 'Fica na encomenda (sem email, não há aviso ao cliente).'}
                                </p>
                            </div>
                        )}
                        <InputError
                            message={
                                statusForm.errors.status ??
                                statusForm.errors.note
                            }
                        />
                        {!isPaid && (
                            <Label className="flex items-start gap-2 text-[13px] font-normal">
                                <Checkbox
                                    checked={statusForm.data.force}
                                    onCheckedChange={(checked) =>
                                        statusForm.setData(
                                            'force',
                                            checked === true,
                                        )
                                    }
                                />
                                <span>
                                    Avançar com o pagamento por regularizar —
                                    exige nota e fica registado com o meu nome.
                                </span>
                            </Label>
                        )}
                    </form>
                )}

                {order.stockIssue && (
                    <div className="flex items-center gap-2 rounded-xl border border-warning/50 bg-warning-soft p-4 text-sm text-warning-soft-foreground">
                        <AlertTriangle className="size-4 shrink-0" />O cliente
                        pagou mas o stock não pôde ser descontado. Resolver
                        manualmente antes de expedir.
                    </div>
                )}

                {order.etsy !== null && (
                    <EtsySide
                        etsy={order.etsy}
                        orderId={order.id}
                        shipped={
                            order.status === 'shipped' ||
                            order.status === 'delivered'
                        }
                    />
                )}

                <OrderProgress steps={order.progress} />

                <div className="flex flex-wrap items-start gap-5">
                    <div className="flex min-w-0 flex-[1_1_430px] flex-col gap-5">
                        <section className="overflow-hidden rounded-xl border border-border/60 bg-card">
                            <div className="flex items-center justify-between gap-3 border-b border-border/60 px-4 py-3.5">
                                <h2 className="text-sm font-semibold">
                                    Artigos{' '}
                                    <span className="font-normal text-muted-foreground">
                                        · {order.items.length}{' '}
                                        {order.items.length === 1
                                            ? 'linha'
                                            : 'linhas'}
                                        , {pieces}{' '}
                                        {pieces === 1 ? 'peça' : 'peças'}
                                    </span>
                                </h2>
                                <span className="text-xs whitespace-nowrap text-muted-foreground">
                                    {toProduce === 0
                                        ? 'Nada por produzir'
                                        : `${toProduce} por produzir`}
                                    {vatRates.length === 1 &&
                                        ` · IVA ${vatRates[0]}%`}
                                </span>
                            </div>

                            {order.items.map((item) => {
                                const next = nextProductionStatus(
                                    item.productionStatus,
                                );

                                return (
                                    <div
                                        key={item.id}
                                        className="flex flex-wrap items-center gap-x-3.5 gap-y-1.5 border-b border-border/40 px-4 py-3 transition-colors hover:bg-secondary/40"
                                    >
                                        <div className="min-w-0 flex-[1_1_200px]">
                                            <p className="text-sm font-medium text-pretty">
                                                {item.productName}
                                                {item.variantLabel && (
                                                    <span className="font-normal text-muted-foreground">
                                                        {' '}
                                                        — {item.variantLabel}
                                                    </span>
                                                )}
                                            </p>
                                            <p className="flex flex-wrap gap-x-2 gap-y-1 text-[11px] text-muted-foreground tabular-nums">
                                                <span>
                                                    {item.sku ?? 'Sem SKU'}
                                                </span>
                                                <span>·</span>
                                                {/*
                                                 * A sobretaxa de personalização é
                                                 * por unidade: sem ela à vista,
                                                 * "2 × 9,00 €" ao lado de 24,00 €
                                                 * não batia certo.
                                                 */}
                                                <span>
                                                    {item.qty} ×{' '}
                                                    {item.personalizationSurchargeCents >
                                                    0 ? (
                                                        <>
                                                            (
                                                            {formatCents(
                                                                item.unitPriceCents,
                                                            )}{' '}
                                                            +{' '}
                                                            {formatCents(
                                                                item.personalizationSurchargeCents,
                                                            )}{' '}
                                                            personalização)
                                                        </>
                                                    ) : (
                                                        formatCents(
                                                            item.unitPriceCents,
                                                        )
                                                    )}
                                                </span>
                                                {vatRates.length > 1 && (
                                                    <>
                                                        <span>·</span>
                                                        <span>
                                                            IVA {item.vatRate}%
                                                        </span>
                                                    </>
                                                )}
                                            </p>

                                            {item.isGift && (
                                                <p className="text-[11px] text-muted-foreground">
                                                    {item.priceOverrideReason ??
                                                        'Brinde'}
                                                </p>
                                            )}

                                            {!item.isGift &&
                                                item.priceOverrideReason && (
                                                    <p className="text-[11px] text-warning">
                                                        Preço alterado (catálogo{' '}
                                                        {formatCents(
                                                            item.catalogUnitPriceCents ??
                                                                0,
                                                        )}
                                                        ):{' '}
                                                        {
                                                            item.priceOverrideReason
                                                        }
                                                    </p>
                                                )}

                                            {item.personalization.length >
                                                0 && (
                                                <dl className="mt-1 flex flex-wrap gap-x-4 text-xs">
                                                    {item.personalization.map(
                                                        (field, index) => (
                                                            <div
                                                                key={`${index}-${field.label}`}
                                                                className="flex gap-1"
                                                            >
                                                                <dt className="text-muted-foreground">
                                                                    {
                                                                        field.label
                                                                    }
                                                                    :
                                                                </dt>
                                                                <dd>
                                                                    {
                                                                        field.value
                                                                    }
                                                                </dd>
                                                            </div>
                                                        ),
                                                    )}
                                                </dl>
                                            )}
                                        </div>

                                        <StatusBadge
                                            value={item.productionStatus}
                                            label={label(
                                                PRODUCTION_STATUSES,
                                                item.productionStatus,
                                            )}
                                        />
                                        {next !== null && (
                                            <Button
                                                variant="outline"
                                                size="sm"
                                                className="rounded-full print:hidden"
                                                disabled={advancing === item.id}
                                                onClick={() =>
                                                    advanceItem(item)
                                                }
                                            >
                                                {advancing === item.id && (
                                                    <Spinner />
                                                )}
                                                →{' '}
                                                {label(
                                                    PRODUCTION_STATUSES,
                                                    next,
                                                )}
                                            </Button>
                                        )}
                                        <span className="min-w-[4.5rem] text-right text-sm font-medium tabular-nums">
                                            {item.isGift
                                                ? 'Brinde'
                                                : formatCents(
                                                      item.lineTotalCents,
                                                  )}
                                        </span>
                                    </div>
                                );
                            })}

                            <div className="flex justify-end px-4 py-3.5">
                                <dl className="flex w-full max-w-72 flex-col gap-2 tabular-nums">
                                    <Row term="Subtotal">
                                        {formatCents(order.subtotalCents)}
                                    </Row>
                                    {order.discountCents > 0 && (
                                        <Row
                                            term={`Desconto (${order.promoCode})`}
                                        >
                                            {formatCents(-order.discountCents)}
                                        </Row>
                                    )}
                                    <Row term="Portes">
                                        {formatCents(order.shippingCents)}
                                    </Row>
                                    {/*
                                     * Só aparece quando existe. Uma linha "Ajuste
                                     * 0,00 €" em todas as encomendas seria ruído
                                     * a fingir de informação.
                                     */}
                                    {order.adjustmentCents !== 0 && (
                                        <>
                                            <Row term="Ajuste manual">
                                                {order.adjustmentCents > 0 &&
                                                    '+'}
                                                {formatCents(
                                                    order.adjustmentCents,
                                                )}
                                            </Row>
                                            {order.adjustmentReason && (
                                                <p className="-mt-1 text-right text-[11px] text-muted-foreground">
                                                    {order.adjustmentReason}
                                                </p>
                                            )}
                                        </>
                                    )}
                                    <div className="flex items-baseline justify-between border-t border-border/60 pt-2">
                                        <dt className="text-[13px] font-semibold">
                                            Total
                                        </dt>
                                        <dd className="text-xl font-semibold tracking-tight">
                                            {formatCents(order.totalCents)}
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        </section>

                        <OrderTimeline entries={order.timeline} />
                    </div>

                    <aside className="flex min-w-0 flex-[1_1_300px] flex-col gap-3.5 lg:sticky lg:top-5 lg:max-w-[332px] 2xl:max-w-[400px]">
                        <section className="flex flex-col gap-3 rounded-xl border border-border/60 bg-card px-4 py-4">
                            <div className="flex items-center gap-3">
                                <span className="grid size-9 shrink-0 place-items-center rounded-full bg-secondary text-xs font-semibold">
                                    {initials(order.customerName)}
                                </span>
                                <div className="min-w-0">
                                    <p className="truncate text-sm font-semibold">
                                        {order.customerName}
                                    </p>
                                    <p className="truncate text-xs text-muted-foreground">
                                        {order.email ??
                                            'Sem email · venda em mão'}
                                    </p>
                                </div>
                            </div>

                            {(order.phone || order.nif) && (
                                <p className="text-xs text-muted-foreground">
                                    {[
                                        order.phone,
                                        order.nif && `NIF ${order.nif}`,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                            )}

                            {order.customerId !== null && (
                                <div className="flex gap-2 print:hidden">
                                    {order.customerHref !== null && (
                                        <Link
                                            href={order.customerHref}
                                            className="flex-1 rounded-lg border border-border/60 px-2.5 py-2 text-center text-[13px] transition-colors hover:bg-secondary/60"
                                        >
                                            Ver cliente
                                        </Link>
                                    )}
                                    <Link
                                        href={index({
                                            query: {
                                                search:
                                                    order.email ??
                                                    order.customerName,
                                            },
                                        })}
                                        className="flex-1 rounded-lg border border-border/60 px-2.5 py-2 text-center text-[13px] transition-colors hover:bg-secondary/60"
                                    >
                                        Encomendas ({order.customerOrdersCount})
                                    </Link>
                                </div>
                            )}
                        </section>

                        <Card
                            title="Pagamento"
                            action={
                                <EditToggle
                                    open={editingPayment}
                                    onClick={() =>
                                        setEditingPayment((open) => !open)
                                    }
                                />
                            }
                        >
                            {editingPayment ? (
                                <div className="flex flex-col gap-2.5">
                                    <div className="grid gap-1.5">
                                        <Label className="text-xs font-normal text-muted-foreground">
                                            Estado
                                        </Label>
                                        <Select
                                            value={
                                                paymentForm.data.payment_status
                                            }
                                            onValueChange={(value) =>
                                                paymentForm.setData(
                                                    'payment_status',
                                                    value,
                                                )
                                            }
                                        >
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {PAYMENT_STATUSES.map(
                                                    (status) => (
                                                        <SelectItem
                                                            key={status.value}
                                                            value={status.value}
                                                        >
                                                            {status.label}
                                                        </SelectItem>
                                                    ),
                                                )}
                                            </SelectContent>
                                        </Select>
                                        <InputError
                                            message={
                                                paymentForm.errors
                                                    .payment_status
                                            }
                                        />
                                    </div>

                                    <div className="grid gap-1.5">
                                        <Label className="text-xs font-normal text-muted-foreground">
                                            Método
                                        </Label>
                                        <Select
                                            value={
                                                paymentForm.data
                                                    .payment_method || 'other'
                                            }
                                            onValueChange={(value) =>
                                                paymentForm.setData(
                                                    'payment_method',
                                                    value,
                                                )
                                            }
                                        >
                                            <SelectTrigger>
                                                <SelectValue />
                                            </SelectTrigger>
                                            <SelectContent>
                                                {/* "Etsy" só existe nas
                                                    encomendas que vieram de
                                                    lá: não se escolhe à mão. */}
                                                {PAYMENT_METHODS.filter(
                                                    (method) =>
                                                        method.value !==
                                                            'etsy' ||
                                                        order.salesChannel ===
                                                            'etsy',
                                                ).map((method) => (
                                                    <SelectItem
                                                        key={method.value}
                                                        value={method.value}
                                                    >
                                                        {method.label}
                                                    </SelectItem>
                                                ))}
                                            </SelectContent>
                                        </Select>
                                    </div>

                                    {!isClosed && (
                                        <>
                                            <div className="grid gap-1.5">
                                                <Label
                                                    htmlFor="adjustment_price"
                                                    className="text-xs font-normal text-muted-foreground"
                                                >
                                                    Ajuste ao total (€)
                                                </Label>
                                                <Input
                                                    id="adjustment_price"
                                                    inputMode="decimal"
                                                    className="tabular-nums"
                                                    value={
                                                        adjustmentForm.data
                                                            .adjustment_price
                                                    }
                                                    onChange={(event) =>
                                                        adjustmentForm.setData(
                                                            'adjustment_price',
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder="-5,00"
                                                />
                                                <InputError
                                                    message={
                                                        adjustmentForm.errors
                                                            .adjustment_price
                                                    }
                                                />
                                            </div>

                                            <div className="grid gap-1.5">
                                                <Label
                                                    htmlFor="adjustment_reason"
                                                    className="text-xs font-normal text-muted-foreground"
                                                >
                                                    Motivo do ajuste
                                                </Label>
                                                <Input
                                                    id="adjustment_reason"
                                                    value={
                                                        adjustmentForm.data
                                                            .adjustment_reason
                                                    }
                                                    onChange={(event) =>
                                                        adjustmentForm.setData(
                                                            'adjustment_reason',
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder="Desconto acordado"
                                                />
                                                <InputError
                                                    message={
                                                        adjustmentForm.errors
                                                            .adjustment_reason
                                                    }
                                                />
                                            </div>

                                            <p className="text-xs text-muted-foreground">
                                                Total passa a{' '}
                                                <span className="font-medium text-foreground">
                                                    {formatCents(
                                                        adjustedTotalCents,
                                                    )}
                                                </span>
                                                . Negativo desconta, positivo
                                                acresce.
                                            </p>
                                        </>
                                    )}
                                </div>
                            ) : (
                                <dl className="flex flex-col gap-2">
                                    <Row term="Estado">
                                        <StatusText
                                            tone={paymentTone(
                                                order.paymentStatus,
                                            )}
                                            label={label(
                                                PAYMENT_STATUSES,
                                                order.paymentStatus,
                                            )}
                                            className="font-medium"
                                        />
                                    </Row>
                                    <Row term="Método">
                                        {order.paymentMethod
                                            ? label(
                                                  PAYMENT_METHODS,
                                                  order.paymentMethod,
                                              )
                                            : '—'}
                                    </Row>
                                    {order.paidAt && (
                                        <Row term="Confirmado">
                                            {order.paidAt}
                                        </Row>
                                    )}
                                    {order.paymentLink && (
                                        <>
                                            <PaymentLink
                                                url={order.paymentLink}
                                            />
                                            {/*
                                             * A `key` larga o link gerado quando o
                                             * total muda: copiá-lo cobrava o valor
                                             * antigo.
                                             */}
                                            <GeneratedPaymentLink
                                                key={order.totalCents}
                                                orderId={order.id}
                                            />
                                        </>
                                    )}
                                </dl>
                            )}
                        </Card>

                        {order.campaignOrigin && (
                            <Card title="Origem">
                                <dl className="flex flex-col gap-2">
                                    {(
                                        [
                                            [
                                                'Fonte',
                                                order.campaignOrigin.source,
                                            ],
                                            [
                                                'Meio',
                                                order.campaignOrigin.medium,
                                            ],
                                            [
                                                'Campanha',
                                                order.campaignOrigin.campaign,
                                            ],
                                            [
                                                'Conjunto',
                                                order.campaignOrigin.term,
                                            ],
                                            [
                                                'Anúncio',
                                                order.campaignOrigin.content,
                                            ],
                                            [
                                                'Veio de',
                                                order.campaignOrigin.referrer,
                                            ],
                                        ] as const
                                    )
                                        .filter(([, value]) => value !== null)
                                        .map(([term, value]) => (
                                            <Row key={term} term={term}>
                                                <span className="break-all">
                                                    {value}
                                                </span>
                                            </Row>
                                        ))}
                                </dl>
                            </Card>
                        )}

                        <Card
                            title="Envio e notas"
                            action={
                                <EditToggle
                                    open={editingShipping}
                                    onClick={() =>
                                        setEditingShipping((open) => !open)
                                    }
                                />
                            }
                        >
                            {editingShipping ? (
                                <div className="flex flex-col gap-2.5">
                                    <div className="grid gap-1.5">
                                        <Label
                                            htmlFor="shipping_method_name"
                                            className="text-xs font-normal text-muted-foreground"
                                        >
                                            Método de envio
                                        </Label>
                                        <Input
                                            id="shipping_method_name"
                                            // Numa encomenda da Etsy sugere as
                                            // transportadoras que ela conhece:
                                            // as outras vão para lá como
                                            // "other", sem seguimento automático.
                                            list={
                                                order.etsy !== null
                                                    ? 'etsy-carriers'
                                                    : undefined
                                            }
                                            value={
                                                detailsForm.data
                                                    .shipping_method_name
                                            }
                                            onChange={(event) =>
                                                detailsForm.setData(
                                                    'shipping_method_name',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        {order.etsy !== null && (
                                            <datalist id="etsy-carriers">
                                                {order.etsy.carriers.map(
                                                    (carrier) => (
                                                        <option
                                                            key={carrier}
                                                            value={carrier}
                                                        />
                                                    ),
                                                )}
                                            </datalist>
                                        )}
                                    </div>

                                    {order.deliveryMethod !== 'hand' && (
                                        <>
                                            <div className="grid gap-1.5">
                                                <Label
                                                    htmlFor="tracking_number"
                                                    className="text-xs font-normal text-muted-foreground"
                                                >
                                                    Nº de seguimento
                                                </Label>
                                                <Input
                                                    id="tracking_number"
                                                    value={
                                                        detailsForm.data
                                                            .tracking_number
                                                    }
                                                    onChange={(event) =>
                                                        detailsForm.setData(
                                                            'tracking_number',
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder="Opcional"
                                                />
                                                <InputError
                                                    message={
                                                        detailsForm.errors
                                                            .tracking_number
                                                    }
                                                />
                                            </div>

                                            <div className="grid gap-1.5">
                                                <Label
                                                    htmlFor="tracking_url"
                                                    className="text-xs font-normal text-muted-foreground"
                                                >
                                                    Link de seguimento
                                                </Label>
                                                <Input
                                                    id="tracking_url"
                                                    type="url"
                                                    value={
                                                        detailsForm.data
                                                            .tracking_url
                                                    }
                                                    onChange={(event) =>
                                                        detailsForm.setData(
                                                            'tracking_url',
                                                            event.target.value,
                                                        )
                                                    }
                                                    placeholder="Opcional"
                                                />
                                                <InputError
                                                    message={
                                                        detailsForm.errors
                                                            .tracking_url
                                                    }
                                                />
                                            </div>
                                        </>
                                    )}

                                    <div className="grid gap-1.5">
                                        <Label
                                            htmlFor="admin_note"
                                            className="text-xs font-normal text-muted-foreground"
                                        >
                                            Nota interna
                                        </Label>
                                        <Textarea
                                            id="admin_note"
                                            value={detailsForm.data.admin_note}
                                            onChange={(event) =>
                                                detailsForm.setData(
                                                    'admin_note',
                                                    event.target.value,
                                                )
                                            }
                                            rows={3}
                                        />
                                    </div>

                                    <div className="grid gap-1.5">
                                        <Label
                                            htmlFor="tags"
                                            className="text-xs font-normal text-muted-foreground"
                                        >
                                            Etiquetas
                                        </Label>
                                        <TagInput
                                            id="tags"
                                            value={detailsForm.data.tags}
                                            onChange={(tags) =>
                                                detailsForm.setData(
                                                    'tags',
                                                    tags,
                                                )
                                            }
                                            suggestions={tagSuggestions}
                                        />
                                        <InputError
                                            message={detailsForm.errors.tags}
                                        />
                                    </div>
                                </div>
                            ) : (
                                <div className="flex flex-col gap-2.5">
                                    <dl className="flex flex-col gap-2">
                                        <Row term="Método">
                                            {shippingMethodLabel(order) ?? '—'}
                                        </Row>
                                        {order.deliveryMethod !== 'hand' && (
                                            <Row term="Seguimento">
                                                {order.trackingNumber ===
                                                null ? (
                                                    // O campo vive no modo de
                                                    // edição: sem isto, o "—"
                                                    // não dizia onde se escreve.
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            setEditingShipping(
                                                                true,
                                                            )
                                                        }
                                                        className="text-muted-foreground underline underline-offset-4 hover:text-foreground"
                                                    >
                                                        Adicionar
                                                    </button>
                                                ) : order.trackingUrl ? (
                                                    <a
                                                        href={order.trackingUrl}
                                                        target="_blank"
                                                        rel="noreferrer"
                                                        className="underline underline-offset-4"
                                                    >
                                                        {order.trackingNumber}
                                                    </a>
                                                ) : (
                                                    order.trackingNumber
                                                )}
                                            </Row>
                                        )}
                                    </dl>

                                    {order.shippingAddress && (
                                        <address className="text-[13px] text-muted-foreground not-italic">
                                            {order.shippingAddress.line1}
                                            <br />
                                            {order.shippingAddress.line2 && (
                                                <>
                                                    {
                                                        order.shippingAddress
                                                            .line2
                                                    }
                                                    <br />
                                                </>
                                            )}
                                            {order.shippingAddress.postalCode}{' '}
                                            {order.shippingAddress.city}
                                            <br />
                                            {order.shippingAddress.country}
                                        </address>
                                    )}

                                    {order.adminNote && (
                                        <p className="rounded-r-lg border-l-2 border-border bg-secondary/50 px-3 py-2.5 text-[13px] whitespace-pre-line">
                                            {order.adminNote}
                                        </p>
                                    )}

                                    {order.tags.length > 0 && (
                                        <div className="flex flex-wrap gap-1.5">
                                            {order.tags.map((tag) => (
                                                <span
                                                    key={tag}
                                                    className="rounded-full border border-border/60 px-2.5 py-0.5 text-[11px]"
                                                >
                                                    {tag}
                                                </span>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            )}
                        </Card>
                    </aside>
                </div>

                {dirty && (
                    <div className="sticky bottom-4 flex items-center gap-3.5 rounded-xl border border-border bg-card/95 px-4 py-3 shadow-lg backdrop-blur print:hidden">
                        <span className="size-2 shrink-0 rounded-full bg-gold" />
                        <span className="flex-1 text-[13px]">
                            Tens alterações não guardadas nesta encomenda.
                        </span>
                        <Button
                            variant="ghost"
                            className="rounded-full text-muted-foreground"
                            disabled={saving}
                            onClick={discard}
                        >
                            Descartar
                        </Button>
                        <Button
                            className="rounded-full"
                            disabled={saving}
                            onClick={save}
                        >
                            {saving && <Spinner />}
                            Guardar alterações
                        </Button>
                    </div>
                )}
            </div>
        </>
    );
}

/**
 * O lado da Etsy de uma encomenda que veio de lá: o que o comprador escreveu,
 * o que a Etsy diz do pagamento, e o que ficou por acertar. O comprador é
 * avisado pela Etsy — daqui não sai email nenhum para ele.
 */
function EtsySide({
    etsy,
    orderId,
    shipped,
}: {
    etsy: OrderEtsySide;
    orderId: number;
    /** A encomenda já passou a enviada no 12studio. */
    shipped: boolean;
}) {
    const [asking, setAsking] = useState(false);
    const [sending, setSending] = useState(false);
    const [note, setNote] = useState('');

    const send = () => {
        setSending(true);
        router.post(
            sendShipmentToEtsy(orderId).url,
            { note_to_buyer: note },
            {
                preserveScroll: true,
                onFinish: () => {
                    setSending(false);
                    setAsking(false);
                },
            },
        );
    };

    return (
        <section className="flex flex-col gap-3 rounded-xl border border-border/60 bg-card px-4 py-4 text-sm">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-[13.5px] font-semibold">
                    Venda na Etsy · recibo {etsy.receiptId}
                </h2>
                <a
                    href={etsy.url}
                    target="_blank"
                    rel="noreferrer"
                    className="text-xs text-muted-foreground underline underline-offset-4 hover:text-foreground"
                >
                    Abrir na Etsy
                </a>
            </div>

            {etsy.needsReview && (
                <p className="rounded-lg border border-warning/50 bg-warning-soft px-3 py-2 text-warning-soft-foreground">
                    Esta venda precisa de um olhar
                    {etsy.unmatchedLines.length > 0
                        ? `: ${etsy.unmatchedLines
                              .map(
                                  (line) =>
                                      `${line.quantity}× ${line.sku ?? line.title}`,
                              )
                              .join(
                                  ', ',
                              )} não casou com nenhuma variante do 12studio e entrou como linha livre, sem mexer no stock.`
                        : ' — vê o que mudou na Etsy.'}
                </p>
            )}

            {etsy.buyerMessage !== null && (
                <div>
                    <div className="text-xs text-muted-foreground">
                        Mensagem do comprador
                    </div>
                    <p className="whitespace-pre-line">{etsy.buyerMessage}</p>
                </div>
            )}

            {etsy.giftMessage !== null && (
                <div>
                    <div className="text-xs text-muted-foreground">
                        É uma oferta — mensagem para acompanhar
                    </div>
                    <p className="whitespace-pre-line">{etsy.giftMessage}</p>
                </div>
            )}

            <dl className="grid gap-x-6 gap-y-2 sm:grid-cols-4">
                <div>
                    <dt className="text-xs text-muted-foreground">
                        Pago pelo comprador
                    </dt>
                    <dd className="tabular-nums">
                        {etsy.grossCents === null
                            ? '—'
                            : formatCents(etsy.grossCents)}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">
                        Taxa de processamento
                    </dt>
                    <dd className="tabular-nums">
                        {etsy.feesCents === null
                            ? '—'
                            : `−${formatCents(etsy.feesCents)}`}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">
                        Líquido do pagamento
                    </dt>
                    <dd className="tabular-nums">
                        {etsy.netCents === null
                            ? '—'
                            : formatCents(etsy.netCents)}
                    </dd>
                </div>
                <div>
                    <dt className="text-xs text-muted-foreground">
                        Estado na Etsy
                    </dt>
                    <dd>{etsy.etsyStatus ?? '—'}</dd>
                </div>
            </dl>

            <div className="flex flex-wrap items-center gap-3 border-t border-border/60 pt-3">
                <span className="min-w-0 flex-1">
                    {etsy.shipmentProblem !== null ? (
                        <span role="alert" className="text-destructive">
                            A Etsy não aceitou o envio: {etsy.shipmentProblem}{' '}
                            Marca-a como enviada na Etsy, ou tenta outra vez.
                        </span>
                    ) : etsy.shipmentSentAt !== null ? (
                        `Envio dito à Etsy em ${etsy.shipmentSentAt}. Foi ela que avisou o comprador.`
                    ) : etsy.shippedOnEtsyAt !== null ? (
                        `Marcada como enviada na Etsy (${etsy.shippedOnEtsyAt}).`
                    ) : shipped ? (
                        'Enviada cá, mas a Etsy ainda não sabe.'
                    ) : (
                        'Quando passar a “Enviado”, o 12studio avisa a Etsy — com o seguimento, se o tiver.'
                    )}
                </span>
                {shipped && (
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() => setAsking(true)}
                    >
                        {etsy.shipmentSentAt === null
                            ? 'Dizer à Etsy que foi enviada'
                            : 'Reenviar o seguimento'}
                    </Button>
                )}
            </div>

            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title="Dizer o envio à Etsy"
                description={
                    <>
                        <p>
                            A Etsy manda um email ao comprador de cada vez que
                            isto acontece, com o seguimento que estiver gravado
                            na encomenda. Guarda primeiro a transportadora e o
                            número, se os mudaste.
                        </p>
                        <label className="mt-3 grid gap-1.5 text-sm">
                            <span className="text-xs text-muted-foreground">
                                Mensagem para o comprador (opcional)
                            </span>
                            <Textarea
                                rows={3}
                                maxLength={500}
                                value={note}
                                onChange={(event) =>
                                    setNote(event.target.value)
                                }
                            />
                        </label>
                    </>
                }
                confirmLabel="Avisar a Etsy"
                processing={sending}
                onConfirm={send}
            />

            <p className="text-xs text-pretty text-muted-foreground">
                A taxa de transação e a de publicação não vêm no pagamento:
                estão no extrato da Etsy.
                {etsy.taxCents !== null &&
                    etsy.taxCents > 0 &&
                    ` A Etsy cobrou ainda ${formatCents(etsy.taxCents)} de imposto ao comprador, que entrega ela.`}{' '}
                O comprador é avisado pela Etsy; o 12studio não lhe envia
                emails.
            </p>
        </section>
    );
}

OrdersShow.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Encomendas', href: index() },
        { title: 'Detalhe', href: '#' },
    ],
};

/**
 * Quando a entrega em mão não se consegue combinar: propor ao cliente receber
 * pelos CTT, pagando os portes. Até ele pagar a encomenda fica parada.
 */
function ShippingOffer({ order }: { order: OrderDetail }) {
    const [asking, setAsking] = useState(false);
    const [withdrawing, setWithdrawing] = useState(false);
    const [busy, setBusy] = useState(false);
    const offer = order.shippingOffer;
    const open = offer !== null && offer.status === 'offered';

    const run = (action: 'offer' | 'withdraw') => {
        setBusy(true);
        const request =
            action === 'offer' ? propor(order.id) : retirar(order.id);

        router.visit(request.url, {
            method: request.method,
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setAsking(false);
                setWithdrawing(false);
            },
        });
    };

    return (
        <>
            {open && offer !== null && (
                <div className="mt-2 grid gap-1 border-t border-gold/30 pt-3">
                    <p className="font-semibold">
                        Parada — à espera do cliente
                    </p>
                    <p className="text-muted-foreground">
                        Proposto o envio por CTT (
                        {formatCents(offer.amountCents)}) a {offer.offeredAt}. A
                        encomenda fica parada até o cliente pagar os portes.
                    </p>
                    <PaymentLink
                        url={offer.url}
                        label="Link dos portes (para mandar ao cliente)"
                    />
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={busy}
                            onClick={() => setWithdrawing(true)}
                        >
                            Retirar proposta
                        </Button>
                    </div>
                </div>
            )}

            {order.canOfferShipping && (
                <div className="mt-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={busy}
                        onClick={() => setAsking(true)}
                    >
                        Propor envio por CTT
                    </Button>
                </div>
            )}

            <ConfirmDialog
                open={asking}
                onOpenChange={setAsking}
                title="Propor envio por CTT"
                description={`O cliente recebe um email com um link para pagar os portes (${formatCents(order.shippingOfferAmountCents)}) e receber a encomenda pelos CTT. Até pagar, a encomenda fica parada à espera dele.`}
                confirmLabel="Propor envio"
                processing={busy}
                onConfirm={() => run('offer')}
            />
            <ConfirmDialog
                open={withdrawing}
                onOpenChange={setWithdrawing}
                title="Retirar a proposta"
                description="O link dos portes deixa de funcionar e a encomenda volta às entregas em mão por combinar."
                confirmLabel="Retirar proposta"
                destructive
                processing={busy}
                onConfirm={() => run('withdraw')}
            />
        </>
    );
}

/**
 * A sessão do Stripe direta, para mandar por DM. Dura 24 horas no máximo; gerar
 * outra vez devolve a mesma enquanto estiver aberta, e cria uma nova se expirou.
 */
function GeneratedPaymentLink({ orderId }: { orderId: number }) {
    const [link, setLink] = useState<{ url: string; expiresAt: number } | null>(
        null,
    );
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const generate = () => {
        setBusy(true);
        setError(null);

        postJson<{ url: string; expiresAt: number }>(linkPagamento(orderId).url)
            .then(setLink)
            .catch((failure: Error) => setError(failure.message))
            .finally(() => setBusy(false));
    };

    return (
        <div className="mt-1 grid gap-1.5">
            {link !== null && (
                <>
                    <PaymentLink url={link.url} />
                    <p className="text-xs text-muted-foreground">
                        Válido até{' '}
                        {new Date(link.expiresAt * 1000).toLocaleString(
                            'pt-PT',
                        )}
                    </p>
                </>
            )}
            <Button
                type="button"
                variant="outline"
                size="sm"
                disabled={busy}
                onClick={generate}
            >
                {busy && <Spinner />}
                Gerar link de pagamento
            </Button>
            <InputError message={error ?? undefined} />
        </div>
    );
}

/**
 * O link que se manda ao cliente na conversa: abre o resumo da encomenda e
 * um botão que paga pelo Stripe. Quando o pagamento chega, a encomenda passa
 * sozinha a paga.
 */
function PaymentLink({
    url,
    label = 'Link de pagamento (Stripe)',
}: {
    url: string;
    label?: string;
}) {
    const [copied, setCopied] = useState<'copied' | 'selected' | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const id = useId();

    const flash = (state: 'copied' | 'selected') => {
        setCopied(state);
        window.setTimeout(() => setCopied(null), 2000);
    };

    // O navigator.clipboard so existe em https (e localhost): em
    // http://12studio.test fica o link selecionado, pronto para o Ctrl+C.
    const copy = () => {
        if (!navigator.clipboard) {
            input.current?.select();
            flash('selected');

            return;
        }

        void navigator.clipboard.writeText(url).then(() => flash('copied'));
    };

    return (
        <div className="mt-2 grid gap-1.5 border-t pt-3">
            <Label
                htmlFor={id}
                className="text-xs font-normal text-muted-foreground"
            >
                {label}
            </Label>
            <div className="flex gap-2">
                <Input
                    ref={input}
                    id={id}
                    readOnly
                    value={url}
                    onFocus={(event) => event.currentTarget.select()}
                    className="text-xs"
                />
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    onClick={copy}
                >
                    {copied === 'copied'
                        ? 'Copiado'
                        : copied === 'selected'
                          ? 'Ctrl+C'
                          : 'Copiar'}
                </Button>
            </div>
        </div>
    );
}
