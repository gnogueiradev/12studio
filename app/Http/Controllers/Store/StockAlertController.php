<?php

namespace App\Http\Controllers\Store;

use App\Automations\BackInStockAutomation;
use App\Http\Controllers\Controller;
use App\Models\PromoCode;
use App\Models\StockAlert;
use App\Models\Variant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "Avisa-me quando voltar": o email de quem quer saber quando uma variante
 * esgotada volta ao stock (App\Automations\BackInStockAutomation). Sem
 * confirmacao dupla: e um pedido de um so email, para esta peca.
 *
 * Responde sempre o mesmo, seja o pedido novo ou repetido, de uma variante
 * que nao conta (em stock, com encomenda, fora da montra, que nao existe) ou
 * de um robo (o campo escondido `website`): a resposta nao diz quem pediu o
 * que, nem que variantes existem.
 */
class StockAlertController extends Controller
{
    public function __invoke(Request $request, int $variant): RedirectResponse
    {
        // So um robo preenche o campo escondido: o sucesso falso, sem gravar.
        if (trim((string) $request->input('website', '')) !== '') {
            return $this->answer();
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
        ], [], [
            'email' => trans('store.attributes.email'),
        ]);

        $email = PromoCode::normalizeEmail($data['email']);
        $found = Variant::query()->with('product')->find($variant);

        if ($email !== null && $found !== null && BackInStockAutomation::eligible($found)) {
            $this->remember($found, $email);
        }

        return $this->answer();
    }

    /**
     * Um aviso por servir para (variante, email). Um aviso ja servido (a peca
     * voltou e esgotou outra vez) da lugar a um novo: com outro id, tem outra
     * corrida e volta a dar um email.
     */
    private function remember(Variant $variant, string $email): void
    {
        DB::transaction(function () use ($variant, $email): void {
            StockAlert::query()
                ->where('variant_id', $variant->id)
                ->where('email', $email)
                ->whereNotNull('notified_at')
                ->delete();

            // `insertOrIgnore`: dois pedidos iguais ao mesmo tempo nao
            // rebentam contra o indice unico.
            StockAlert::query()->insertOrIgnore([
                'variant_id' => $variant->id,
                'email' => $email,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function answer(): RedirectResponse
    {
        $this->toast(trans('store.stock_alert.sent'));

        return back();
    }
}
