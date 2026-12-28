<?php

namespace App\Services;

use App\Support\Micros;
use App\Support\PriceTier;
use App\Support\PriceTiers;
use App\Support\PricingInput;
use App\Support\PricingResult;
use App\Support\Rate;

/**
 * O que custa produzir uma peca, e por quanto se vende.
 *
 * A cadeia e sempre a mesma:
 *
 *   (filamento + eletricidade + depreciacao + manutencao
 *    + embalagem + componentes) / (1 + IVA dos custos)
 *   + mao de obra                                                = SUBTOTAL
 *   subtotal / (1 - taxa de falhas)                              = CUSTO REAL
 *   custo real / (1 - margem de revenda) x (1 + IVA da venda)    = REVENDA
 *   revenda / (1 - margem do revendedor)   -> arredonda p/ cima  = CLIENTE
 *
 * Tres coisas nesta formula sao contra-intuitivas e valem os tres paragrafos
 * que se seguem, porque ja aqui esteve a versao ingenua de todas:
 *
 * 1. A TAXA DE FALHAS DIVIDE, NAO SOMA. Somar 5% (custo x 1,05) recupera menos
 *    do que se perdeu: a peca que falhou tambem gastou filamento, luz e horas
 *    de maquina, e o que se perde nela tem de ser recuperado nas que saem
 *    boas. Com 100 pecas e 5 falhadas, sao 95 a pagar o custo de 100 — logo
 *    /0,95, e nao x1,05. A diferenca no caso de referencia sao 5 milesimos de
 *    euro por peca, que a 500 pecas por ano deixa de ser arredondamento.
 *
 * 2. AS MARGENS SAO DECLARADAS, NAO DERIVADAS. Aqui viveram dois
 *    multiplicadores (1,70x, 1,75x) e ninguem sabia que margem e que davam —
 *    1,70x sobre o custo sao 41,2% de margem sobre a venda, o que so se
 *    descobre fazendo a conta ao contrario. Pedir a margem e dividir por
 *    (1 - margem) diz exatamente o que se queria dizer.
 *
 * 3. O IVA NAO E MEU, NEM A ENTRADA NEM A SAIDA. A loja cobra IVA nas vendas
 *    e deduz o das compras, por isso a conta faz-se toda SEM IVA: tira-se o
 *    das parcelas que se compraram e so se soma o da venda no ultimo passo,
 *    para chegar ao preco da montra. Aqui viveu a versao que ignorava os dois
 *    — custos com IVA, preco tratado como se fosse todo receita — e a margem
 *    de 40% que ela mostrava era sobre dinheiro que se entrega ao Estado.
 *    A mao de obra e a unica parcela que nao perde nada: o meu trabalho nao
 *    traz IVA para tirar, mas o cliente paga IVA sobre ele. E essa a unica
 *    diferenca de preco entre as duas versoes; o resto anula-se.
 *
 *    Os dois PRECOS saem daqui com IVA incluido, e e com IVA que se
 *    arredondam: e o numero que vai para a etiqueta. O que e sem IVA sao os
 *    custos e os lucros — ver PricingResult.
 *
 * O que NAO e configuravel, e vive aqui: a terminacao ,49 / ,99 dos precos
 * sugeridos. E uma regra comercial fixa — ninguem anuncia uma peca a 63,40 EUR.
 * O degrau de 0,50 EUR da revenda e as tres faixas do preco ao cliente sao da
 * conta antiga: so decidem precos com a calibracao desligada.
 *
 * OS TRES PRECOS SUGERIDOS. A cadeia de cima e so a REGRA DA MARGEM, e sozinha
 * ignora o tempo: uma peca de 66 g e 4h37 saia a 7,00 EUR, 0,85 EUR por hora
 * de impressora. Cada nivel (Minimo, Recomendado, Premium) e por isso o MAIOR
 * de quatro precos sem IVA:
 *
 *   (a) a regra da margem, sem arredondamento nenhum pelo caminho;
 *   (b) custo + horas de impressao x lucro por hora do nivel;
 *   (c) custo + lucro minimo do trabalho / quantidade — SO em orcamentos;
 *   (d) o preco de mercado do produto (x1,15 no Premium) — SO no Recomendado
 *       e no Premium, e so quando o produto o tem. O Minimo nunca: e o chao.
 *
 * x (1 + IVA), para cima ate ,49 / ,99, e cada nivel estritamente acima do de
 * baixo. O Recomendado e o `retailPrice` de sempre (quem le o preco sugerido
 * continua a ler o mesmo campo); a revenda sai dele. Ver tiers().
 *
 * Os dois arredondamentos sao SEMPRE para cima. Ja foram ao mais proximo, e
 * arredondar para baixo comia a margem que se acabou de pedir — a ponto de ter
 * sido preciso uma rede de seguranca (um multiplicador minimo do revendedor)
 * para a apanhar. Com o `ceil` a rede deixou de ter o que apanhar e saiu.
 */
