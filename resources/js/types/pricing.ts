import type { Option } from '@/lib/options';

/**
 * A calculadora de custos, revenda e preço final.
 *
 * O preço deixou de sair da gramagem: duas peças de 32 g podem demorar 30
 * minutos ou 4 horas, o material custa o mesmo e a produção não. E deixou de
 * sair de um custo/hora agregado: a energia, a amortização da máquina e a
 * manutenção são parcelas separadas, porque são decisões separadas.
 *
 * Tudo o que está aqui é calculado no servidor — nunca no browser. Ver
 * `app/Services/PricingCalculator.php`.
 */

export const PRICING_MODES = {
    perUnit: 'per_unit',
    batch: 'batch',
} as const;

export type PricingMode = (typeof PRICING_MODES)[keyof typeof PRICING_MODES];

/** Os campos do formulário, tal como viajam no URL. */
export type PricingFormFields = {
    mode: PricingMode;
    weight_grams: number;
    /**
     * Horas e minutos separados, e não um decimal: "1,30" tanto se lê como uma
     * hora e trinta como 1,3 horas, e a diferença são 12 minutos de máquina
     * em cada peça.
     */
    hours: number;
    minutes: number;
    /** Saco, caixa, etiqueta: mais ou menos igual para tudo o que sai da loja. */
    packaging_cost: string;
    /** Ímanes, argolas, feltro, parafusos: específicos desta peça. */
    components_cost: string;
    /**
     * Minutos em que há mesmo alguém a mexer na peça. Null é "usa a definição
     * global" — diferente de zero, que é "esta peça não leva trabalho nenhum".
     */
    active_labor_minutes: number | null;
    quantity: number;
    /**
     * O filamento, e a única fonte do €/kg — a bobine é quem tem preço. Só pode
     * ser um dos materiais criados na loja: não há preço escrito à mão.
     *
     * Null é "ainda não escolhido", e nesse estado não há preço nenhum.
     */
    material_id: number | null;
    printer_profile_id: number | null;
    /**
     * Trabalho por encomenda (orçamento). Desligado é uma peça de catálogo: a
     * mesma conta das variantes. Só ligado entram o lucro mínimo por trabalho,
     * o mínimo de mão de obra, as placas, as trocas de cor e o design.
     */
    quote: boolean;
    /** Um preço com IVA a avaliar. Vazio = não avaliar. Não muda os níveis. */
    price: string;
    /** Placas de impressão: da peça, ou da mesa em lote. */
    plates: number;
    /** Trocas manuais de filamento, no mesmo âmbito das placas. */
    manual_color_changes: number;
    /** Minutos de design do trabalho todo — só no preço Premium. */
    design_minutes: number;
    /** O filamento que o slicer mostra (€ com IVA). Vazio = não comparar. */
    reference_filament_cost: string;
    /**
     * O que o mercado paga por uma peça destas (€ com IVA). Sobe o Recomendado
     * e o Premium, nunca o Mínimo. Vazio = sem referência.
     */
    market_price: string;
};

export const PRICE_TIER_NAMES = ['minimum', 'recommended', 'premium'] as const;

export type PriceTierName = (typeof PRICE_TIER_NAMES)[number];

export const PRICE_TIER_LABELS: Record<PriceTierName, string> = {
    minimum: 'Mínimo',
    recommended: 'Recomendado',
    premium: 'Premium',
};

/** A regra que decidiu o preço de um nível. */
export type PriceTierRule = 'margin' | 'per_hour' | 'min_job' | 'market';

/** "Decidido …": porque é que o preço é este. */
export const PRICE_TIER_RULE_LABELS: Record<PriceTierRule, string> = {
    margin: 'pela margem',
    per_hour: 'pelas horas de impressora',
    min_job: 'pelo lucro mínimo do trabalho',
    market: 'pelo preço de mercado',
};

/** Um dos três preços sugeridos, por unidade. */
export type PriceTier = {
    /** Com IVA, terminado em ,49 / ,99. */
    priceCents: number;
    priceExVatCents: number;
    vatCents: number;
    /** O custo deste nível: produção, mais o design no Premium. Sem IVA. */
    costCents: number;
    designCostCents: number;
    /** Sem IVA, por unidade e do trabalho todo. */
    profitCents: number;
    jobProfitCents: number;
    marginBp: number;
    /** Lucro por hora de impressora. */
    profitPerPrintHourCents: number;
    /** O lucro mais o meu trabalho e o design, por hora de impressora. */
    earningsPerPrintHourCents: number;
    rule: PriceTierRule;
    /** Subiu para não empatar com o nível de baixo. */
    raisedForOrder: boolean;
};

