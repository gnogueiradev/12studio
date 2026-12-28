import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { ColorSwatchGrid } from '@/components/admin/color-swatch-grid';
import { PricingBreakdown } from '@/components/admin/pricing-breakdown';
import { VariantProfit } from '@/components/admin/variant-profit';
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
import {
    centsToInput,
    formatCents,
    formatMicros,
    inputToCents,
} from '@/lib/money';
import type {
    ColorOption,
    MaterialOption,
    VariantFormData,
} from '@/types/catalog';
import type {
    PricingBreakdown as Breakdown,
    PrinterProfileOption,
} from '@/types/pricing';

/** O que o PricingPreview do servidor devolve para esta variante. */
export type VariantPricingPreview = {
    result: Breakdown | null;
    /** O €/h já derivado da máquina: energia + amortização + manutenção. */
    hourlyCostMicros: number;
    usingFallbackRate: boolean;
    printerProfileId: number | null;
};

type Props = {
    data: VariantFormData;
    setData: <K extends keyof VariantFormData>(
        key: K,
        value: VariantFormData[K],
    ) => void;
    errors: Partial<Record<keyof VariantFormData, string>>;
    processing: boolean;
    onSubmit: (event: React.FormEvent) => void;
    submitLabel: string;
    colors: ColorOption[];
    materials: MaterialOption[];
    printers: PrinterProfileOption[];
    /** Calculada no servidor e recarregada em `only: ['pricing']`. */
    pricing: VariantPricingPreview;
    /** O que acontece se o campo do trabalho ativo ficar em branco. */
    defaultActiveLaborMinutes: number;
    /**
     * Os preços GRAVADOS da variante, em cêntimos; zero = ainda não tem. São o
     * chão do "Aplicar preços".
     */
    savedPrices: { normalCents: number; wholesaleCents: number };
    /** Unidades presas a pagamentos pendentes — só existem a partir da Fase 3. */
    reservedStock?: number;
};

const NO_MATERIAL = 'none';

/** O valor do seletor que quer dizer "usa a que estiver predefinida". */
const DEFAULT_PRINTER = 'default';

/** Espera antes de pedir um preço novo ao servidor. */
const DEBOUNCE_MS = 300;

