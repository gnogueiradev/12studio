import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Panel } from '@/components/admin/panel';
import { SaveBar } from '@/components/admin/save-bar';
import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/hooks/use-unsaved-changes';
import { precos } from '@/routes/admin/definicoes';
import type { PricingSettingsForm } from '@/types/pricing';

type Props = {
    pricing: PricingSettingsForm;
};

/** Os três níveis, pela ordem em que os preços sobem. */
const TIERS = [
    {
        key: 'minimum',
        label: 'Mínimo',
        perHour: 'tier_minimum_profit_per_hour',
        jobProfit: 'tier_minimum_job_profit',
    },
    {
        key: 'recommended',
        label: 'Recomendado',
        perHour: 'tier_recommended_profit_per_hour',
        jobProfit: 'tier_recommended_job_profit',
    },
    {
        key: 'premium',
        label: 'Premium',
        perHour: 'tier_premium_profit_per_hour',
        jobProfit: 'tier_premium_job_profit',
    },
] as const;

/**
 * Os parâmetros da calculadora de preços.
 *
 * O que NÃO está aqui, de propósito:
 *
 *   1. os números da MÁQUINA — potência, preço de compra, vida útil,
 *      manutenção. São propriedades de cada impressora e vivem em Impressoras;
 *      duas máquinas não custam o mesmo por hora. O que é global é a tarifa da
 *      luz, porque o contrato é da casa;
 *   2. os arredondamentos: os preços sugeridos terminam sempre em ,49 ou ,99,
 *      para cima. São regras comerciais fixas — ninguém anuncia uma peça a
 *      63,40 € — e mexer-lhes partia a lista de preços em vez de a afinar.
 */