/**
 * O resultado de um cálculo.
 *
 * Vem em micro-euros E em cêntimos de propósito. Os micros são a precisão real
 * (0,06177 € de eletricidade não cabe num cêntimo) e alimentam o painel do
 * cálculo detalhado; os cêntimos são o que se mostra em grande e o que o botão
 * "Aplicar preços" escreve nos campos da variante.
 *
 * O IVA divide os campos em dois grupos: os PREÇOS (revenda, cliente) trazem-no
 * incluído, que é como se gravam na variante; os CUSTOS e os LUCROS são sem
 * ele. Os `*ExVat*` são a ponte entre os dois.
 */
export type PricingBreakdown = {
    mode: PricingMode;
    quantity: number;
    /** Minutos de trabalho humano do trabalho todo (em lote: montagem + peças). */
    laborMinutes: number;
    /** Os mesmos minutos, parcela a parcela. Fora dos orçamentos só a base conta. */
    laborBreakdownMinutes: {
        base: number;
        quote_minimum: number;
        plates: number;
        color_changes: number;
    };
    /** Orçamento (calculadora livre) ou peça de catálogo. */
    quote: boolean;
    designMinutes: number;
    plates: number;
    manualColorChanges: number;
    /** Os três preços sugeridos. O Recomendado é o retailPriceCents. */
    tiers: Record<PriceTierName, PriceTier>;
    wholesaleRule: 'share' | 'floor' | 'minimum_price' | 'margin';
    /** A referência de mercado que entrou na conta, com IVA. Null = não havia. */
    marketPriceCents: number | null;
    /** O mercado paga menos do que o Mínimo: com este tempo não é viável. */
    marketBelowMinimum: boolean;
    /** O mesmo aviso, já escrito pelo servidor (as mesmas palavras do MCP). */
    marketWarning: { code: 'market_below_minimum'; message: string } | null;
    /** O preço ao cliente da regra da margem sozinha, aos degraus antigos. */
    marginRetailPriceCents: number;
    filamentReference: {
        referenceCents: number;
        calculatedCents: number;
        diffBp: number | null;
        exceeded: boolean;
    } | null;

    // As sete parcelas do custo, já por unidade.
    filamentCostMicros: number;
    electricityCostMicros: number;
    depreciationCostMicros: number;
    maintenanceCostMicros: number;
    laborCostMicros: number;
    packagingCostMicros: number;
    componentsCostMicros: number;

    /** A soma das sete, antes do risco de falhas. */
    baseProductionCostMicros: number;
    /** O que o risco acrescentou: custo real menos subtotal. */
    failureCostMicros: number;
    productionCostMicros: number;
    /** Os extras de orçamento dentro do custo real, fora da regra da margem. */
    quoteExtrasCostMicros: number;

    rawWholesalePriceMicros: number;
    wholesalePriceMicros: number;
    rawRetailPriceMicros: number;
    retailPriceMicros: number;
    /** Comissões do canal sobre o preço ao cliente. Zero = o bloco não aparece. */
    channelFeeMicros: number;

    /** Pontos base: 500 = 5 %, 4000 = 40 %. */
    failureRateBp: number;
    targetWholesaleMarginBp: number;
    targetResellerMarginBp: number;
    /** O IVA da venda, o do produto: 2300 = 23 %. Zero = não há IVA a mostrar. */
    vatRateBp: number;
    /** O IVA tirado aos custos comprados. Zero = já vinham escritos sem ele. */
    costVatRateBp: number;

    productionCostCents: number;
    wholesalePriceCents: number;
    retailPriceCents: number;
    /** Os dois preços sem IVA: a receita das contas de lucro. */
    wholesalePriceExVatCents: number;
    retailPriceExVatCents: number;
    /** O IVA dentro do preço ao cliente. Soma com o de cima o preço exato. */
    retailVatCents: number;
    channelFeeCents: number;
    wholesaleProfitCents: number;
    directProfitCents: number;
    netDirectProfitCents: number;
    resellerProfitCents: number;

    /** Pontos base: 4741 = 47,41 %. Todas sobre a VENDA, menos o markup. */
    wholesaleMarginBp: number;
    directMarginBp: number;
    netDirectMarginBp: number;
    resellerMarginBp: number;
    resellerMarkupBp: number;

    /** Totais do trabalho = unidade × quantidade, nos dois modos. */
    job: {
        productionCostCents: number;
        wholesalePriceCents: number;
        retailPriceCents: number;
        wholesaleProfitCents: number;
        directProfitCents: number;
        netDirectProfitCents: number;
    };
};

/**
 * O que a página precisa de saber sobre cada impressora para a escolher.
 *
 * O €/h vem já derivado do servidor (energia + amortização + manutenção): a
 * tarifa é global e não tem de viajar até ao browser para lá ser multiplicada.
 */
