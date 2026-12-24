import type { ReactNode } from 'react';
import { PriceTierCards } from '@/components/admin/price-tier-cards';
import { StatCard } from '@/components/admin/stat-card';
import { formatCents, formatMicros, formatPercentBp } from '@/lib/money';
import { cn } from '@/lib/utils';
import type { PricingBreakdown as Breakdown } from '@/types/pricing';
import {
    PRICE_TIER_LABELS,
    PRICE_TIER_NAMES,
    PRICE_TIER_RULE_LABELS,
} from '@/types/pricing';

type Props = {
    /** Null enquanto faltar peso ou tempo — sem tempo não há cálculo nenhum. */
    result: Breakdown | null;
    /** Total em minutos, para a linha "3h × 145 W × 0,1420 €/kWh". */
    printTimeMinutes: number;
    /** O €/h derivado da máquina, só para as linhas de detalhe. */
    hourlyCostMicros: number;
    printerName: string | null;
    /** True quando não há impressora ativa e os números vieram do config. */
    usingFallbackRate: boolean;
    /** O botão "Aplicar preços", quando quem chama tem onde os aplicar. */
    action?: ReactNode;
    /** O que dizer quando não há resultado. */
    emptyHint?: string;
    /** Logo por baixo dos três níveis — a calculadora põe aqui o preço avaliado. */
    afterTiers?: ReactNode;
};

/** 90 → "1h 30m". Zero minutos é o estado vazio, tratado antes de chegar aqui. */
function formatDuration(minutes: number): string {
    const hours = Math.floor(minutes / 60);
    const rest = minutes % 60;

    if (hours === 0) {
        return `${rest}m`;
    }

    return rest === 0 ? `${hours}h` : `${hours}h ${rest}m`;
}

/**
 * O resultado de um cálculo de preço: os três números grandes, quem ganha o
 * quê, e o detalhe parcela a parcela.
 *
 * O detalhe mostra os valores em micro-euros com toda a precisão — 0,06177 €
 * de eletricidade, 2,10362 € de custo — e não os cêntimos arredondados. É essa
 * a razão de ele existir: quem abre isto quer perceber de onde veio o preço, e
 * um 0,06 € escondia precisamente a conta que se quer ver.
 *
 * Os dois preços mostram-se com IVA incluído — é o que vai para a etiqueta — e
 * tudo o que é custo ou lucro sem ele. Sempre que um número grande com IVA
 * aparece ao lado de um lucro, o valor sem IVA vai junto: sem isso a conta
 * "preço − custo" que quem lê faz de cabeça não dava o lucro que está escrito.
 * Com a taxa do produto a zero não há nada a separar e o painel fica como era.
 */
