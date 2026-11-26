import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { PriceEvaluationCard } from '@/components/admin/price-evaluation-card';
import { PricingBreakdown } from '@/components/admin/pricing-breakdown';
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
import { formatCents, formatMicros } from '@/lib/money';
import type { Option } from '@/lib/options';
import { cn } from '@/lib/utils';
import { calculadora } from '@/routes/admin';
import { index as impressorasIndex } from '@/routes/admin/impressoras';
import { index as materiaisIndex } from '@/routes/admin/materiais';
import type { MaterialOption } from '@/types/catalog';
import type {
    PriceEvaluation,
    PricingBreakdown as Breakdown,
    PricingFormFields,
    PricingMode,
    PrinterProfileOption,
} from '@/types/pricing';
import { PRICING_MODES } from '@/types/pricing';

type Props = {
    inputs: PricingFormFields;
    /** Null enquanto faltar peso ou tempo. */
    result: Breakdown | null;
    /** O preço escolhido face aos níveis. Null sem preço ou sem cálculo. */
    evaluation: PriceEvaluation | null;
    /**
     * Quanto tempo de impressão cabe no Mínimo ao preço escolhido. Só conta
     * com `evaluation`; aí, null quer dizer que nem a zero minutos cabe.
     */
    maxPrintMinutes: number | null;
    hourlyCostMicros: number;
    usingFallbackRate: boolean;
    printers: PrinterProfileOption[];
    materials: MaterialOption[];
    modes: Option[];
    /** O que acontece se o campo do trabalho ativo ficar vazio. */
    defaultActiveLaborMinutes: number;
};

/**
 * Espera antes de pedir um novo cálculo. Curto o suficiente para parecer ao
 * vivo, longo o suficiente para não disparar um pedido por tecla.
 */
const DEBOUNCE_MS = 300;

/** "4h12": o mesmo formato que o pricing_calculate devolve. */
function formatHoursMinutes(minutes: number): string {
    return `${Math.floor(minutes / 60)}h${String(minutes % 60).padStart(2, '0')}`;
}

/**
 * Calculadora de preços.
 *
 * O cálculo é do SERVIDOR, sempre — a página não espelha a fórmula. Duas razões
 * concretas: o projeto não tem runner de testes JavaScript, e os números caem em
 * cima das fronteiras de arredondamento (6,125 € é exatamente meio degrau de
 * 0,50 €), portanto um espelho em vírgula flutuante discordaria do servidor num
 * cêntimo de vez em quando — sem nunca falhar teste nenhum.
 *
 * O estado vive no URL. Um preço fica partilhável, e o botão "recuar" do browser
 * faz o que se espera.
 */
