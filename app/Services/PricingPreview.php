<?php

namespace App\Services;

use App\Http\Requests\Pricing\PricingPreviewRequest;
use App\Models\PrinterProfile;
use App\Models\Product;
use App\Models\Variant;
use App\Support\Micros;
use App\Support\PricingInput;
use App\Support\PricingResult;

/**
 * Cola entre "uma peca descrita algures" e o PricingCalculator.
 *
 * Ha duas origens para essa descricao — um pedido HTTP (a pagina
 * /admin/calculadora e o painel de custo do formulario de variante) e uma
 * variante gravada (a aba "Producao" do produto, que sugere e aplica precos a
 * todas de uma vez). As duas montam o calculo exatamente da mesma maneira,
 * incluindo a resolucao da impressora e a queda nos valores de recurso do
 * config. Duplicar estas linhas era duas oportunidades de os numeros da maquina
 * virem de sitios diferentes.
 */
class PricingPreview
{
    public function __construct(
        private PricingCalculator $calculator,
        private PricingSettings $settings,
        private PrinterProfileService $printers,
    ) {}

    /**
     * O produto e de quem chama: a ficha de variante vive na pagina de um, e e
     * a taxa de IVA dele que entra na conta. Sem produto fica a da loja.
     *
     * @return array{
     *     result: array<string, mixed>|null,
     *     printerProfileId: int|null,
     *     hourlyCostMicros: int,
     *     usingFallbackRate: bool,
     * }
     */
    public function fromRequest(PricingPreviewRequest $request, ?Product $product = null): array
    {
        $simulation = $this->simulate($request, $product);

        return [
            'result' => $simulation['result']?->toArray(),
            'printerProfileId' => $simulation['printer']?->id,
            'hourlyCostMicros' => $simulation['hourlyCostMicros'],
            'usingFallbackRate' => $simulation['printer'] === null,
        ];
    }

    /**
     * O calculo de um pedido, com o resultado ainda em objeto.
     *
     * O fromRequest() achata-o para o Inertia; o MCP quer os acessores do
     * PricingResult (margens, precos sem IVA) e a impressora usada pelo nome.
     * Os dois passam por aqui para a peca solta do Claude e a da pagina
     * /admin/calculadora nao poderem dar numeros diferentes.
     *
     * `printer` a null quer dizer que nao ha impressora ativa nenhuma e que a
     * maquina veio do config.
     *
     * `$quote` e true na calculadora livre e no pricing_calculate: so ai entram
     * as placas, as trocas de cor, o minimo de trabalho e o lucro minimo por
     * trabalho. A ficha de variante chama sem ele — e uma peca de catalogo.
     *
     * @return array{
     *     result: PricingResult|null,
     *     input: PricingInput|null,
     *     printer: PrinterProfile|null,
     *     hourlyCostMicros: int,
     * }
     */
    public function simulate(PricingPreviewRequest $request, ?Product $product = null, bool $quote = false): array
    {
        $printer = $this->printers->resolve($request->printerProfileId());

        // Sem impressora ativa nenhuma, os numeros da maquina vem do config e a
        // pagina avisa. E o unico caminho em que nao foi ninguem que os
        // escolheu.
        $machine = $printer ?? $this->fallbackPrinter();

        // Sem tempo nao ha calculo: e a regra fundamental desta versao, e um
        // preco calculado com zero minutos era exatamente a estimativa vaga que
        // esta feature veio substituir.
        $input = $request->isCalculable()
            ? $this->input(
                machine: $machine,
                printerProfileId: $printer?->id,
                weightGrams: $request->weightGrams(),
                minutes: $request->printTimeMinutes(),
                pricePerKgCents: $request->pricePerKgCents(),
                packagingCostCents: $request->packagingCostCents(),
                componentsCostCents: $request->componentsCostCents(),
                activeLaborMinutes: $request->activeLaborMinutes(),
                vatRateBp: $this->vatRateBp($product),
                mode: $request->mode(),
                quantity: $request->quantity(),
                quote: $quote,
                plates: $request->plates(),
                manualColorChanges: $request->manualColorChanges(),
                designMinutes: $request->designMinutes(),
                referenceFilamentCostCents: $request->referenceFilamentCostCents(),
                // O que veio no pedido; sem ele, o do produto (a ficha de
                // variante), para o painel dizer o mesmo que o "Aplicar precos".
                marketPriceCents: $request->marketPriceCents() ?? $product?->market_price_cents,
            )
            : null;

        return [
            'result' => $input === null ? null : $this->calculator->calculate($input),
            // A peca tal como entrou na conta, para a pergunta inversa (ver
            // maxPrintMinutes) ser sobre esta e nao sobre uma remontada.
            'input' => $input,
            'printer' => $printer,
            // O agregado, so para a pagina poder escrever "0,16 EUR/h". O
            // calculo a serio nao passa por ele: parte dos MINUTOS e faz uma
            // divisao so por parcela. Ver PrinterProfile::hourlyCostMicros().
            'hourlyCostMicros' => $machine->hourlyCostMicros($this->settings->electricityPriceMicrosPerKwh()),
        ];
    }

