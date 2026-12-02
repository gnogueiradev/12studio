<?php

namespace App\Automations;

use App\Email\EmailFamily;
use App\Mail\BackInStockMail;
use App\Models\AutomationRun;
use App\Models\Product;
use App\Models\StockAlert;
use App\Models\Variant;
use App\Shop\Buyable;
use App\Support\LocalizedUrl;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Mailable;

/**
 * "Avisa-me quando voltar": um email a quem o pediu na pagina do produto
 * (`stock_alerts`), quando a variante volta ao stock. O evento da reposicao
 * agenda-o logo (App\Listeners\TriggerBackInStock), um por aviso por servir;
 * o varrimento (`due()`) apanha o que o evento nao agendou: uma reposicao com
 * a automacao desligada (ligar apanha-a) ou um evento que falhou. A corrida
 * unica por aviso e o `scheduled()`, que marca o aviso como servido na mesma
 * transacao, fazem com que nunca se repita, corram os dois ao mesmo tempo.
 *
 * Familia `request` (foi a pessoa que o pediu, para esta peca): so passa pela
 * supressao, sem a saida de um clique (o aviso gasta-se). Se a variante
 * voltar a esgotar, ou sair da montra, antes de o email sair, salta.
 */
class BackInStockAutomation extends Automation
{
    public const KEY = 'back_in_stock';

    public const STEP = 1;

    /**
     * Avisos por varrimento, os mais antigos primeiro: os avisos sao de quem
     * quiser (uma porta publica), e o varrimento nunca carrega a tabela
     * inteira. O resto fica para o seguinte, 10 minutos depois.
     */
    public const SCAN_LIMIT = 500;

    /** O `subject_type` das corridas. */
    public const SUBJECT = 'stock_alert';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Voltou ao stock';
    }

    public function description(): string
    {
        return 'Um aviso a quem pediu, na página do produto, para saber quando uma peça esgotada voltasse ao stock. Sai quando a peça volta, uma só vez por pedido.';
    }

    public function templateKeys(): array
    {
        return ['back_in_stock'];
    }

    /**
     * A variante esta a venda e tem stock disponivel: a montra deixa-a ir
     * para o carrinho, da prateleira (as mesmas regras do `Buyable`).
     */
    public static function available(Variant $variant): bool
    {
        $check = Buyable::check($variant, 1);

        return $check->ok && $check->mode === 'in_stock' && $variant->available_stock > 0;
    }

    /**
     * Uma variante onde o "Avisa-me" faz sentido: a venda, de um produto de
     * stock sem encomenda, e esgotada.
     */
    public static function eligible(Variant $variant): bool
    {
        return Buyable::check($variant, 1)->reason === Buyable::SOLD_OUT;
    }

    /**
     * Os avisos por servir de variantes que ja estao a venda com stock (o
     * `available()`, o mesmo do listener). Uma lista, nao um cursor: o
     * agendamento escreve nos avisos enquanto se percorre.
     *
     * No maximo `SCAN_LIMIT`, os mais antigos: o `dueCount` (o "se ligares
     * agora, saem N") fica tambem limitado a `SCAN_LIMIT`. O que o
     * `available()` pede vai quase todo para a consulta (como o
     * `Buyable::forSale`), para que avisos que nao saem nao gastem o limite;
     * o `available()` de cada um continua a ser a ultima palavra.
     *
     * @return list<AutomationCandidate>
     */
    public function due(CarbonImmutable $now): array
    {
        $alerts = StockAlert::query()
            ->pending()
            ->whereIn('variant_id', Variant::query()
                ->visibleInStore()
                ->whereColumn('stock', '>', 'reserved_stock')
                ->where('price_cents', '>', 0)
                ->whereIn('product_id', Product::query()->visibleInStore()->where('fulfillment_mode', 'in_stock')->select('products.id'))
                ->select('variants.id'))
            ->with('variant.product')
            ->orderBy('id')
            ->limit(static::SCAN_LIMIT)
            ->get();

        $candidates = [];

        foreach ($alerts as $alert) {
            if (self::available($alert->variant)) {
                $candidates[] = new AutomationCandidate(self::SUBJECT, $alert->id, self::STEP, $alert->email, EmailFamily::REQUEST, $now);
            }
        }

        return $candidates;
    }

    public function scheduled(AutomationRun $run): void
    {
        StockAlert::query()->whereKey($run->subject_id)->update(['notified_at' => now()]);
    }

    public function stillApplies(AutomationRun $run): bool
    {
        $alert = StockAlert::query()->with('variant.product')->find($run->subject_id);

        return $alert !== null && self::available($alert->variant);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $alert = StockAlert::query()
            ->with(['variant.product', 'variant.color', 'variant.material'])
            ->findOrFail($run->subject_id);

        return $this->inLocale(new BackInStockMail($alert->variant, self::productUrl($alert->variant, $locale)), $locale);
    }

    /**
     * A pagina do produto, com o host do `APP_URL`: sem lingua (ou na de
     * omissao), na rota sem idioma; noutra, com o prefixo (`/en/produtos/...`).
     * Sem assinatura nem dados pessoais: e a pagina publica.
     */
    public static function productUrl(Variant $variant, ?string $locale = null): string
    {
        return rtrim((string) config('app.url'), '/')
            .LocalizedUrl::path(
                route('store.product', ['slug' => $variant->product->slug], absolute: false),
                $locale ?? (string) config('locales.default'),
            );
    }
}