class PricingCalculator
{
    /** Degrau do preco de revenda: 0,50 EUR. */
    private const WHOLESALE_STEP = 500_000;

    private const RETAIL_STEP_UNDER_20 = 500_000;

    private const RETAIL_STEP_UNDER_50 = 1_000_000;

    private const RETAIL_STEP_ABOVE_50 = 5_000_000;

    /**
     * O Premium pelo mercado: a referencia + 15%. E uma regra comercial fixa,
     * como os degraus de cima, e nao uma definicao: e so a distancia entre o
     * que o mercado paga e o que se pede pela versao com mais valor.
     */
    private const MARKET_PREMIUM_BP = 11_500;

    /** Tecto da pesquisa do maxPrintMinutesFor(): 100 horas. */
    private const MAX_SEARCH_MINUTES = 6_000;

    public function __construct(
        private PricingSettings $settings,
    ) {}

    public function calculate(PricingInput $input): PricingResult
    {
        $divisor = $input->costDivisor();
        $quantity = max(1, $input->quantity);
        $costVatBp = $this->costVatRateBp();
        $vatBp = max(0, $input->vatRateBp);

        /*
         * Parcelas ao nivel do TRABALHO: em modo lote descrevem a mesa toda.
         *
         * Cada uma faz UMA divisao, no fim. A ordem nao e estilo: dividir a
         * tarifa por 1000 antes de multiplicar, ou calcular um EUR/h de
         * depreciacao intermedio, da o mesmo resultado nos numeros redondos do
         * caso de referencia e erra em qualquer outro — 400 EUR / 3000 h sao
         * 133_333,33 micros/h, e o terco perdido reaparece multiplicado pelas
         * horas da peca.
         *
         * Aqui ainda vao COM o IVA com que foram escritas. Sai-lhes mais
         * abaixo, na mesma divisao que as leva do trabalho para a unidade.
         */

        // Sem divisao nenhuma: um centimo sao 10.000 micros e um kg sao 1000 g,
        // logo o /1000 do preco por kg dissolve-se na constante (10000/1000).
        $filament = $input->weightGrams * $input->pricePerKgCents * 10;

        // Minutos a W watts sao (minutos/60) x (W/1000) kWh. As duas divisoes
        // fundem-se no 60_000.
        $electricity = Micros::divRound(
            $input->minutes * $input->printerPowerWatts * $this->settings->electricityPriceMicrosPerKwh(),
            60_000,
        );

        // A maquina paga-se a si propria nas pecas que faz. Guarda contra a
        // vida util a zero: a validacao do formulario poe min:1, mas uma
        // definicao escrita a mao por fora nao passa por validacao nenhuma.
        $depreciation = $input->printerLifetimeHours <= 0
            ? 0
            : Micros::divRound(
                $input->minutes * $input->printerPurchasePriceCents * Micros::PER_CENT,
                $input->printerLifetimeHours * 60,
            );

        $maintenance = Micros::divRound(
            $input->minutes * $input->printerMaintenanceMicrosPerHour,
            60,
        );

        $laborBreakdown = $this->laborBreakdown($input, $quantity);
        $laborMinutes = array_sum($laborBreakdown);
        $labor = Micros::divRound(
            $laborMinutes * $this->settings->laborRateMicrosPerHour(),
            60,
        );

        /*
         * Parcelas ja POR UNIDADE. A embalagem e os componentes nao se dividem
         * pela mesa: doze pecas levam doze sacos e doze imanes.
         */
        $packaging = self::unitNet(Micros::fromCents($input->packagingCostCents), 1, $costVatBp);
        $components = self::unitNet(Micros::fromCents($input->componentsCostCents), 1, $costVatBp);

        $unitFilament = self::unitNet($filament, $divisor, $costVatBp);
        $unitElectricity = self::unitNet($electricity, $divisor, $costVatBp);
        $unitDepreciation = self::unitNet($depreciation, $divisor, $costVatBp);
        $unitMaintenance = self::unitNet($maintenance, $divisor, $costVatBp);
        // A unica que nao se comprou a ninguem: nao ha IVA para lhe tirar.
        $unitLabor = Micros::divRound($labor, $divisor);

        // O subtotal soma as parcelas JA DIVIDIDAS, e nao o total do trabalho a
        // dividir no fim. Sao quase a mesma coisa — diferem em micros — mas so
        // esta versao fecha a conta que o painel detalhado mostra linha a
        // linha. Um subtotal que nao bate certo com as parcelas por cima dele
        // faz duvidar do resto.
        $base = $unitFilament
            + $unitElectricity
            + $unitDepreciation
            + $unitMaintenance
            + $unitLabor
            + $packaging
            + $components;

        $failureRateBp = $this->failureRateBp();
        $production = Micros::divRound($base * Rate::PER_UNIT, Rate::PER_UNIT - $failureRateBp);

        // O que o ORCAMENTO acrescentou ao custo: o minimo de trabalho, as
        // placas a mais e as trocas de cor. Cobram-se, mas FORA da cadeia de
        // margens: sao horas minhas num trabalho por medida, nao uma peca que
        // um revendedor vai por na prateleira, e multiplicadas pelas duas
        // margens faziam uma etiqueta de 4 g sair a 19,49 EUR. A regra da
        // margem faz-se sobre o custo que a peca teria no catalogo e os extras
        // somam-se-lhe ao custo; quem garante o lucro de um orcamento e a
        // regra do lucro minimo por trabalho, que continua a ver o custo todo.
        // Numa variante e zero, e a conta e a de sempre.
        $unitQuoteLabor = $this->settings->smallPieceCalibration()
            ? Micros::divRound(
                Micros::divRound(
                    ($laborMinutes - $laborBreakdown['base']) * $this->settings->laborRateMicrosPerHour(),
                    60,
                ),
                $divisor,
            )
            : 0;
        $catalogProduction = Micros::divRound(($base - $unitQuoteLabor) * Rate::PER_UNIT, Rate::PER_UNIT - $failureRateBp);
        $quoteExtras = $production - $catalogProduction;

        $wholesaleMarginBp = $this->marginBp($this->settings->targetWholesaleMarginBp());
        $rawWholesale = max(
            // A margem e o IVA na mesma divisao: custo / (1 - margem) e o que
            // tenho de receber, x (1 + IVA) e o que tenho de pedir para o
            // receber. Com o IVA a zero e a conta de sempre.
            Micros::divRound($catalogProduction * (Rate::PER_UNIT + $vatBp), Rate::PER_UNIT - $wholesaleMarginBp),
            // O chao aplica-se ANTES do arredondamento e ao custo da UNIDADE:
            // e ele que protege as pecas pequenas, nao a margem. E um preco
            // como os outros, portanto com IVA incluido.
            Micros::fromCents($this->settings->minimumWholesalePriceCents()),
        );
        $marginWholesale = Micros::ceilTo($rawWholesale, self::WHOLESALE_STEP);

        // O preco ao cliente sai do preco de REVENDA, e nao do meu custo: e o
        // que garante que quem me compra para revender consegue mesmo viver da
        // diferenca. Vender eu proprio ao mesmo preco e uma escolha — nao ha
        // dois precos publicos para a mesma peca.
        //
        // O IVA nao volta a entrar: a revenda ja o traz, e a margem do
        // revendedor e um racio entre dois precos com a mesma taxa — da o
        // mesmo com ou sem ele.
        //
        // Sai da revenda BRUTA, e nao da arredondada: o degrau de 0,50 EUR
        // dividido por (1 - 40%) chegava a por 0,83 EUR no preco ao cliente, e
        // a terminacao ,49 / ,99 ainda subia por cima. Com a calibracao
        // desligada volta a conta de antes, com o degrau pelo meio.
        $resellerMarginBp = $this->marginBp($this->settings->targetResellerMarginBp());
        $retailBase = $this->settings->smallPieceCalibration() ? $rawWholesale : $marginWholesale;
        $rawRetail = Micros::divRound($retailBase * Rate::PER_UNIT, Rate::PER_UNIT - $resellerMarginBp);
        $marginRetail = Micros::ceilTo($rawRetail, self::retailStep($rawRetail));

        // O design e trabalho de orcamento, como as placas e as trocas de cor:
        // numa peca de catalogo nao ha modelacao a cobrar.
        $designMinutes = $input->quote ? max(0, $input->designMinutes) : 0;

        $tiers = $this->tiers($input, $quantity, $divisor, $production, $unitLabor, $rawWholesale, $rawRetail, $vatBp, $designMinutes, $quoteExtras);

        // Comissoes do canal: fora do custo industrial de proposito (nao custam
        // nada produzir), so no lucro liquido. Sobre o preco COM IVA, que e
        // sobre o que os marketplaces as cobram.
        $channelFee = Micros::fromCents($this->settings->salesChannelFixedFeeCents())
            + Micros::applyBp($tiers->recommended->priceMicros, $this->settings->salesChannelPercentageFeeBp());

        return new PricingResult(
            mode: $input->mode,
            quantity: $quantity,
            laborMinutes: $laborMinutes,
            laborBreakdownMinutes: $laborBreakdown,
            printMinutes: $input->minutes,
            quote: $input->quote,
            // Os valores que CONTARAM: fora de um orcamento, placas, trocas e
            // design ficam neutros mesmo que tenham vindo preenchidos.
            designMinutes: $designMinutes,
            plates: $input->quote ? max(1, $input->plates) : 1,
            manualColorChanges: $input->quote ? max(0, $input->manualColorChanges) : 0,
            tiers: $tiers,
            marginWholesalePriceMicros: $marginWholesale,
            marginRetailPriceMicros: $marginRetail,
            filamentJobCostAsWrittenMicros: $filament,
            referenceFilamentCostCents: $input->referenceFilamentCostCents,
            filamentReferenceToleranceBp: max(0, $this->settings->filamentReferenceToleranceBp()),
            filamentCostMicros: $unitFilament,
            electricityCostMicros: $unitElectricity,
            depreciationCostMicros: $unitDepreciation,
            maintenanceCostMicros: $unitMaintenance,
            laborCostMicros: $unitLabor,
            packagingCostMicros: $packaging,
            componentsCostMicros: $components,
            baseProductionCostMicros: $base,
            productionCostMicros: $production,
            rawWholesalePriceMicros: $rawWholesale,
            wholesalePriceMicros: $tiers->wholesalePriceMicros,
            rawRetailPriceMicros: $rawRetail,
            retailPriceMicros: $tiers->recommended->priceMicros,
            channelFeeMicros: $channelFee,
            failureRateBp: $failureRateBp,
            targetWholesaleMarginBp: $wholesaleMarginBp,
            targetResellerMarginBp: $resellerMarginBp,
            vatRateBp: $vatBp,
            costVatRateBp: $costVatBp,
            marketPriceMicros: $input->marketPriceMicros(),
            quoteExtrasCostMicros: $quoteExtras,
        );
    }