    /**
     * O preco que a calculadora daria a uma variante tal como esta gravada.
     *
     * Null quando nao ha conta a fazer — sem peso, sem tempo ou sem material.
     * O material e obrigatorio AQUI, ao contrario do painel do formulario de
     * variante: o painel mostra o custo de maquina de uma variante ainda sem
     * filamento porque o admin esta a preenche-la; isto e o que se GRAVA como
     * preco, e um preco que finge que o plastico e de graca engana mais do que
     * preco nenhum. A mesma regra do PricingCalculatorController.
     *
     * Sempre por unidade: a variante descreve UMA peca.
     */
    public function forVariant(Variant $variant): ?PricingResult
    {
        $minutes = $variant->printing_time_minutes ?? 0;
        $grams = $variant->filament_weight_grams ?? 0;
        $material = $variant->material;

        if ($minutes <= 0 || $grams <= 0 || $material === null) {
            return null;
        }

        $printer = $this->printers->resolve($variant->printer_profile_id);

        return $this->calculator->calculate($this->input(
            machine: $printer ?? $this->fallbackPrinter(),
            printerProfileId: $printer?->id,
            weightGrams: $grams,
            minutes: $minutes,
            pricePerKgCents: $material->price_per_kg_cents,
            packagingCostCents: $variant->packaging_cost_cents ?? 0,
            componentsCostCents: $variant->components_cost_cents ?? 0,
            activeLaborMinutes: $variant->active_labor_minutes,
            vatRateBp: $this->vatRateBp($variant->product),
            // A referencia de mercado e do produto. Sobe o Recomendado e o
            // Premium (e a revenda, que sai do Recomendado); o custo e o
            // Minimo — o que a Etsy e o travao do MCP leem — nao mexem.
            marketPriceCents: $variant->product->market_price_cents,
        ));
    }

    /**
     * O tempo maximo de impressao para o Minimo caber num preco (com IVA, em
     * centimos). Null quando nem a zero minutos cabe. Os minutos seguem o modo
     * da peca: da mesa toda em batch.
     */
    public function maxPrintMinutes(PricingInput $input, int $priceCents): ?int
    {
        return $this->calculator->maxPrintMinutesFor($input, Micros::fromCents($priceCents));
    }

    /**
     * O IVA da venda, em pontos base: o do produto, ou o de config/shop.php
     * quando nao ha produto nenhum — a calculadora solta e a pagina do produto
     * que ainda nao foi criado.
     *
     * E a taxa GRAVADA no produto, e nao a que estiver por guardar no campo do
     * formulario: o preco sugerido tem de ser o que o "Aplicar precos" escreve.
     */
    private function vatRateBp(?Product $product): int
    {
        $percent = $product === null
            ? (int) config('shop.default_vat_rate')
            : $product->vat_rate;

        return max(0, $percent) * 100;
    }

    private function input(
        PrinterProfile $machine,
        ?int $printerProfileId,
        int $weightGrams,
        int $minutes,
        int $pricePerKgCents,
        int $packagingCostCents,
        int $componentsCostCents,
        ?int $activeLaborMinutes,
        int $vatRateBp,
        string $mode = PricingInput::MODE_PER_UNIT,
        int $quantity = 1,
        bool $quote = false,
        int $plates = 1,
        int $manualColorChanges = 0,
        int $designMinutes = 0,
        ?int $referenceFilamentCostCents = null,
        ?int $marketPriceCents = null,
    ): PricingInput {
        return new PricingInput(
            mode: $mode,
            weightGrams: $weightGrams,
            minutes: $minutes,
            pricePerKgCents: $pricePerKgCents,
            printerPowerWatts: $machine->average_power_watts,
            printerPurchasePriceCents: $machine->purchase_price_cents,
            printerLifetimeHours: $machine->lifetime_hours,
            printerMaintenanceMicrosPerHour: $machine->maintenance_micros_per_hour,
            vatRateBp: $vatRateBp,
            packagingCostCents: $packagingCostCents,
            componentsCostCents: $componentsCostCents,
            activeLaborMinutes: $activeLaborMinutes,
            quantity: $quantity,
            printerProfileId: $printerProfileId,
            quote: $quote,
            plates: $plates,
            manualColorChanges: $manualColorChanges,
            designMinutes: $designMinutes,
            referenceFilamentCostCents: $referenceFilamentCostCents,
            marketPriceCents: $marketPriceCents,
        );
    }

    /**
     * A maquina imaginaria do config, como modelo NAO gravado.
     *
     * Um objeto em vez de quatro variaveis soltas para o custo/hora ter uma
     * implementacao so: a versao anterior repetia a formula aqui, e duas
     * copias da mesma conta divergem sempre — a primeira vez que alguem mexer
     * na tarifa e so num dos sitios.
     */
    private function fallbackPrinter(): PrinterProfile
    {
        return new PrinterProfile([
            'name' => 'Impressora por omissão',
            'average_power_watts' => $this->settings->fallbackPrinterPowerWatts(),
            'purchase_price_cents' => $this->settings->fallbackPrinterPurchasePriceCents(),
            'lifetime_hours' => $this->settings->fallbackPrinterLifetimeHours(),
            'maintenance_micros_per_hour' => $this->settings->fallbackPrinterMaintenanceMicrosPerHour(),
        ]);
    }
}
