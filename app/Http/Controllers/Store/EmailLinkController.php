<?php

namespace App\Http\Controllers\Store;

use App\Email\Tracking\Clicks;
use App\Email\Tracking\ClickTracking;
use App\Http\Controllers\Controller;
use App\Models\EmailLink;
use App\Shop\CartService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `/e/{token}`: o link de um email para o proprio site. Conta o clique,
 * lembra-o no carrinho que o browser ja tem (nunca cria um, nunca poe
 * cookie) e vai para o URL que o email levava.
 *
 * Sem token conhecido, vai para a pagina inicial. Com a medicao desligada
 * (um email antigo) e nos pedidos HEAD (antivirus, pre-visualizacoes) so
 * redireciona. Funciona com a loja fechada; nao guarda nem regista o token.
 */
class EmailLinkController extends Controller
{
    public function __construct(
        private ClickTracking $tracking,
        private Clicks $clicks,
        private CartService $carts,
    ) {}

    public function __invoke(Request $request, string $token): RedirectResponse
    {
        $link = strlen($token) === EmailLink::TOKEN_LENGTH
            ? EmailLink::query()->where('token', $token)->first()
            : null;

        if ($link === null) {
            return $this->go(route('home'));
        }

        if (! $request->isMethod('HEAD') && $this->tracking->enabled()) {
            $this->clicks->record($link, $this->carts->fromRequest($request), CarbonImmutable::now());
        }

        return $this->go($link->url);
    }

    /** Sem indexar, sem passar o link a quem vem a seguir e sem cache. */
    private function go(string $url): RedirectResponse
    {
        $response = redirect()->away($url);
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store, private');

        return $response;
    }
}