export function PricingSettingsPanel({ pricing }: Props) {
    const {
        data,
        setData,
        setDefaults,
        patch,
        processing,
        errors,
        clearErrors,
    } = useForm<PricingSettingsForm>({ ...pricing });

    const [saved, setSaved] = useState(false);

    // Contra as props. Depois de gravar, o servidor pode devolver o mesmo
    // número noutra forma ("0,142" → "0.1420"): o onSuccess realinha o
    // formulário com o que veio, e essa diferença não fica "por guardar".
    const dirty = JSON.stringify(data) !== JSON.stringify(pricing);

    useUnsavedChanges(dirty);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        patch(precos().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                const fresh = {
                    ...(page.props as unknown as Props).pricing,
                };

                setData(fresh);
                setDefaults(fresh);
                setSaved(true);
                // O prefetch da barra lateral guardou as páginas com as props
                // de antes de gravar.
                router.flushAll();
            },
        });
    };

    const discard = () => {
        setData({ ...pricing });
        clearErrors();
    };

    /*
     * Atualiza pelo objeto inteiro e não por chave: o `setData(key, value)` do
     * Inertia tem um tipo condicional que não sobrevive a um wrapper genérico.
     */
    const change = <K extends keyof PricingSettingsForm>(
        key: K,
        value: PricingSettingsForm[K],
    ) => {
        setSaved(false);
        setData((current) => ({ ...current, [key]: value }));
    };

    return (
        <form onSubmit={submit} className="flex max-w-2xl flex-col gap-4">
            <Panel
                title="Preços 3D"
                description="O que custa operar, quanto vale o teu tempo e que margens queres. Os números de cada máquina — potência, preço, vida útil, manutenção — vivem em Impressoras."
            >
                <div className="flex flex-col gap-6">
                    <fieldset>
                        <legend className="text-sm font-medium">
                            Custos de operação
                        </legend>
                        <div className="mt-3 grid gap-4 sm:grid-cols-2">
                            <Field
                                id="electricity_price"
                                label="Preço da eletricidade (€/kWh)"
                                step="0.0001"
                                hint="Quatro casas: 0,1420 e 0,1440 €/kWh não são o mesmo tarifário, e a diferença multiplica-se por todas as horas do ano."
                                value={data.electricity_price}
                                error={errors.electricity_price}
                                onChange={(value) =>
                                    change('electricity_price', value)
                                }
                            />
                            <Field
                                id="labor_rate"
                                label="Valor do meu trabalho (€/h)"
                                hint="Só conta o tempo em que estás mesmo a mexer na peça."
                                more="As horas em que a máquina trabalha sozinha pagam-se noutras parcelas."
                                value={data.labor_rate}
                                error={errors.labor_rate}
                                onChange={(value) =>
                                    change('labor_rate', value)
                                }
                            />
                            <Field
                                id="active_labor_minutes"
                                label="Trabalho ativo por peça (min)"
                                step="1"
                                hint="Preparar, trocar filamento, tirar da mesa, rebarbar, limpar, montar, embalar."
                                more="Cada variante pode dizer outro número."
                                value={String(data.active_labor_minutes)}
                                error={errors.active_labor_minutes}
                                onChange={(value) =>
                                    change(
                                        'active_labor_minutes',
                                        Number(value || 0),
                                    )
                                }
                            />
                            <Field
                                id="setup_labor_minutes"
                                label="Preparação por impressão (min)"
                                step="1"
                                hint="Só em lote, e só uma vez por mesa: montar, lançar, tirar a placa."
                                more="É isto que dilui quando se imprimem doze de uma vez."
                                value={String(data.setup_labor_minutes)}
                                error={errors.setup_labor_minutes}
                                onChange={(value) =>
                                    change(
                                        'setup_labor_minutes',
                                        Number(value || 0),
                                    )
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="border-t border-border/60 pt-6">
                        <legend className="text-sm font-medium">IVA</legend>
                        <p className="mt-1 mb-3 text-sm text-muted-foreground">
                            Cobras IVA nas vendas e deduzes o das compras, por
                            isso nenhum dos dois é dinheiro teu: a calculadora
                            faz a conta toda sem IVA e só o soma no fim, para
                            chegar ao preço da montra. O IVA da venda é o de
                            cada produto.
                        </p>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field
                                id="cost_vat_percent"
                                label="IVA incluído nos custos (%)"
                                hint="O que vem dentro dos preços que escreves: filamento, impressoras, manutenção, embalagem, componentes e luz."
                                more="A calculadora tira-o antes de fazer a conta; o teu trabalho fica de fora. Põe 0 se já escreves os custos sem IVA."
                                value={data.cost_vat_percent}
                                error={errors.cost_vat_percent}
                                onChange={(value) =>
                                    change('cost_vat_percent', value)
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="border-t border-border/60 pt-6">
                        <legend className="text-sm font-medium">Risco</legend>
                        <div className="mt-3 grid gap-4 sm:grid-cols-2">
                            <Field
                                id="failure_rate_percent"
                                label="Taxa de falhas (%)"
                                hint="Aplica-se ao custo TODO, e divide em vez de somar: o custo passa a custo ÷ (1 − taxa)."
                                more="Somar 5% recuperava menos do que se perdeu, porque a peça falhada também gastou filamento, luz e horas de máquina."
                                value={data.failure_rate_percent}
                                error={errors.failure_rate_percent}
                                onChange={(value) =>
                                    change('failure_rate_percent', value)
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="border-t border-border/60 pt-6">
                        <legend className="text-sm font-medium">Margens</legend>
                        <p className="mt-1 mb-3 text-sm text-muted-foreground">
                            Margens sobre a VENDA, não markup sobre o custo: 40%
                            quer dizer que 40 cêntimos de cada euro faturado
                            sobram. Numa peça de catálogo, a tua margem fica
                            sempre igual ou acima do que pedires aqui. A do
                            revendedor pode ficar abaixo: a revenda sugerida
                            arredonda para cima e segue também a % do
                            Recomendado.
                        </p>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field
                                id="wholesale_margin_percent"
                                label="Margem de revenda (%)"
                                hint="A tua, quando vendes a quem revende."
                                value={data.wholesale_margin_percent}
                                error={errors.wholesale_margin_percent}
                                onChange={(value) =>
                                    change('wholesale_margin_percent', value)
                                }
                            />
                            <Field
                                id="reseller_margin_percent"
                                label="Margem do revendedor (%)"
                                hint="A que queres DEIXAR a quem te compra."
                                more="O preço ao cliente sai do preço de revenda, e não do teu custo — é o que garante que uma loja consegue viver do que compra aqui."
                                value={data.reseller_margin_percent}
                                error={errors.reseller_margin_percent}
                                onChange={(value) =>
                                    change('reseller_margin_percent', value)
                                }
                            />
                            <Field
                                id="minimum_wholesale_price"
                                label="Preço mínimo de revenda (€)"
                                hint="O chão para peças muito pequenas — nem que seja pelo saco, a etiqueta e o tempo de atender."
                                value={data.minimum_wholesale_price}
                                error={errors.minimum_wholesale_price}
                                onChange={(value) =>
                                    change('minimum_wholesale_price', value)
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="border-t border-border/60 pt-6">
                        <legend className="text-sm font-medium">
                            Custos de venda
                        </legend>
                        <p className="mt-1 mb-3 text-sm text-muted-foreground">
                            Comissões de marketplace, terminal ou plataforma.
                            Não entram no custo de produção — não custam nada
                            produzir — e por isso não mexem no preço, só no que
                            sobra dele. A zero, o bloco do lucro líquido nem
                            aparece na calculadora.
                        </p>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field
                                id="channel_fixed_fee"
                                label="Taxa fixa por venda (€)"
                                value={data.channel_fixed_fee}
                                error={errors.channel_fixed_fee}
                                onChange={(value) =>
                                    change('channel_fixed_fee', value)
                                }
                            />
                            <Field
                                id="channel_percentage_fee"
                                label="Comissão (%)"
                                value={data.channel_percentage_fee}
                                error={errors.channel_percentage_fee}
                                onChange={(value) =>
                                    change('channel_percentage_fee', value)
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="border-t border-border/60 pt-6">
                        <legend className="text-sm font-medium">
                            Prazo de entrega
                        </legend>
                        <div className="mt-3 grid gap-4 sm:grid-cols-2">
                            <Field
                                id="print_hours_per_day"
                                label="Horas de impressão por dia"
                                hint="Quantas horas as impressoras imprimem num dia útil. Faz o prazo das encomendas grandes."
                                step="1"
                                value={String(data.print_hours_per_day)}
                                error={errors.print_hours_per_day}
                                onChange={(value) =>
                                    change(
                                        'print_hours_per_day',
                                        Number(value || 0),
                                    )
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="border-t border-border/60 pt-6">
                        <legend className="text-sm font-medium">
                            Orçamentos
                        </legend>
                        <p className="mt-1 mb-3 text-sm text-muted-foreground">
                            Só na calculadora livre (e no pricing_calculate): um
                            trabalho por medida leva sempre mais tempo teu do
                            que uma peça de catálogo. Nunca mexem no custo das
                            variantes.
                        </p>
                        <div className="grid gap-4 sm:grid-cols-2">
                            <Field
                                id="quote_min_labor_minutes"
                                label="Trabalho mínimo (min)"
                                step="1"
                                hint="Por impressão: falar com o cliente, preparar o ficheiro, lançar."
                                more="Substitui o trabalho ativo quando este é menor."
                                value={String(data.quote_min_labor_minutes)}
                                error={errors.quote_min_labor_minutes}
                                onChange={(value) =>
                                    change(
                                        'quote_min_labor_minutes',
                                        Number(value || 0),
                                    )
                                }
                            />
                            <Field
                                id="labor_minutes_per_extra_plate"
                                label="Por placa adicional (min)"
                                step="1"
                                value={String(
                                    data.labor_minutes_per_extra_plate,
                                )}
                                error={errors.labor_minutes_per_extra_plate}
                                onChange={(value) =>
                                    change(
                                        'labor_minutes_per_extra_plate',
                                        Number(value || 0),
                                    )
                                }
                            />
                            <Field
                                id="labor_minutes_per_color_change"
                                label="Por troca manual de cor (min)"
                                step="1"
                                value={String(
                                    data.labor_minutes_per_color_change,
                                )}
                                error={errors.labor_minutes_per_color_change}
                                onChange={(value) =>
                                    change(
                                        'labor_minutes_per_color_change',
                                        Number(value || 0),
                                    )
                                }
                            />
                            <Field
                                id="design_rate"
                                label="Hora de design (€/h)"
                                hint="Cobra-se uma vez por trabalho, e só no preço Premium."
                                value={data.design_rate}
                                error={errors.design_rate}
                                onChange={(value) =>
                                    change('design_rate', value)
                                }
                            />
                        </div>
                    </fieldset>

                    <fieldset className="border-t border-border/60 pt-6">
                        <legend className="text-sm font-medium">
                            Os três preços sugeridos
                        </legend>
                        <p className="mt-1 mb-3 text-sm text-muted-foreground">
                            Cada nível é o MAIOR de três preços: a margem de
                            cima, o custo mais as horas de impressora × o lucro
                            por hora, e (só em orçamentos) o custo mais o lucro
                            mínimo do trabalho, a dividir pelas peças. É a hora
                            que paga as peças leves e demoradas.
                        </p>
                        <div className="grid gap-4 sm:grid-cols-3">
                            {TIERS.map((tier) => (
                                <div key={tier.key} className="grid gap-4">
                                    <p className="text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                                        {tier.label}
                                    </p>
                                    <Field
                                        id={tier.perHour}
                                        label="Lucro por hora (€/h)"
                                        value={data[tier.perHour]}
                                        error={errors[tier.perHour]}
                                        onChange={(value) =>
                                            change(tier.perHour, value)
                                        }
                                    />
                                    <Field
                                        id={tier.jobProfit}
                                        label="Lucro mínimo por trabalho (€)"
                                        value={data[tier.jobProfit]}
                                        error={errors[tier.jobProfit]}
                                        onChange={(value) =>
                                            change(tier.jobProfit, value)
                                        }
                                    />
                                </div>
                            ))}
                        </div>
                        <div className="mt-4 grid gap-4 sm:grid-cols-2">
                            <Field
                                id="wholesale_share_percent"
                                label="Revenda (% do Recomendado)"
                                value={data.wholesale_share_percent}
                                error={errors.wholesale_share_percent}
                                onChange={(value) =>
                                    change('wholesale_share_percent', value)
                                }
                            />
                            <Field
                                id="wholesale_floor_percent"
                                label="Revenda mínima (% do custo com IVA)"
                                hint="130 = nunca abaixo de 1,3 × o custo com IVA."
                                value={data.wholesale_floor_percent}
                                error={errors.wholesale_floor_percent}
                                onChange={(value) =>
                                    change('wholesale_floor_percent', value)
                                }
                            />
                            <Field
                                id="filament_reference_tolerance_percent"
                                label="Tolerância do filamento (%)"
                                hint="Avisa quando o filamento calculado e o do slicer diferem mais do que isto."
                                value={
                                    data.filament_reference_tolerance_percent
                                }
                                error={
                                    errors.filament_reference_tolerance_percent
                                }
                                onChange={(value) =>
                                    change(
                                        'filament_reference_tolerance_percent',
                                        value,
                                    )
                                }
                            />
                        </div>
                    </fieldset>
                </div>
            </Panel>

            <SaveBar
                dirty={dirty}
                processing={processing}
                saved={saved ? 'Guardado. Os preços novos valem já.' : null}
                onDiscard={discard}
            />
        </form>
    );
}

function Field({
    id,
    label,
    hint,
    more,
    value,
    error,
    step = '0.01',
    onChange,
}: {
    id: string;
    label: string;
    /** Uma frase, sempre à vista. */
    hint?: string;
    /** O resto da explicação, fechado num "Saber mais". */
    more?: string;
    value: string;
    error?: string;
    /** "1" para os campos de minutos, "0.0001" para a tarifa da luz. */
    step?: string;
    onChange: (value: string) => void;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="number"
                step={step}
                min={0}
                value={value}
                onChange={(event) => onChange(event.target.value)}
                required
                className="max-w-40"
            />
            {hint && <p className="text-xs text-muted-foreground">{hint}</p>}
            {/*
             * <details> e não um botão com estado: abre com o teclado e o
             * leitor de ecrã anuncia-o como expansível sem ARIA nenhum.
             */}
            {more && (
                <details className="text-xs text-muted-foreground">
                    <summary className="w-fit cursor-pointer underline-offset-4 hover:text-foreground hover:underline">
                        Saber mais
                        <span className="sr-only"> sobre {label}</span>
                    </summary>
                    <p className="mt-1">{more}</p>
                </details>
            )}
            <InputError message={error} />
        </div>
    );
}