    /**
     * A pergunta ao contrario: para este preco (com IVA), quantos minutos de
     * impressao cabem no MINIMO? O maior `minutes` entre 0 e 6000 com o
     * Minimo <= alvo, ou null quando nem a zero minutos la chega.
     *
     * Os minutos sao os do `$input`: da peca em per_unit, da MESA em batch —
     * a resposta segue o modo, como o tempo que se escreve.
     *
     * Pesquisa binaria a correr o calculate() inteiro, e nao a formula virada
     * do avesso: o Minimo e o maior de tres regras, cada uma arredondada para
     * cima a ,49 / ,99, e inverter isso a mao era uma segunda copia da conta a
     * divergir da primeira. Funciona porque o Minimo nunca desce quando o
     * tempo sobe — todas as parcelas que dependem dos minutos (luz,
     * depreciacao, manutencao, lucro por hora) so crescem, e os
     * arredondamentos sao todos para cima. Treze calculos no maximo.
     */
    public function maxPrintMinutesFor(PricingInput $input, int $targetPriceMicros): ?int
    {
        $fits = fn (int $minutes): bool => $this->calculate($input->withMinutes($minutes))
            ->tiers->minimum->priceMicros <= $targetPriceMicros;

        if (! $fits(0)) {
            return null;
        }

        if ($fits(self::MAX_SEARCH_MINUTES)) {
            return self::MAX_SEARCH_MINUTES;
        }

        // Invariante: $low cabe, $high nao.
        $low = 0;
        $high = self::MAX_SEARCH_MINUTES;

        while ($high - $low > 1) {
            $middle = intdiv($low + $high, 2);

            if ($fits($middle)) {
                $low = $middle;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * Uma parcela COMPRADA: do trabalho para a unidade e sem o IVA que veio
     * com ela, as duas coisas na mesma divisao.
     *
     * Uma so de proposito, pela regra das parcelas la em cima: dividir pela
     * mesa e depois pelo IVA eram dois arredondamentos onde chega um. E com a
     * taxa a zero o factor comum cai dos dois lados e isto e exatamente o
     * divRound($micros, $divisor) que ca estava antes de haver IVA.
     */
    private static function unitNet(int $jobMicros, int $divisor, int $costVatBp): int
    {
        return Micros::divRound(
            $jobMicros * Rate::PER_UNIT,
            $divisor * (Rate::PER_UNIT + $costVatBp),
        );
    }

    /**
     * Os minutos de trabalho humano do TRABALHO todo, parcela a parcela.
     *
     * Em lote o trabalho decompoe-se no que se faz UMA vez (montar a mesa,
     * lancar, tirar a placa) e no que se faz a CADA peca (rebarbar, limpar,
     * ensacar). E dai que vem a economia real de imprimir doze de uma vez: a
     * preparacao dilui-se, o acabamento nao.
     *
     * Num ORCAMENTO somam-se tres coisas, ao mesmo nivel do resto (a peca em
     * per_unit, a mesa em batch): o que falta para o minimo de um orcamento,
     * cada placa a mais e cada troca manual de cor. Numa variante as tres sao
     * zero — e e isso que deixa intacto o custo que a Etsy le.
     *
     * @return array{base: int, quote_minimum: int, plates: int, color_changes: int}
     */
    private function laborBreakdown(PricingInput $input, int $quantity): array
    {
        // Sem minutos escritos, o trabalho segue o peso de UMA peca (em lote,
        // o da mesa a dividir pelas pecas, para cima).
        $active = $input->activeLaborMinutes ?? $this->settings->defaultActiveLaborMinutesFor(
            intdiv($input->weightGrams + $input->costDivisor() - 1, $input->costDivisor()),
        );

        $base = $input->isBatch()
            ? $this->settings->setupLaborMinutes() + $active * $quantity
            : $active;

        if (! $input->quote) {
            return ['base' => $base, 'quote_minimum' => 0, 'plates' => 0, 'color_changes' => 0];
        }

        return [
            'base' => $base,
            'quote_minimum' => max(0, $this->settings->quoteMinLaborMinutes() - $base),
            'plates' => max(0, $input->plates - 1) * max(0, $this->settings->laborMinutesPerExtraPlate()),
            'color_changes' => max(0, $input->manualColorChanges) * max(0, $this->settings->laborMinutesPerColorChange()),
        ];
    }

    /**
     * Os tres precos sugeridos e a revenda.
     *
     * Tudo por UNIDADE. Os candidatos sao precos sem IVA; o IVA e o
     * arredondamento para ,49 / ,99 entram uma vez, no fim de cada nivel.
     *
     * - A regra da margem entra SEM arredondamentos (o rawRetail, que sai da
     *   revenda bruta): arredondar aos 0,50 EUR e depois outra vez a ,49 / ,99
     *   era subir duas vezes pela mesma razao.
     * - As horas e o lucro minimo dividem-se pelas mesmas contas que o custo:
     *   em lote o tempo e da mesa (/ quantidade); o lucro minimo e do
     *   trabalho, nos dois modos (/ quantidade).
     * - O design e um custo so do Premium: soma-se a todos os candidatos dele.
     *   Nao passa pela taxa de falhas — o modelo nao se perde quando a
     *   impressao falha — nem pelo IVA dos custos, porque e trabalho meu.
     * - O preco de mercado, quando o produto o tem, e uma quarta regra so do
     *   Recomendado e do Premium (x1,15). Sem ele o candidato e null e os
     *   tres niveis saem exatamente como antes. A revenda sai do Recomendado,
     *   portanto sobe com ele.
     */
    private function tiers(
        PricingInput $input,
        int $quantity,
        int $divisor,
        int $production,
        int $unitLabor,
        int $rawWholesale,
        int $rawRetail,
        int $vatBp,
        int $designMinutes,
        int $quoteExtras = 0,
    ): PriceTiers {
        $printMilliMinutes = Micros::divRound($input->minutes * 1000, $divisor);
        $designUnit = Micros::divRound(
            $designMinutes * max(0, $this->settings->designRateMicrosPerHour()),
            60 * $quantity,
        );
        // Os extras de orcamento entram aqui, ao custo e ja sem IVA: a regra
        // da margem fez-se sem eles (ver calculate()).
        $marginExVat = Micros::divRound($rawRetail * Rate::PER_UNIT, Rate::PER_UNIT + $vatBp) + $quoteExtras;

        // O mercado sem IVA, com a taxa da peca. Para BAIXO (intdiv) e nao ao
        // mais proximo: o candidato volta a levar IVA e a ,49 / ,99 la em
        // baixo, e um micro a mais na ida e volta fazia 22,99 subir a 23,49.
        // Assim o Recomendado pelo mercado nunca passa do que o mercado paga
        // mais do que a terminacao obriga.
        $market = $input->marketPriceMicros();
        $marketExVat = $market === null ? null : intdiv($market * Rate::PER_UNIT, Rate::PER_UNIT + $vatBp);

        $built = [];
        $previous = null;

        foreach (PriceTier::NAMES as $name) {
            $design = $name === PriceTier::PREMIUM ? $designUnit : 0;
            $cost = $production + $design;

            $candidates = [
                PriceTier::RULE_MARGIN => $marginExVat + $design,
                PriceTier::RULE_PER_HOUR => $cost + Micros::divRound(
                    max(0, $this->settings->tierProfitMicrosPerHour($name)) * $input->minutes,
                    60 * $divisor,
                ),
                PriceTier::RULE_MIN_JOB => $input->quote
                    ? $cost + Micros::divRound(Micros::fromCents(max(0, $this->settings->tierJobProfitCents($name))), $quantity)
                    : null,
                // O mercado so puxa para CIMA o Recomendado e o Premium. O
                // Minimo e o chao do custo: se o mercado paga menos do que ele,
                // a resposta e o aviso de inviavel, nao um Minimo a prejuizo.
                // E um preco de venda, nao um custo — o design do Premium
                // soma-se-lhe como aos outros candidatos dele.
                PriceTier::RULE_MARKET => match (true) {
                    $marketExVat === null, $name === PriceTier::MINIMUM => null,
                    $name === PriceTier::PREMIUM => Micros::applyBp($marketExVat, self::MARKET_PREMIUM_BP) + $design,
                    default => $marketExVat,
                },
            ];

            // Empate: ganha a primeira, pela ordem margem -> hora -> trabalho
            // -> mercado. A regra que ja existia e a explicacao mais curta, e
            // o mercado so ganha quando paga estritamente mais.
            $rule = PriceTier::RULE_MARGIN;
            foreach ($candidates as $candidateRule => $value) {
                if ($value !== null && $value > $candidates[$rule]) {
                    $rule = $candidateRule;
                }
            }

            $price = Micros::ceilToEnding(
                Micros::divRound((int) $candidates[$rule] * (Rate::PER_UNIT + $vatBp), Rate::PER_UNIT),
            );

            $raised = false;
            if ($previous !== null && $price <= $previous) {
                $price = Micros::nextEnding($previous);
                $raised = true;
            }
            $previous = $price;

            $built[$name] = new PriceTier(
                name: $name,
                priceMicros: $price,
                priceExVatMicros: Micros::divRound($price * Rate::PER_UNIT, Rate::PER_UNIT + $vatBp),
                costMicros: $cost,
                designCostMicros: $design,
                laborCostMicros: $unitLabor,
                printMilliMinutes: $printMilliMinutes,
                rule: $rule,
                candidatesExVatMicros: $candidates,
                raisedForOrder: $raised,
            );
        }

        [$wholesale, $wholesaleRule] = $this->wholesale(
            $built[PriceTier::RECOMMENDED]->priceMicros,
            $production,
            $rawWholesale,
            $quoteExtras,
            $vatBp,
        );

        return new PriceTiers(
            minimum: $built[PriceTier::MINIMUM],
            recommended: $built[PriceTier::RECOMMENDED],
            premium: $built[PriceTier::PREMIUM],
            wholesalePriceMicros: $wholesale,
            wholesaleRule: $wholesaleRule,
        );
    }

    /**
     * A revenda sugerida: uma fracao do Recomendado, com tres chaos — o custo
     * com IVA x markup minimo, o preco minimo de revenda e a margem de revenda
     * das definicoes. Com IVA, para cima ate ,49 / ,99.
     *
     * O chao da margem e a revenda bruta da regra da margem: metade do
     * Recomendado, sozinha, deixava uma peca de 60 g / 2 h a 37,6% quando se
     * pedem 40%. Os extras de orcamento somam-se-lhe ao custo, como no preco ao
     * cliente — com margem em cima, a revenda podia passar o proprio preco de
     * venda. Num orcamento a margem garantida e portanto a da peca, e nao a
     * dos extras. Com a calibracao desligada nao ha este chao.
     *
     * @return array{0: int, 1: string}
     */
    private function wholesale(int $recommended, int $production, int $rawWholesale, int $quoteExtras, int $vatBp): array
    {
        $candidates = [
            PriceTiers::WHOLESALE_RULE_SHARE => Micros::applyBp($recommended, max(0, $this->settings->wholesaleShareOfRecommendedBp())),
            PriceTiers::WHOLESALE_RULE_FLOOR => Micros::applyBp(
                Micros::divRound($production * (Rate::PER_UNIT + $vatBp), Rate::PER_UNIT),
                max(0, $this->settings->wholesaleFloorMarkupBp()),
            ),
            PriceTiers::WHOLESALE_RULE_MINIMUM => Micros::fromCents($this->settings->minimumWholesalePriceCents()),
            PriceTiers::WHOLESALE_RULE_MARGIN => $this->settings->smallPieceCalibration()
                ? $rawWholesale + Micros::divRound($quoteExtras * (Rate::PER_UNIT + $vatBp), Rate::PER_UNIT)
                : null,
        ];

        $rule = PriceTiers::WHOLESALE_RULE_SHARE;
        foreach ($candidates as $candidateRule => $value) {
            if ($value !== null && $value > $candidates[$rule]) {
                $rule = $candidateRule;
            }
        }

        return [Micros::ceilToEnding($candidates[$rule]), $rule];
    }

    /**
     * A taxa de falhas, garantidamente dentro do dominio.
     *
     * A 100% o custo dividia-se por zero. O formulario ja poe um tecto de 50%,
     * mas uma chave `pricing.*` escrita a mao na tabela `settings` nao passa
     * por validacao nenhuma — e um erro de digitacao nao pode derrubar o
     * backoffice inteiro.
     */
    private function failureRateBp(): int
    {
        return max(0, min($this->settings->failureRateBp(), Rate::PER_UNIT - 1));
    }

    /**
     * O IVA dos custos nunca negativo. Aqui nao ha divisao por zero a evitar —
     * o denominador e 1 + taxa — mas uma taxa negativa escrita a mao na tabela
     * `settings` inflacionava todos os custos em silencio.
     */
    private function costVatRateBp(): int
    {
        return max(0, $this->settings->costVatRateBp());
    }

    /** Mesma guarda, pelo mesmo motivo: preco = custo / (1 - margem). */
    private function marginBp(int $bp): int
    {
        return max(0, min($bp, Rate::PER_UNIT - 1));
    }

    private static function retailStep(int $micros): int
    {
        return match (true) {
            $micros < 20 * Micros::PER_EURO => self::RETAIL_STEP_UNDER_20,
            $micros <= 50 * Micros::PER_EURO => self::RETAIL_STEP_UNDER_50,
            default => self::RETAIL_STEP_ABOVE_50,
        };
    }
}
