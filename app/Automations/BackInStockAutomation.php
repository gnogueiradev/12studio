<?php

namespace App\Automations;

use App\Mail\BackInStockMail;
use App\Models\AutomationRun;
use App\Models\StockAlert;
use App\Models\Variant;
use App\Shop\Buyable;
use Illuminate\Mail\Mailable;

/**
 * "Avisa-me quando voltar": um email a quem o pediu na pagina do produto
 * (`stock_alerts`), quando a variante volta ao stock. Nao varre: so o evento
 * da reposicao o agenda (App\Listeners\TriggerBackInStock), um por aviso por
 * servir. O `scheduled()` marca o aviso como servido: nunca se repete.
 *
 * Familia `request` (foi a pessoa que o pediu, para esta peca): so passa pela
 * supressao, sem a saida de um clique (o aviso gasta-se). Se a variante
 * voltar a esgotar, ou sair da montra, antes de o email sair, salta.
 */
class BackInStockAutomation extends Automation
{
    public const KEY = 'back_in_stock';

    public const STEP = 1;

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

    public function scheduled(AutomationRun $run): void
    {
        StockAlert::query()->whereKey($run->subject_id)->update(['notified_at' => now()]);
    }

    public function stillApplies(AutomationRun $run): bool
    {
        $alert = StockAlert::query()->with('variant.product')->find($run->subject_id);

        return $alert !== null && self::available($alert->variant);
    }

    public function mail(AutomationRun $run): Mailable
    {
        $alert = StockAlert::query()
            ->with(['variant.product', 'variant.color', 'variant.material'])
            ->findOrFail($run->subject_id);

        return new BackInStockMail($alert->variant, self::productUrl($alert->variant));
    }

    /**
     * A pagina do produto, na rota sem idioma, com o host do `APP_URL`. Sem
     * assinatura nem dados pessoais: e a pagina publica.
     */
    public static function productUrl(Variant $variant): string
    {
        return rtrim((string) config('app.url'), '/')
            .route('store.product', ['slug' => $variant->product->slug], absolute: false);
    }
}