export type PrinterProfileOption = {
    id: number;
    name: string;
    hourlyCostMicros: number;
    isDefault: boolean;
};

export type PrinterProfileRow = {
    id: number;
    name: string;
    averagePowerWatts: number;
    purchasePriceCents: number;
    lifetimeHours: number;
    maintenanceMicrosPerHour: number;
    /** O agregado que as quatro colunas produzem. */
    hourlyCostMicros: number;
    notes: string | null;
    isDefault: boolean;
    active: boolean;
    sortOrder: number;
    state: string;
    /** Quantas variantes ficam presas a esta máquina. */
    variantsCount: number;
};

export type PrinterProfileStats = {
    activeCount: number;
    defaultName: string | null;
    defaultHourlyCostMicros: number | null;
    averageHourlyCostMicros: number;
};

/**
 * O que o modal manda ao servidor, a criar e a editar.
 *
 * Sem `is_default` nem `active` de propósito: predefinir e arquivar são um
 * clique na própria linha da listagem, e uma chave que não vai no pedido é uma
 * coluna que o servidor não toca.
 *
 * Quatro campos em vez de um custo/hora: o €/h passou a ser derivado. A
 * potência e a vida útil são inteiros (Wh/h ≡ W, e ninguém estima a vida útil
 * ao minuto); os outros dois viram cêntimos e micros no PrinterProfileService.
 */
export type PrinterProfileFormData = {
    name: string;
    average_power_watts: number;
    purchase_price: string;
    lifetime_hours: number;
    maintenance_rate: string;
    notes: string;
    sort_order: number;
};

/** Estados de uma impressora, para as chips e a pastilha da listagem. */
export const PRINTER_STATES: (Option & { chipLabel: string })[] = [
    { value: 'active', label: 'Ativa', chipLabel: 'Ativas' },
    { value: 'archived', label: 'Arquivada', chipLabel: 'Arquivadas' },
];

/**
 * Os parâmetros da calculadora, em unidades humanas. Tudo escalar: aqui já
 * viveram duas tabelas de faixas (multiplicador por custo, manuseamento por
 * peso) e saíram com a fórmula que as usava.
 *
 * Os números da máquina não estão aqui — vivem em /admin/impressoras, porque
 * duas máquinas não custam o mesmo por hora. O que é global é a tarifa da luz.
 */
export type PricingSettingsForm = {
    electricity_price: string;
    labor_rate: string;
    active_labor_minutes: number;
    setup_labor_minutes: number;
    failure_rate_percent: string;
    wholesale_margin_percent: string;
    reseller_margin_percent: string;
    minimum_wholesale_price: string;
    channel_fixed_fee: string;
    channel_percentage_fee: string;
    /** O IVA que vem dentro dos custos escritos. "0" = já estão sem IVA. */
    cost_vat_percent: string;
    quote_min_labor_minutes: number;
    labor_minutes_per_extra_plate: number;
    labor_minutes_per_color_change: number;
    design_rate: string;
    tier_minimum_profit_per_hour: string;
    tier_recommended_profit_per_hour: string;
    tier_premium_profit_per_hour: string;
    tier_minimum_job_profit: string;
    tier_recommended_job_profit: string;
    tier_premium_job_profit: string;
    wholesale_share_percent: string;
    wholesale_floor_percent: string;
    filament_reference_tolerance_percent: string;
    /** A capacidade com que o prazo das encomendas arruma os pratos: 1 a 24. */
    print_hours_per_day: number;
};

/** Onde cai um preço escolhido face aos três níveis. */
export type PriceEvaluationPosition =
    | 'below_minimum'
    | 'minimum_to_recommended'
    | 'recommended_to_premium'
    | 'above_premium';

export const PRICE_EVALUATION_POSITION_LABELS: Record<
    PriceEvaluationPosition,
    string
> = {
    below_minimum: 'Abaixo do Mínimo',
    minimum_to_recommended: 'Entre o Mínimo e o Recomendado',
    recommended_to_premium: 'Entre o Recomendado e o Premium',
    above_premium: 'Acima do Premium',
};

/**
 * Um preço escolhido à mão, ao lado do cálculo. Só informa: abaixo do Mínimo
 * aparece um aviso, mas nada fica bloqueado. Por unidade; o lucro pode ser
 * negativo.
 */
export type PriceEvaluation = {
    priceCents: number;
    priceExVatCents: number;
    vatCents: number;
    costCents: number;
    profitCents: number;
    jobProfitCents: number;
    marginBp: number;
    profitPerPrintHourCents: number;
    position: PriceEvaluationPosition;
    matchesTier: PriceTierName | null;
    belowMinimum: boolean;
    warnings: { code: string; message: string }[];
};