export default function CalculadoraIndex({
    inputs,
    result,
    evaluation,
    maxPrintMinutes,
    hourlyCostMicros,
    usingFallbackRate,
    printers,
    materials,
    modes,
    defaultActiveLaborMinutes,
}: Props) {
    const [fields, setFields] = useState<PricingFormFields>(inputs);

    /*
     * O primeiro render não pode pedir nada: as props que acabaram de chegar já
     * correspondem a estes campos, e um pedido aqui era um round-trip para
     * confirmar o que a página já sabe.
     */
    const mounted = useRef(false);

    useEffect(() => {
        if (!mounted.current) {
            mounted.current = true;

            return;
        }

        const timer = setTimeout(() => {
            router.get(
                calculadora().url,
                { ...fields },
                {
                    only: [
                        'inputs',
                        'result',
                        'evaluation',
                        'maxPrintMinutes',
                        'hourlyCostMicros',
                        'usingFallbackRate',
                    ],
                    preserveState: true,
                    preserveScroll: true,
                    // `replace` para vinte teclas não deixarem vinte entradas no
                    // histórico — recuar tem de sair da calculadora, não desfazer
                    // um dígito de cada vez.
                    replace: true,
                },
            );
        }, DEBOUNCE_MS);

        return () => clearTimeout(timer);
    }, [fields]);

    const patch = (changes: Partial<PricingFormFields>) =>
        setFields((current) => ({ ...current, ...changes }));

    const printer = printers.find((p) => p.id === fields.printer_profile_id);
    const isBatch = fields.mode === PRICING_MODES.batch;
    const hasMaterials = materials.length > 0;

    return (
        <>
            <Head title="Calculadora de preços" />
            <div className="flex h-full flex-1 flex-col gap-4 p-4">
                <PageHeader
                    title="Calculadora de preços"
                    description="Quanto custa imprimir uma peça, e por quanto vendê-la. O tempo de impressão conta tanto como o plástico."
                />

                <div className="grid gap-4 lg:grid-cols-[minmax(0,22rem)_minmax(0,1fr)]">
                    <Panel
                        title="O trabalho"
                        description="Os números que o slicer te dá."
                    >
                        <div className="flex flex-col gap-4">
                            <div className="grid gap-2">
                                <Label>Como é impresso</Label>
                                {/*
                                 * Botões e não um select: são duas opções, e a
                                 * escolha muda o significado dos campos que
                                 * estão logo por baixo — vale a pena ver as
                                 * duas ao mesmo tempo.
                                 */}
                                <div className="flex gap-2">
                                    {modes.map((mode) => (
                                        <button
                                            key={mode.value}
                                            type="button"
                                            aria-pressed={
                                                fields.mode === mode.value
                                            }
                                            onClick={() =>
                                                patch({
                                                    mode: mode.value as PricingMode,
                                                })
                                            }
                                            className={cn(
                                                'flex-1 rounded-lg border px-3 py-2 text-xs transition-colors',
                                                fields.mode === mode.value
                                                    ? 'border-primary bg-primary/10 font-medium text-foreground'
                                                    : 'border-border/60 text-muted-foreground hover:border-border',
                                            )}
                                        >
                                            {mode.label}
                                        </button>
                                    ))}
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    {isBatch
                                        ? 'Dá o peso e o tempo da mesa inteira — é o que o slicer mostra, e é o tempo que a impressora fica ocupada.'
                                        : 'Dá o peso e o tempo de UMA peça. A quantidade só multiplica no fim.'}
                                </p>
                            </div>

                            {/*
                             * Material e não cor: é a bobine que tem preço/kg.
                             * O €/kg aparece dentro da própria opção, tal como o
                             * custo/hora da impressora — é precisamente aquilo
                             * sobre que se está a decidir.
                             *
                             * Não há campo de preço separado, de propósito: era
                             * o mesmo facto escrito em dois sítios, e o segundo
                             * ficava a mostrar o valor antigo depois de se
                             * trocar de filamento. Um valor que não existe em
                             * estado não pode ficar desatualizado.
                             */}
                            <div className="grid gap-2">
                                <Label>Material / filamento</Label>
                                <Select
                                    value={
                                        fields.material_id === null
                                            ? ''
                                            : String(fields.material_id)
                                    }
                                    onValueChange={(value) =>
                                        patch({ material_id: Number(value) })
                                    }
                                    disabled={!hasMaterials}
                                >
                                    <SelectTrigger aria-label="Material">
                                        <SelectValue
                                            placeholder={
                                                hasMaterials
                                                    ? 'Escolhe um filamento'
                                                    : 'Nenhum criado'
                                            }
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {materials.map((material) => (
                                            <SelectItem
                                                key={material.id}
                                                value={String(material.id)}
                                            >
                                                {material.name} —{' '}
                                                {formatCents(
                                                    material.pricePerKgCents,
                                                )}
                                                /kg
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <p className="text-xs text-muted-foreground">
                                    {hasMaterials
                                        ? 'É a bobine que tem preço: o €/kg vem do filamento escolhido.'
                                        : 'Sem filamentos criados não há preço nenhum para calcular.'}{' '}
                                    <Link
                                        href={materiaisIndex()}
                                        className="underline underline-offset-2"
                                    >
                                        Gerir materiais
                                    </Link>
                                </p>
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor="weight_grams">
                                    {isBatch
                                        ? 'Peso da mesa (g)'
                                        : 'Peso da peça (g)'}
                                </Label>
                                <Input
                                    id="weight_grams"
                                    type="number"
                                    min={0}
                                    value={fields.weight_grams || ''}
                                    onChange={(event) =>
                                        patch({
                                            weight_grams: Number(
                                                event.target.value || 0,
                                            ),
                                        })
                                    }
                                />
                            </div>

                            <fieldset className="grid gap-2">
                                {/*
                                 * Horas e minutos separados de propósito:
                                 * "1,30" tanto se lê como uma hora e trinta
                                 * como 1,3 horas, e a diferença são 12 minutos
                                 * de máquina em cada peça.
                                 */}
                                <legend className="mb-2 text-sm font-medium">
                                    {isBatch
                                        ? 'Tempo da mesa'
                                        : 'Tempo de impressão'}
                                </legend>
                                <div className="grid grid-cols-2 gap-3">
                                    <div className="grid gap-2">
                                        <Label
                                            htmlFor="hours"
                                            className="text-xs font-normal text-muted-foreground"
                                        >
                                            Horas
                                        </Label>
                                        <Input
                                            id="hours"
                                            type="number"
                                            min={0}
                                            max={999}
                                            value={fields.hours || ''}
                                            onChange={(event) =>
                                                patch({
                                                    hours: Number(
                                                        event.target.value || 0,
                                                    ),
                                                })
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label
                                            htmlFor="minutes"
                                            className="text-xs font-normal text-muted-foreground"
                                        >
                                            Minutos
                                        </Label>
                                        <Input
                                            id="minutes"
                                            type="number"
                                            min={0}
                                            max={59}
                                            value={fields.minutes || ''}
                                            onChange={(event) =>
                                                patch({
                                                    minutes: Number(
                                                        event.target.value || 0,
                                                    ),
                                                })
                                            }
                                        />
                                    </div>
                                </div>
                            </fieldset>

                            <div className="grid gap-2">
                                <Label>Impressora</Label>
                                <Select
                                    value={
                                        fields.printer_profile_id === null
                                            ? ''
                                            : String(fields.printer_profile_id)
                                    }
                                    onValueChange={(value) =>
                                        patch({
                                            printer_profile_id: Number(value),
                                        })
                                    }
                                    disabled={printers.length === 0}
                                >
                                    <SelectTrigger aria-label="Impressora">
                                        <SelectValue placeholder="Nenhuma configurada" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {printers.map((option) => (
                                            <SelectItem
                                                key={option.id}
                                                value={String(option.id)}
                                            >
                                                {option.name} —{' '}
                                                {formatMicros(
                                                    option.hourlyCostMicros,
                                                )}
                                                /h
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <p className="text-xs text-muted-foreground">
                                    O €/h é derivado da potência, do preço de
                                    compra a amortizar e da manutenção de cada
                                    máquina.{' '}
                                    <Link
                                        href={impressorasIndex()}
                                        className="underline underline-offset-2"
                                    >
                                        Gerir impressoras
                                    </Link>
                                </p>
                            </div>

                            <div className="grid grid-cols-2 gap-3">
                                <div className="grid gap-2">
                                    <Label htmlFor="quantity">Quantidade</Label>
                                    <Input
                                        id="quantity"
                                        type="number"
                                        min={1}
                                        value={fields.quantity}
                                        onChange={(event) =>
                                            patch({
                                                quantity: Math.max(
                                                    1,
                                                    Number(
                                                        event.target.value || 1,
                                                    ),
                                                ),
                                            })
                                        }
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="active_labor_minutes">
                                        Trabalho ativo (min)
                                    </Label>
                                    <Input
                                        id="active_labor_minutes"
                                        type="number"
                                        min={0}
                                        max={600}
                                        placeholder={String(
                                            defaultActiveLaborMinutes,
                                        )}
                                        value={
                                            fields.active_labor_minutes ?? ''
                                        }
                                        onChange={(event) =>
                                            patch({
                                                active_labor_minutes:
                                                    event.target.value === ''
                                                        ? null
                                                        : Number(
                                                              event.target
                                                                  .value,
                                                          ),
                                            })
                                        }
                                    />
                                </div>
                            </div>
                            <p className="-mt-2 text-xs text-muted-foreground">
                                Só o tempo em que estás mesmo a mexer na peça —
                                preparar, tirar da mesa, rebarbar, embalar. As
                                horas em que a máquina trabalha sozinha não
                                contam. Em branco usa os{' '}
                                {defaultActiveLaborMinutes} min das definições.
                            </p>

                            <div className="grid grid-cols-2 gap-3">
                                <div className="grid gap-2">
                                    <Label htmlFor="packaging_cost">
                                        Embalagem (€)
                                    </Label>
                                    <Input
                                        id="packaging_cost"
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        value={fields.packaging_cost}
                                        onChange={(event) =>
                                            patch({
                                                packaging_cost:
                                                    event.target.value,
                                            })
                                        }
                                    />
                                </div>
                                <div className="grid gap-2">
                                    <Label htmlFor="components_cost">
                                        Componentes (€)
                                    </Label>
                                    <Input
                                        id="components_cost"
                                        type="number"
                                        step="0.01"
                                        min={0}
                                        value={fields.components_cost}
                                        onChange={(event) =>
                                            patch({
                                                components_cost:
                                                    event.target.value,
                                            })
                                        }
                                    />
                                </div>
                            </div>
                            <p className="-mt-2 text-xs text-muted-foreground">
                                Saco, caixa e etiqueta de um lado; ímanes,
                                argolas e feltro do outro. Ambos pagam o risco
                                de falhas — quando uma impressão falha, o que já
                                lá estava perde-se com ela.
                            </p>

                            <div className="grid gap-3 border-t border-border/60 pt-4">
                                {/*
                                 * Desligado por omissão: uma peça de catálogo
                                 * não é um orçamento. Com ele ligado, o lucro
                                 * mínimo por trabalho e o mínimo de mão de obra
                                 * podiam multiplicar o preço de uma peça
                                 * pequena — e era isso que acontecia sempre.
                                 */}
                                <div className="flex items-start gap-3">
                                    <Checkbox
                                        id="quote"
                                        className="mt-0.5"
                                        checked={fields.quote}
                                        onCheckedChange={(checked) =>
                                            patch({ quote: checked === true })
                                        }
                                    />
                                    <div className="grid gap-1">
                                        <Label htmlFor="quote">
                                            Trabalho por encomenda (orçamento)
                                        </Label>
                                        <p className="text-xs text-muted-foreground">
                                            {fields.quote
                                                ? 'Entram o lucro mínimo por trabalho, o mínimo de mão de obra, as placas, as trocas de cor e o design.'
                                                : 'Desligado é uma peça de catálogo: a mesma conta das variantes, sem lucro mínimo por trabalho.'}
                                        </p>
                                    </div>
                                </div>

                                {fields.quote && (
                                    <>
                                        <div className="grid grid-cols-3 gap-3">
                                            <NumberField
                                                id="plates"
                                                label="Placas"
                                                min={1}
                                                value={fields.plates}
                                                onChange={(value) =>
                                                    patch({
                                                        plates: Math.max(
                                                            1,
                                                            value || 1,
                                                        ),
                                                    })
                                                }
                                            />
                                            <NumberField
                                                id="manual_color_changes"
                                                label="Trocas de cor"
                                                min={0}
                                                value={
                                                    fields.manual_color_changes
                                                }
                                                onChange={(value) =>
                                                    patch({
                                                        manual_color_changes:
                                                            value,
                                                    })
                                                }
                                            />
                                            <NumberField
                                                id="design_minutes"
                                                label="Design (min)"
                                                min={0}
                                                value={fields.design_minutes}
                                                onChange={(value) =>
                                                    patch({
                                                        design_minutes: value,
                                                    })
                                                }
                                            />
                                        </div>
                                        <p className="text-xs text-muted-foreground">
                                            Cada placa a mais e cada troca
                                            manual de cor somam minutos de
                                            trabalho, por cima do mínimo de um
                                            orçamento. O design cobra-se uma vez
                                            e só no Premium.
                                        </p>
                                    </>
                                )}
                            </div>

                            <div className="grid gap-3 border-t border-border/60 pt-4">
                                <div className="grid grid-cols-2 gap-3">
                                    <div className="grid gap-2">
                                        <Label htmlFor="price">
                                            Avaliar um preço (€)
                                        </Label>
                                        <Input
                                            id="price"
                                            type="number"
                                            step="0.01"
                                            min={0}
                                            placeholder="opcional"
                                            value={fields.price}
                                            onChange={(event) =>
                                                patch({
                                                    price: event.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                    <div className="grid gap-2">
                                        <Label htmlFor="reference_filament_cost">
                                            Filamento no slicer (€)
                                        </Label>
                                        <Input
                                            id="reference_filament_cost"
                                            type="number"
                                            step="0.01"
                                            min={0}
                                            placeholder="opcional"
                                            value={
                                                fields.reference_filament_cost
                                            }
                                            onChange={(event) =>
                                                patch({
                                                    reference_filament_cost:
                                                        event.target.value,
                                                })
                                            }
                                        />
                                    </div>
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    O preço a avaliar (com IVA) mostra o lucro,
                                    a margem e o lucro por hora que deixa, e
                                    onde cai face aos três níveis — não muda
                                    nenhum. O filamento do slicer (com IVA, como
                                    o Bambu Studio o mostra) serve só para
                                    comparar.
                                </p>
                            </div>

                            <div className="grid gap-2 border-t border-border/60 pt-4">
                                <Label htmlFor="market_price">
                                    Preço de mercado (com IVA)
                                </Label>
                                <Input
                                    id="market_price"
                                    type="number"
                                    step="0.01"
                                    min={0}
                                    placeholder="opcional"
                                    value={fields.market_price}
                                    onChange={(event) =>
                                        patch({
                                            market_price: event.target.value,
                                        })
                                    }
                                />
                                <p className="text-xs text-muted-foreground">
                                    O que uma peça destas custa lá fora. Quando
                                    paga mais do que o custo pede, sobe o
                                    Recomendado e o Premium (+15%); o Mínimo
                                    nunca. Se o Mínimo ficar acima dele, a peça
                                    não é viável com este tempo.
                                </p>
                            </div>
                        </div>
                    </Panel>

                    <div className="flex flex-col gap-4">
                        <PricingBreakdown
                            result={result}
                            printTimeMinutes={
                                fields.hours * 60 + fields.minutes
                            }
                            hourlyCostMicros={hourlyCostMicros}
                            printerName={printer?.name ?? null}
                            usingFallbackRate={usingFallbackRate}
                            emptyHint="Escolhe o filamento e preenche o peso e o tempo de impressão para ver o preço."
                            afterTiers={
                                result !== null &&
                                evaluation !== null && (
                                    <>
                                        <PriceEvaluationCard
                                            evaluation={evaluation}
                                            hasVat={result.vatRateBp > 0}
                                            showJob={result.quantity > 1}
                                        />
                                        <p className="text-sm text-muted-foreground">
                                            {maxPrintMinutes === null
                                                ? 'Nem sem tempo de impressão nenhum o Mínimo cabe neste preço.'
                                                : `Tempo máximo de impressão para este preço: ${formatHoursMinutes(maxPrintMinutes)}${isBatch ? ' (da mesa toda)' : ''}`}
                                        </p>
                                    </>
                                )
                            }
                        />

                        {/*
                         * `role="status"` porque os números mudam sozinhos
                         * depois de se parar de escrever: sem isto, quem não vê
                         * o ecrã não fica a saber que houve resultado novo.
                         */}
                        <p role="status" className="sr-only">
                            {result === null
                                ? 'Sem cálculo: falta o filamento, o peso ou o tempo.'
                                : `Custo ${formatCents(result.productionCostCents)}. Mínimo ${formatCents(result.tiers.minimum.priceCents)}, recomendado ${formatCents(result.tiers.recommended.priceCents)}, premium ${formatCents(result.tiers.premium.priceCents)}. Revenda ${formatCents(result.wholesalePriceCents)}.${evaluation === null ? '' : ` O teu preço deixa ${formatCents(evaluation.profitCents)} de lucro, ${formatCents(evaluation.profitPerPrintHourCents)} por hora de impressora.`}`}
                        </p>
                    </div>
                </div>
            </div>
        </>
    );
}

/** Um campo inteiro: vazio lê-se como zero, e quem chama aplica o mínimo. */
function NumberField({
    id,
    label,
    min,
    value,
    onChange,
}: {
    id: string;
    label: string;
    min: number;
    value: number;
    onChange: (value: number) => void;
}) {
    return (
        <div className="grid gap-2">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                type="number"
                min={min}
                step={1}
                value={value}
                onChange={(event) => onChange(Number(event.target.value || 0))}
            />
        </div>
    );
}

CalculadoraIndex.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Calculadora', href: calculadora() },
    ],
};