export function PricingBreakdown({
    result,
    printTimeMinutes,
    hourlyCostMicros,
    printerName,
    usingFallbackRate,
    action,
    emptyHint = 'Preenche o peso e o tempo de impressão para ver o preço.',
    afterTiers,
}: Props) {
    if (result === null) {
        return (
            <div className="rounded-xl border border-dashed border-border/60 p-6 text-center text-sm text-muted-foreground">
                {emptyHint}
            </div>
        );
    }

    const isBatch = result.mode === 'batch';
    const unit = isBatch ? 'por unidade' : 'por peça';
    const hasVat = result.vatRateBp > 0;
    const vat = formatPercentBp(result.vatRateBp);
    const costsHadVat = result.costVatRateBp > 0;
    // O €/h é o da ficha da impressora, com o IVA com que lá foi escrito: as
    // três parcelas de máquina por cima dele já vão sem.
    const machineHint = `${formatDuration(printTimeMinutes)} × ${formatMicros(hourlyCostMicros)}/h${costsHadVat ? ' com IVA' : ''}${printerName ? ` · ${printerName}` : ''}`;

    return (
        <div className="flex flex-col gap-4">
            {usingFallbackRate && (
                <p className="rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-sm text-warning">
                    Não há nenhuma impressora ativa. O cálculo está a usar uma
                    máquina por omissão do ficheiro de configuração (
                    {formatMicros(hourlyCostMicros)}/h) — cria uma impressora
                    para poderes mudar esses valores sem um deploy.
                </p>
            )}

            {result.filamentReference?.exceeded && (
                <p
                    role="alert"
                    className="rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-sm text-warning"
                >
                    O filamento calculado (
                    {formatCents(result.filamentReference.calculatedCents)} com
                    IVA) difere{' '}
                    {formatPercentBp(result.filamentReference.diffBp ?? 0)} do
                    valor do slicer (
                    {formatCents(result.filamentReference.referenceCents)}).
                    Confirma o €/kg do material e o peso.
                </p>
            )}

            {result.marketWarning !== null && (
                <p
                    role="alert"
                    className="rounded-lg border border-warning/40 bg-warning/10 px-3 py-2 text-sm text-warning"
                >
                    {result.marketWarning.message}
                </p>
            )}

            <PriceTierCards result={result} />

            {afterTiers}

            <div className="grid gap-3 sm:grid-cols-2">
                <StatCard
                    label={`Custo real de produção (${unit})`}
                    value={formatCents(result.productionCostCents)}
                    hint={`Material, energia, máquina, trabalho e risco de ${formatPercentBp(result.failureRateBp)}.${costsHadVat ? ' Sem IVA.' : ''}`}
                />
                <StatCard
                    label={
                        hasVat
                            ? 'Preço para revenda (IVA incl.)'
                            : 'Preço para revenda'
                    }
                    value={formatCents(result.wholesalePriceCents)}
                    hint={
                        <>
                            {hasVat &&
                                `${formatCents(result.wholesalePriceExVatCents)} sem IVA · `}
                            Lucro {formatCents(result.wholesaleProfitCents)} ·
                            margem {formatPercentBp(result.wholesaleMarginBp)}
                        </>
                    }
                />
            </div>

            <div className="grid gap-3 sm:grid-cols-2">
                <Party
                    title="O meu lucro"
                    note={
                        hasVat
                            ? `Sem IVA: o que fica dos preços acima depois de entregares os ${vat}.`
                            : undefined
                    }
                    rows={[
                        {
                            label: 'Venda a revendedor',
                            price: hasVat
                                ? result.wholesalePriceCents
                                : undefined,
                            revenue: result.wholesalePriceExVatCents,
                            profit: result.wholesaleProfitCents,
                            marginBp: result.wholesaleMarginBp,
                        },
                        {
                            label: 'Venda direta',
                            price: hasVat ? result.retailPriceCents : undefined,
                            revenue: result.retailPriceExVatCents,
                            profit: result.directProfitCents,
                            marginBp: result.directMarginBp,
                        },
                    ]}
                    cost={result.productionCostCents}
                />

                <div className="rounded-xl border border-border/60 bg-card p-4">
                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        Revendedor
                    </h3>
                    <dl className="mt-3 grid grid-cols-2 gap-x-6 gap-y-2 text-sm">
                        <Metric
                            label="Compra"
                            value={formatCents(result.wholesalePriceCents)}
                        />
                        <Metric
                            label="Venda recomendada"
                            value={formatCents(result.retailPriceCents)}
                        />
                        <Metric
                            label="Lucro"
                            value={formatCents(result.resellerProfitCents)}
                            hint={hasVat ? 'sem IVA' : undefined}
                        />
                        <Metric
                            label="Margem"
                            value={formatPercentBp(result.resellerMarginBp)}
                            hint={`markup ${formatPercentBp(result.resellerMarkupBp)}`}
                        />
                    </dl>
                </div>
            </div>

            {/*
             * Só aparece quando há mesmo comissões. A zero, este bloco era uma
             * linha de zeros a ocupar espaço em todos os cálculos de quem
             * vende só na própria loja.
             */}
            {result.channelFeeMicros > 0 && (
                <div className="rounded-xl border border-border/60 bg-card p-4">
                    <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        Custos de venda
                    </h3>
                    <p className="mt-1 text-xs text-muted-foreground">
                        Fora do custo de produção: não custam nada produzir, só
                        entram no que sobra da venda direta.
                    </p>
                    <dl className="mt-3 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-3">
                        <Metric
                            label="Comissão do canal"
                            value={formatCents(result.channelFeeCents)}
                        />
                        <Metric
                            label="Lucro líquido"
                            value={formatCents(result.netDirectProfitCents)}
                        />
                        <Metric
                            label="Margem líquida"
                            value={formatPercentBp(result.netDirectMarginBp)}
                        />
                    </dl>
                </div>
            )}

            {result.quantity > 1 && (
                <p className="text-sm text-muted-foreground">
                    {isBatch
                        ? `A mesa inteira (${result.quantity} unidades)`
                        : `${result.quantity} unidades`}
                    : custo{' '}
                    <strong className="text-foreground tabular-nums">
                        {formatCents(result.job.productionCostCents)}
                    </strong>
                    , revenda{' '}
                    <strong className="text-foreground tabular-nums">
                        {formatCents(result.job.wholesalePriceCents)}
                    </strong>
                    , cliente{' '}
                    <strong className="text-foreground tabular-nums">
                        {formatCents(result.job.retailPriceCents)}
                    </strong>
                    .
                </p>
            )}

            {action}

            {/*
             * <details> nativo e não um Collapsible: abre e fecha com o teclado
             * sem uma linha de JavaScript, e o estado sobrevive a um recarregar
             * parcial do Inertia porque vive no DOM e não no React.
             */}
            <details className="group rounded-xl border border-border/60 bg-card">
                <summary className="cursor-pointer list-none p-4 text-sm font-medium select-none">
                    <span className="group-open:hidden">
                        Ver cálculo detalhado
                    </span>
                    <span className="hidden group-open:inline">
                        Esconder cálculo
                    </span>
                </summary>

                <div className="flex flex-col gap-6 border-t border-border/60 p-4">
                    <section>
                        <h3 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Custo de produção
                        </h3>
                        {costsHadVat && (
                            <p className="mb-2 text-xs text-muted-foreground">
                                Tudo sem IVA: ao que se compra foi tirado o de{' '}
                                {formatPercentBp(result.costVatRateBp)} que vem
                                nos preços que escreveste, porque o deduzes. A
                                mão de obra fica como está — o teu trabalho não
                                traz IVA para tirar.
                            </p>
                        )}
                        <table className="w-full text-sm">
                            <tbody className="[&_td]:py-1.5 [&_th]:py-1.5">
                                <Step
                                    label="Filamento"
                                    detail={`${isBatch ? 'da mesa, ' : ''}peso × preço por grama`}
                                    value={formatMicros(
                                        result.filamentCostMicros,
                                    )}
                                />
                                <Step
                                    label="Eletricidade"
                                    detail={`${formatDuration(printTimeMinutes)} de impressão à tarifa da casa`}
                                    value={formatMicros(
                                        result.electricityCostMicros,
                                    )}
                                />
                                <Step
                                    label="Depreciação da impressora"
                                    detail="a máquina a pagar-se a si própria nas peças que faz"
                                    value={formatMicros(
                                        result.depreciationCostMicros,
                                    )}
                                />
                                <Step
                                    label="Manutenção"
                                    detail="nozzle, hotend, correias, lubrificação"
                                    value={formatMicros(
                                        result.maintenanceCostMicros,
                                    )}
                                />
                                <Step
                                    label="Mão de obra"
                                    detail={laborDetail(result)}
                                    value={formatMicros(result.laborCostMicros)}
                                />
                                <Step
                                    label="Embalagem"
                                    detail="saco, caixa, etiqueta"
                                    value={formatMicros(
                                        result.packagingCostMicros,
                                    )}
                                />
                                <Step
                                    label="Componentes"
                                    detail="ímanes, argolas, feltro, parafusos"
                                    value={formatMicros(
                                        result.componentsCostMicros,
                                    )}
                                />
                                <Step
                                    label="Subtotal"
                                    detail={`a soma das sete parcelas, ${unit}`}
                                    value={formatMicros(
                                        result.baseProductionCostMicros,
                                    )}
                                    emphasis
                                />
                                <Step
                                    label="Risco de falhas"
                                    detail={`o custo divide-se por (1 − ${formatPercentBp(result.failureRateBp)}), não se multiplica: a peça falhada também gastou tudo`}
                                    value={formatMicros(
                                        result.failureCostMicros,
                                    )}
                                />
                                <Step
                                    label="Custo real"
                                    detail={`o que custa mesmo produzir, ${unit}`}
                                    value={formatMicros(
                                        result.productionCostMicros,
                                    )}
                                    emphasis
                                />
                            </tbody>
                        </table>
                        <p className="mt-2 text-xs text-muted-foreground">
                            Máquina: {machineHint}.
                        </p>
                    </section>

                    <section>
                        <h3 className="mb-2 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                            Preços
                        </h3>
                        <p className="mb-2 text-xs text-muted-foreground">
                            Cada nível é o maior de: a regra da margem; o custo
                            mais as horas de impressora × o lucro por hora do
                            nível
                            {result.quote &&
                                '; o custo mais o lucro mínimo do trabalho, a dividir pelas peças'}
                            . Com IVA, sempre para cima até ,49 ou ,99.
                        </p>
                        <table className="w-full text-sm">
                            <tbody className="[&_td]:py-1.5 [&_th]:py-1.5">
                                <Step
                                    label="Regra da margem: revenda bruta"
                                    detail={`${result.quoteExtrasCostMicros > 0 ? 'custo sem os extras de orçamento' : 'custo'} ÷ (1 − ${formatPercentBp(result.targetWholesaleMarginBp)})${hasVat ? ` × (1 + ${vat} de IVA)` : ''}, depois aos 0,50 € (0,10 € abaixo de 3 €)`}
                                    value={formatMicros(
                                        result.rawWholesalePriceMicros,
                                    )}
                                />
                                <Step
                                    label="Regra da margem: cliente"
                                    detail={`revenda ÷ (1 − ${formatPercentBp(result.targetResellerMarginBp)}). Era o preço sugerido antes: ${formatCents(result.marginRetailPriceCents)}`}
                                    value={formatMicros(
                                        result.rawRetailPriceMicros,
                                    )}
                                />
                                {result.quoteExtrasCostMicros > 0 && (
                                    <Step
                                        label="Extras de orçamento"
                                        detail="mínimo de trabalho, placas e trocas de cor: somam-se à regra da margem ao custo, sem margem em cima"
                                        value={formatMicros(
                                            result.quoteExtrasCostMicros,
                                        )}
                                    />
                                )}
                                {PRICE_TIER_NAMES.map((name) => (
                                    <Step
                                        key={name}
                                        label={PRICE_TIER_LABELS[name]}
                                        detail={`decidido ${PRICE_TIER_RULE_LABELS[result.tiers[name].rule]}${hasVat ? ', IVA incluído' : ''}`}
                                        value={formatCents(
                                            result.tiers[name].priceCents,
                                        )}
                                        emphasis={name === 'recommended'}
                                    />
                                ))}
                                <Step
                                    label="Preço para revenda"
                                    detail={
                                        WHOLESALE_RULE_LABELS[
                                            result.wholesaleRule
                                        ]
                                    }
                                    value={formatCents(
                                        result.wholesalePriceCents,
                                    )}
                                    emphasis
                                />
                                {hasVat && (
                                    <>
                                        <Step
                                            label="Sem IVA"
                                            detail="o que entra na loja quando o cliente paga"
                                            value={formatCents(
                                                result.retailPriceExVatCents,
                                            )}
                                        />
                                        <Step
                                            label="IVA"
                                            detail={`${vat} sobre o valor de cima, para entregar`}
                                            value={formatCents(
                                                result.retailVatCents,
                                            )}
                                        />
                                    </>
                                )}
                            </tbody>
                        </table>
                    </section>
                </div>
            </details>
        </div>
    );
}

