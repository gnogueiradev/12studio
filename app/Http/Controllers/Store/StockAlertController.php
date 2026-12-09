<?php

namespace App\Http\Controllers\Store;

use App\Automations\Automations;
use App\Automations\BackInStockAutomation;
use App\Email\EmailFamily;
use App\Email\Locale\MailLocale;
use App\Email\Suppressions;
use App\Http\Controllers\Controller;
use App\Models\PromoCode;
use App\Models\StockAlert;
use App\Models\Variant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * "Avisa-me quando voltar": o email de quem quer saber quando uma variante
 * esgotada volta ao stock (App\Automations\BackInStockAutomation). Sem
 * confirmacao dupla: e um pedido de um so email, para esta peca.
 *
 * Responde sempre o mesmo, seja o pedido novo ou repetido, de uma variante
 * que nao conta (em stock, com encomenda, fora da montra, que nao existe) ou
 * de um robo (o campo escondido `website`): a resposta nao diz quem pediu o
 * que, nem que variantes existem. O mesmo para um endereco na lista de
 * supressao (apagado, bounce, queixa, manual), que nunca se grava, para
 * quem ja tem `StockAlert::MAX_PENDING_PER_EMAIL` avisos por servir, e com a
 * automacao desligada (o formulario nem aparece; quem ainda tinha a pagina
 * aberta nao fica gravado para um email que nunca sairia).
 */
class StockAlertController extends Controller
{
    /**
     * Quanto dura o cadeado por endereco: bem acima do pior caso da
     * transacao, para nunca expirar a meio.
     */
    private const LOCK_SECONDS = 30;

    public function __construct(
        private readonly Suppressions $suppressions,
        private readonly Automations $automations,
    ) {}

    public function __invoke(Request $request, int $variant): RedirectResponse
    {
        // So um robo preenche o campo escondido: o sucesso falso, sem gravar.
        $honeypot = $request->input('website', '');

        if (! is_string($honeypot) || trim($honeypot) !== '') {
            return $this->answer();
        }

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:255'],
        ], [], [
            'email' => trans('store.attributes.email'),
        ]);

        $email = PromoCode::normalizeEmail($data['email']);
        $found = Variant::query()->with('product')->find($variant);

        if ($email !== null
            && $found !== null
            && $this->automations->enabled(BackInStockAutomation::KEY)
            && BackInStockAutomation::eligible($found)
            && ! $this->suppressions->blocks($email, EmailFamily::REQUEST)) {
            $this->remember($found, $email, MailLocale::storable(app()->getLocale()));
        }

        return $this->answer();
    }

    /**
     * Um aviso por servir para (variante, email). Um aviso ja servido (a peca
     * voltou e esgotou outra vez) da lugar a um novo: com outro id, tem outra
     * corrida e volta a dar um email.
     *
     * No maximo `StockAlert::MAX_PENDING_PER_EMAIL` por servir por email:
     * voltar a armar um ja servido tambem conta. Acima disso nao se grava (e
     * o servido fica como estava).
     *
     * A contagem e a escrita correm sob um cadeado por endereco (so o hash
     * do email no nome): a transacao do SQLite e diferida, e dois pedidos ao
     * mesmo tempo liam a mesma contagem e passavam os dois o limite. Numa
     * porta publica nao se espera pelo cadeado: se outro pedido do mesmo
     * endereco esta a meio, este nao grava nada, e a resposta e a de sempre.
     */
    private function remember(Variant $variant, string $email, ?string $locale): void
    {
        Cache::lock('stock-alert:'.hash('sha256', $email), self::LOCK_SECONDS)
            ->get(fn () => $this->store($variant, $email, $locale));
    }

    /**
     * `$locale` e a lingua da montra deste pedido; quem volta a pedir o mesmo
     * aviso noutra lingua fica com a nova.
     */
    private function store(Variant $variant, string $email, ?string $locale): void
    {
        DB::transaction(function () use ($variant, $email, $locale): void {
            $pending = StockAlert::query()->pending()->where('email', $email);

            if ((clone $pending)->where('variant_id', $variant->id)->exists()) {
                if ($locale !== null) {
                    (clone $pending)->where('variant_id', $variant->id)->update(['locale' => $locale]);
                }

                return;
            }

            if ($pending->count() >= StockAlert::MAX_PENDING_PER_EMAIL) {
                return;
            }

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
                'locale' => $locale,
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