export default function VariantForm({
    data,
    setData,
    errors,
    processing,
    onSubmit,
    submitLabel,
    colors,
    materials,
    printers,
    pricing,
    defaultActiveLaborMinutes,
    savedPrices,
    reservedStock = 0,
}: Props) {
    const printMinutes = data.printing_time_minutes ?? 0;

    const setPrintTime = (hours: number, minutes: number) =>
        setData('printing_time_minutes', hours * 60 + minutes);

    const defaultPrinter = printers.find((printer) => printer.isDefault);
    const chosenPrinter =
        printers.find((printer) => printer.id === data.printer_profile_id) ??
        defaultPrinter;

    /*
     * O filtro cruzado entre os dois eixos.
     *
     * Uma cor sem filamentos declarados não bloqueia nada, nem é bloqueada:
     * enquanto o catálogo estiver por preencher — e começa todo vazio — ninguém
     * pode ficar sem conseguir editar as variantes que já tem. É a mesma regra
     * do StoreVariantRequest::pairExists, e por isso o formulário nunca esbate
     * uma escolha que o servidor aceitaria.
     */
    const chosenColor = colors.find((color) => color.id === data.color_id);

    const chosenMaterialId = data.material_id;

    const impossibleColorIds =
        chosenMaterialId === null
            ? []
            : colors
                  .filter(
                      (color) =>
                          color.materialIds.length > 0 &&
                          !color.materialIds.includes(chosenMaterialId),
                  )
                  .map((color) => color.id);

    const impossibleMaterialIds =
        chosenColor === undefined || chosenColor.materialIds.length === 0
            ? []
            : materials
                  .filter(
                      (material) =>
                          !chosenColor.materialIds.includes(material.id),
                  )
                  .map((material) => material.id);

    const colorReason = (colorId: number) => {
        const color = colors.find((current) => current.id === colorId);

        if (color === undefined) {
            return '';
        }

        const names = color.materialIds
            .map((id) => materials.find((material) => material.id === id)?.name)
            .filter((name): name is string => name !== undefined);

        return names.length === 0
            ? `Não tens ${color.name} neste filamento.`
            : `Só tens ${color.name} em ${names.join(', ')}.`;
    };

    /*
     * O preço vem do SERVIDOR — o formulário não espelha a fórmula. É o mesmo
     * motor que calcula esta pré-visualização e o preço que fica gravado, por
     * isso não há duas versões a divergir.
     *
     * `only: ['pricing']` recarrega só esta prop: o resto da página (a listagem
     * de produtos por trás, o produto que o modal está a editar, e o que o
     * admin já escreveu nos outros campos) fica intacto.
     */
    const debounced = useRef(false);

    useEffect(() => {
        const request = () =>
            router.reload({
                only: ['pricing'],
                data: {
                    weight_grams: data.filament_weight_grams ?? 0,
                    hours: Math.floor(printMinutes / 60),
                    minutes: printMinutes % 60,
                    // O MATERIAL e não a cor: é a bobine que tem preço/kg.
                    // Deixar a cor aqui era disparar um recálculo idêntico a
                    // cada troca de tom.
                    material_id: data.material_id,
                    printer_profile_id: data.printer_profile_id,
                    packaging_cost: data.packaging_cost,
                    components_cost: data.components_cost,
                    active_labor_minutes: data.active_labor_minutes,
                },
            });

        /*
         * A PRIMEIRA vez não espera. A ficha vive dentro do modal do produto, e
         * a página que a serve não sabe qual das variantes vai ser aberta — o
         * `pricing` que veio com ela está vazio. Esperar aqui era abrir uma
         * variante já preenchida com o painel de custo em branco.
         *
         * Numa variante nova não há sequer pedido: sem peso e sem tempo o
         * servidor devolveria o mesmo "sem resultado" que já está na página.
         */
        if (!debounced.current) {
            debounced.current = true;

            if (printMinutes > 0 && (data.filament_weight_grams ?? 0) > 0) {
                request();
            }

            return;
        }

        const timer = setTimeout(request, DEBOUNCE_MS);

        return () => clearTimeout(timer);
    }, [
        data.filament_weight_grams,
        data.material_id,
        data.printer_profile_id,
        data.packaging_cost,
        data.components_cost,
        data.active_labor_minutes,
        printMinutes,
    ]);

    /*
     * A regra da casa, a mesma do VariantProductionService::guardedPrices: um
     * preço já definido nunca desce, e cada um decide-se por si.
     *
     * Compara-se com o preço GRAVADO e não com o do campo: um peso enganado
     * enchia o campo, e depois de corrigido o botão já não o deixava descer.
     */
    const suggestedNormalCents = pricing.result?.retailPriceCents ?? 0;
    const suggestedWholesaleCents = pricing.result?.wholesalePriceCents ?? 0;

    const keptPrices = [
        savedPrices.normalCents > suggestedNormalCents &&
            `o preço normal em ${formatCents(savedPrices.normalCents)} (sugerido ${formatCents(suggestedNormalCents)})`,
        savedPrices.wholesaleCents > suggestedWholesaleCents &&
            `a revenda em ${formatCents(savedPrices.wholesaleCents)} (sugerida ${formatCents(suggestedWholesaleCents)})`,
    ].filter((text): text is string => text !== false);

    /**
     * Escreve os preços sugeridos nos campos, sem gravar nada. O admin continua
     * a rever antes de submeter — e pode escrever à mão um preço mais baixo.
     */
    const applySuggestedPrices = () => {
        if (!pricing.result) {
            return;
        }

        setData(
            'normal_price',
            centsToInput(
                Math.max(savedPrices.normalCents, suggestedNormalCents),
            ),
        );
        setData(
            'wholesale_price',
            centsToInput(
                Math.max(savedPrices.wholesaleCents, suggestedWholesaleCents),
            ),
        );
    };

    const normalCents = inputToCents(data.normal_price);
    const saleCents =
        data.sale_price === '' ? null : inputToCents(data.sale_price);
    const discount =
        saleCents !== null && normalCents > 0 && saleCents < normalCents
            ? Math.round(((normalCents - saleCents) / normalCents) * 100)
            : null;

    /*
     * O `pricing` pode ainda trazer o custo de antes de alguém apagar a
     * gramagem ou o tempo — o pedido novo vem com atraso. Sem os dois não se
     * mostra lucro nenhum.
     */
    const hasCostInputs =
        printMinutes > 0 && (data.filament_weight_grams ?? 0) > 0;

    const hasColors = colors.length > 0;
    const hasMaterials = materials.length > 0;

    // Largura cheia: o único sítio onde este formulário aparece é o modal do
    // produto, e é ele que já dá a medida.
    return (
        <form onSubmit={onSubmit} className="flex flex-col gap-6">
            <div className="grid grid-cols-2 gap-4">
                <div className="grid gap-2">
                    <Label htmlFor="sku">SKU</Label>
                    <Input
                        id="sku"
                        value={data.sku}
                        onChange={(event) => setData('sku', event.target.value)}
                        required
                        autoFocus
                        maxLength={60}
                    />
                    <InputError message={errors.sku} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="size_label">Tamanho / designação</Label>
                    <Input
                        id="size_label"
                        value={data.size_label}
                        onChange={(event) =>
                            setData('size_label', event.target.value)
                        }
                        maxLength={60}
                        placeholder="20 cm"
                    />
                    <InputError message={errors.size_label} />
                </div>
            </div>

            {/*
             * Cor e material lado a lado, e um filtra o outro: escolher Silk
             * esbate as cores que não existem em Silk, escolher rosa esbate os
             * filamentos em que não há rosa. Como os dois são de escolha única,
             * o bloqueio é exacto — ao contrário da matriz do produto, onde se
             * escolhem eixos e só se bloqueia o que é impossível em todos.
             *
             * Só o material influencia o preço — a cor é o tom.
             */}
            <div className="grid gap-4">
                <div className="grid gap-2">
                    <Label>Cor</Label>
                    {/*
                     * Amostras e não um seletor fechado: uma cor reconhece-se
                     * pelo tom antes de se ler o nome, e escolher entre dois
                     * verdes obrigava a abrir a lista e comparar duas bolinhas.
                     */}
                    <ColorSwatchGrid
                        colors={colors}
                        value={data.color_id}
                        onChange={(id) => setData('color_id', id)}
                        emptyLabel="Sem cor"
                        disabledIds={impossibleColorIds}
                        disabledReason={colorReason}
                    />
                    {!hasColors && (
                        <p className="text-xs text-muted-foreground">
                            Ainda não há cores. Cria-as em Cores para as poderes
                            escolher aqui.
                        </p>
                    )}
                    <InputError message={errors.color_id} />
                </div>

                <div className="grid gap-2 sm:max-w-sm">
                    <Label>Material</Label>
                    <Select
                        value={
                            data.material_id === null
                                ? NO_MATERIAL
                                : String(data.material_id)
                        }
                        onValueChange={(value) =>
                            setData(
                                'material_id',
                                value === NO_MATERIAL ? null : Number(value),
                            )
                        }
                        disabled={!hasMaterials}
                    >
                        <SelectTrigger>
                            <SelectValue placeholder="Sem material" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NO_MATERIAL}>
                                Sem material
                            </SelectItem>
                            {materials.map((material) => {
                                const blocked = impossibleMaterialIds.includes(
                                    material.id,
                                );

                                return (
                                    <SelectItem
                                        key={material.id}
                                        value={String(material.id)}
                                        disabled={blocked}
                                    >
                                        <span className="flex items-center gap-2">
                                            {material.name}
                                            {blocked ? (
                                                <span className="text-muted-foreground">
                                                    não tens esta cor
                                                </span>
                                            ) : (
                                                <span className="text-muted-foreground tabular-nums">
                                                    {formatCents(
                                                        material.pricePerKgCents,
                                                    )}
                                                    /kg
                                                </span>
                                            )}
                                        </span>
                                    </SelectItem>
                                );
                            })}
                        </SelectContent>
                    </Select>
                    {!hasMaterials && (
                        <p className="text-xs text-muted-foreground">
                            Ainda não há materiais. Cria-os em Materiais.
                        </p>
                    )}
                    <InputError message={errors.material_id} />
                </div>
            </div>

            <div className="grid grid-cols-2 gap-4">
                <div className="grid gap-2">
                    <Label htmlFor="normal_price">
                        Preço normal (€, IVA incluído)
                    </Label>
                    <Input
                        id="normal_price"
                        type="number"
                        step="0.01"
                        min={0}
                        value={data.normal_price}
                        onChange={(event) =>
                            setData('normal_price', event.target.value)
                        }
                        required
                    />
                    <InputError message={errors.normal_price} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="sale_price">Preço promocional (€)</Label>
                    <Input
                        id="sale_price"
                        type="number"
                        step="0.01"
                        min={0}
                        value={data.sale_price}
                        onChange={(event) =>
                            setData('sale_price', event.target.value)
                        }
                        placeholder="Opcional"
                    />
                    <InputError message={errors.sale_price} />
                </div>
            </div>

            {discount !== null && (
                <p className="-mt-2 text-sm text-muted-foreground">
                    A montra mostra{' '}
                    <strong className="text-foreground">
                        {formatCents(saleCents ?? 0)}
                    </strong>{' '}
                    com <s>{formatCents(normalCents)}</s> riscado — menos{' '}
                    {discount}%.
                </p>
            )}

            <div className="grid grid-cols-2 gap-4 border-t border-border/60 pt-6">
                <div className="grid gap-2">
                    <Label htmlFor="wholesale_price">
                        Preço de revenda (€, IVA incluído)
                    </Label>
                    <Input
                        id="wholesale_price"
                        type="number"
                        step="0.01"
                        min={0}
                        value={data.wholesale_price}
                        onChange={(event) =>
                            setData('wholesale_price', event.target.value)
                        }
                        placeholder="Opcional"
                    />
                    <p className="text-xs text-muted-foreground">
                        Só no backoffice. Aplicas com um clique numa encomenda
                        manual; a montra nunca o mostra.
                    </p>
                    <InputError message={errors.wholesale_price} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="filament_weight_grams">Gramagem (g)</Label>
                    <Input
                        id="filament_weight_grams"
                        type="number"
                        min={0}
                        value={data.filament_weight_grams ?? ''}
                        onChange={(event) =>
                            setData(
                                'filament_weight_grams',
                                event.target.value === ''
                                    ? null
                                    : Number(event.target.value),
                            )
                        }
                        placeholder="Opcional"
                    />
                    <p className="text-xs text-muted-foreground">
                        Filamento gasto nesta variante. Alimenta o cálculo de
                        custo.
                    </p>
                    <InputError message={errors.filament_weight_grams} />
                </div>
            </div>

            <VariantProfit
                productionCostCents={
                    hasCostInputs && pricing.result
                        ? pricing.result.productionCostCents
                        : null
                }
                vatRateBp={pricing.result?.vatRateBp ?? 0}
                normalCents={normalCents}
                saleCents={saleCents}
                wholesaleCents={
                    data.wholesale_price === ''
                        ? null
                        : inputToCents(data.wholesale_price)
                }
            />

            <div className="flex flex-col gap-4 border-t border-border/60 pt-6">
                <div>
                    <h2 className="text-sm font-semibold">Custo de produção</h2>
                    <p className="mt-1 text-sm text-muted-foreground">
                        Duas peças com o mesmo plástico podem demorar 30 minutos
                        ou 4 horas — e não custam o mesmo. É o tempo que decide.
                    </p>
                </div>

                <div className="grid grid-cols-2 gap-4">
                    <fieldset className="grid gap-2">
                        {/*
                         * Horas e minutos separados: "1,30" tanto se lê como uma
                         * hora e trinta como 1,3 horas, e a diferença são 12
                         * minutos de máquina em cada peça. A BD guarda o total
                         * em minutos.
                         */}
                        <legend className="mb-2 text-sm font-medium">
                            Tempo de impressão
                        </legend>
                        <div className="grid grid-cols-2 gap-3">
                            <div className="grid gap-2">
                                <Label
                                    htmlFor="print_hours"
                                    className="text-xs font-normal text-muted-foreground"
                                >
                                    Horas
                                </Label>
                                <Input
                                    id="print_hours"
                                    type="number"
                                    min={0}
                                    max={999}
                                    value={Math.floor(printMinutes / 60) || ''}
                                    onChange={(event) =>
                                        setPrintTime(
                                            Number(event.target.value || 0),
                                            printMinutes % 60,
                                        )
                                    }
                                    placeholder="0"
                                />
                            </div>
                            <div className="grid gap-2">
                                <Label
                                    htmlFor="print_minutes"
                                    className="text-xs font-normal text-muted-foreground"
                                >
                                    Minutos
                                </Label>
                                <Input
                                    id="print_minutes"
                                    type="number"
                                    min={0}
                                    max={59}
                                    value={printMinutes % 60 || ''}
                                    onChange={(event) =>
                                        setPrintTime(
                                            Math.floor(printMinutes / 60),
                                            Number(event.target.value || 0),
                                        )
                                    }
                                    placeholder="0"
                                />
                            </div>
                        </div>
                        <InputError message={errors.printing_time_minutes} />
                    </fieldset>

                    <div className="grid gap-2">
                        <Label htmlFor="pieces_per_plate">
                            Peças por prato
                        </Label>
                        <Input
                            id="pieces_per_plate"
                            type="number"
                            min={1}
                            max={500}
                            value={data.pieces_per_plate ?? ''}
                            onChange={(event) =>
                                setData(
                                    'pieces_per_plate',
                                    event.target.value === ''
                                        ? null
                                        : Number(event.target.value),
                                )
                            }
                            placeholder="Opcional"
                        />
                        <p className="text-xs text-muted-foreground">
                            Quantas cabem num prato da impressora. Faz o prazo
                            da montra crescer com a quantidade.
                        </p>
                        <InputError message={errors.pieces_per_plate} />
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
                            value={data.active_labor_minutes ?? ''}
                            onChange={(event) =>
                                setData(
                                    'active_labor_minutes',
                                    event.target.value === ''
                                        ? null
                                        : Number(event.target.value),
                                )
                            }
                            placeholder={`até ${defaultActiveLaborMinutes}`}
                        />
                        <p className="text-xs text-muted-foreground">
                            Só o tempo em que estás mesmo a mexer nesta peça. Em
                            branco segue o peso: menos nas pequenas, até aos{' '}
                            {defaultActiveLaborMinutes} min das definições.
                        </p>
                        <InputError message={errors.active_labor_minutes} />
                    </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2">
                        <Label htmlFor="packaging_cost">Embalagem (€)</Label>
                        <Input
                            id="packaging_cost"
                            type="number"
                            step="0.01"
                            min={0}
                            value={data.packaging_cost}
                            onChange={(event) =>
                                setData('packaging_cost', event.target.value)
                            }
                            placeholder="0.00"
                        />
                        <p className="text-xs text-muted-foreground">
                            Saco, caixa, cartão, etiqueta, fita.
                        </p>
                        <InputError message={errors.packaging_cost} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="components_cost">Componentes (€)</Label>
                        <Input
                            id="components_cost"
                            type="number"
                            step="0.01"
                            min={0}
                            value={data.components_cost}
                            onChange={(event) =>
                                setData('components_cost', event.target.value)
                            }
                            placeholder="0.00"
                        />
                        <p className="text-xs text-muted-foreground">
                            Ímanes, argolas, correntes, parafusos, feltro.
                        </p>
                        <InputError message={errors.components_cost} />
                    </div>
                </div>

                <div className="grid gap-2">
                    <Label>Impressora</Label>
                    <Select
                        value={
                            data.printer_profile_id === null
                                ? DEFAULT_PRINTER
                                : String(data.printer_profile_id)
                        }
                        onValueChange={(value) =>
                            setData(
                                'printer_profile_id',
                                value === DEFAULT_PRINTER
                                    ? null
                                    : Number(value),
                            )
                        }
                        disabled={printers.length === 0}
                    >
                        <SelectTrigger aria-label="Impressora">
                            <SelectValue placeholder="Predefinida" />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={DEFAULT_PRINTER}>
                                {defaultPrinter
                                    ? `Predefinida (${defaultPrinter.name})`
                                    : 'Predefinida'}
                            </SelectItem>
                            {printers.map((printer) => (
                                <SelectItem
                                    key={printer.id}
                                    value={String(printer.id)}
                                >
                                    {printer.name} —{' '}
                                    {formatMicros(printer.hourlyCostMicros)}/h
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <InputError message={errors.printer_profile_id} />
                </div>

                <PricingBreakdown
                    result={pricing.result}
                    printTimeMinutes={printMinutes}
                    hourlyCostMicros={pricing.hourlyCostMicros}
                    printerName={chosenPrinter?.name ?? null}
                    usingFallbackRate={pricing.usingFallbackRate}
                    emptyHint="Preenche a gramagem e o tempo de impressão para veres o custo e o preço sugerido."
                    action={
                        pricing.result && (
                            <div className="flex flex-wrap items-center gap-3">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={applySuggestedPrices}
                                >
                                    Aplicar preços
                                </Button>
                                <p className="text-xs text-muted-foreground">
                                    Preenche revenda e preço normal com os
                                    valores sugeridos. Ainda podes mexer antes
                                    de gravar.
                                    {keptPrices.length > 0 &&
                                        ` Um preço já gravado nunca desce: fica ${keptPrices.join(' e ')}.`}
                                </p>
                            </div>
                        )
                    }
                />
            </div>

            <div className="grid grid-cols-2 gap-4 border-t border-border/60 pt-6">
                <div className="grid gap-2">
                    <Label htmlFor="stock">Stock</Label>
                    <Input
                        id="stock"
                        type="number"
                        min={0}
                        value={data.stock}
                        onChange={(event) =>
                            setData('stock', Number(event.target.value))
                        }
                        required
                    />
                    <p className="text-xs text-muted-foreground">
                        Alterar aqui grava um movimento de stock com o teu nome.
                        {reservedStock > 0 &&
                            ` ${reservedStock} unidade(s) reservadas por pagamentos pendentes.`}
                    </p>
                    <InputError message={errors.stock} />
                </div>

                <div className="grid gap-2">
                    <Label htmlFor="low_stock_threshold">
                        Alerta de stock baixo
                    </Label>
                    <Input
                        id="low_stock_threshold"
                        type="number"
                        min={0}
                        value={data.low_stock_threshold}
                        onChange={(event) =>
                            setData(
                                'low_stock_threshold',
                                Number(event.target.value),
                            )
                        }
                        required
                    />
                    <InputError message={errors.low_stock_threshold} />
                </div>
            </div>

            <div className="flex flex-col gap-3">
                <Label className="flex items-center gap-2 font-normal">
                    <Checkbox
                        checked={data.is_default}
                        onCheckedChange={(checked) =>
                            setData('is_default', checked === true)
                        }
                    />
                    Variante principal (preço mostrado na montra)
                </Label>

                <Label className="flex items-center gap-2 font-normal">
                    <Checkbox
                        checked={data.active}
                        onCheckedChange={(checked) =>
                            setData('active', checked === true)
                        }
                    />
                    Ativa
                </Label>
            </div>

            <div>
                <Button
                    type="submit"
                    className="rounded-full"
                    disabled={processing}
                >
                    {processing && <Spinner />}
                    {submitLabel}
                </Button>
            </div>
        </form>
    );
}