const WHOLESALE_RULE_LABELS: Record<Breakdown['wholesaleRule'], string> = {
    share: 'uma fração do Recomendado, para cima até ,49 ou ,99',
    floor: 'o chão: custo com IVA × o mínimo das definições',
    minimum_price: 'o preço mínimo de revenda das definições',
};

/** "30 min: 5 de trabalho ativo + 15 para o mínimo + 5 de placas + 5 de cor". */
function laborDetail(result: Breakdown): string {
    const { base, quote_minimum, plates, color_changes } =
        result.laborBreakdownMinutes;
    const baseLabel =
        result.mode === 'batch'
            ? `${base} da mesa (preparação + acabamento)`
            : `${base} de trabalho ativo`;
    const parts = [
        baseLabel,
        quote_minimum > 0 && `${quote_minimum} até ao mínimo de um orçamento`,
        plates > 0 && `${plates} das placas a mais`,
        color_changes > 0 && `${color_changes} das trocas de cor`,
    ].filter(Boolean);

    return `${result.laborMinutes} min: ${parts.join(' + ')}`;
}

/** Um bloco "receita − custo = lucro" por tipo de venda. */
function Party({
    title,
    note,
    rows,
    cost,
}: {
    title: string;
    /** Uma linha por baixo do título, quando a receita não é o preço à vista. */
    note?: string;
    rows: {
        label: string;
        /**
         * O preço com IVA de onde a receita saiu. Sem ele, "5,69 €" não se
         * liga aos 7,00 € do cartão de cima e o lucro da venda direta parece
         * não estar em lado nenhum. Fica de fora quando não há IVA: aí a
         * receita já é o preço.
         */
        price?: number;
        revenue: number;
        profit: number;
        marginBp: number;
    }[];
    cost: number;
}) {
    return (
        <div className="rounded-xl border border-border/60 bg-card p-4">
            <h3 className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                {title}
            </h3>
            {note && (
                <p className="mt-1 text-xs text-muted-foreground">{note}</p>
            )}
            <div className="mt-3 flex flex-col gap-3">
                {rows.map((row) => (
                    <div key={row.label}>
                        <p className="text-xs text-muted-foreground">
                            {row.label}
                            {row.price !== undefined && (
                                <>
                                    {' a '}
                                    <span className="font-medium text-foreground tabular-nums">
                                        {formatCents(row.price)}
                                    </span>
                                    {' (IVA incl.)'}
                                </>
                            )}
                        </p>
                        <p className="text-sm tabular-nums">
                            {formatCents(row.revenue)} − {formatCents(cost)} ={' '}
                            <strong>{formatCents(row.profit)}</strong>
                            <span className="ml-1.5 text-xs text-muted-foreground">
                                {formatPercentBp(row.marginBp)}
                            </span>
                        </p>
                    </div>
                ))}
            </div>
        </div>
    );
}

function Metric({
    label,
    value,
    hint,
}: {
    label: string;
    value: string;
    hint?: string;
}) {
    return (
        <div>
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd className="font-medium tabular-nums">
                {value}
                {hint && (
                    <span className="ml-1.5 text-xs font-normal text-muted-foreground">
                        {hint}
                    </span>
                )}
            </dd>
        </div>
    );
}

function Step({
    label,
    detail,
    value,
    emphasis = false,
}: {
    label: string;
    detail: string;
    value: string;
    emphasis?: boolean;
}) {
    return (
        <tr className="border-b border-border/40 last:border-0">
            <th
                scope="row"
                className={cn(
                    'text-left',
                    emphasis ? 'font-semibold' : 'font-normal',
                )}
            >
                {label}
                <span className="mt-0.5 block text-xs font-normal text-muted-foreground">
                    {detail}
                </span>
            </th>
            <td
                className={cn(
                    'text-right align-top tabular-nums',
                    emphasis && 'font-semibold',
                )}
            >
                {value}
            </td>
        </tr>
    );
}
