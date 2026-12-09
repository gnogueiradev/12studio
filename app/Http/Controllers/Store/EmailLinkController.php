<?php

namespace App\Http\Controllers\Store;

use App\Email\Tracking\Clicks;
use App\Email\Tracking\ClickTracking;
use App\Email\Tracking\TrackedLinks;
use App\Http\Controllers\Controller;
use App\Models\EmailLink;
use App\Shop\CartService;
use Carbon\CarbonImmutable;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

/**
 * `/e/{token}`: o link de um email para o proprio site. Conta o clique,
 * lembra-o no carrinho que o browser ja tem (nunca cria um, nunca poe
 * cookie) e vai para o URL que o email levava.
 *
 * Sem token conhecido, vai para a pagina inicial. Com a medicao desligada
 * (um email antigo), nos pedidos HEAD (antivirus, pre-visualizacoes) e acima
 * do limite `email-links` so redireciona. Funciona com a loja fechada; nao
 * guarda nem regista o token.
 *
 * Quem clica vai sempre para onde o link leva (se for da loja; senao, para a
 * pagina inicial): contar e assunto da loja. Um
 * erro da BD a procurar o token ou a contar vai ao relatorio de erros so com
 * a classe (a mensagem de uma QueryException traz o token nos valores).
 */
class EmailLinkController extends Controller
{
    /** A pontuacao que um cliente de email cola ao fim de um link em texto. */
    public const TRAILING_PUNCTUATION = '.,;:!?)]\'"';

    public function __construct(
        private ClickTracking $tracking,
        private Clicks $clicks,
        private CartService $carts,
    ) {}

    public function __invoke(Request $request, string $token): RedirectResponse
    {
        $token = rtrim($token, self::TRAILING_PUNCTUATION);

        try {
            $link = strlen($token) === EmailLink::TOKEN_LENGTH
                ? EmailLink::query()->where('token', $token)->first()
                : null;
        } catch (Throwable $exception) {
            report(new RuntimeException('Clique por contar: '.class_basename($exception)));

            return $this->go(route('home'));
        }

        // So para a loja: um link gravado antes de o TrackedLinks recusar `\`
        // e `user@` (revisao de 2026-12) nao vira um redirecionamento aberto.
        if ($link === null || ! TrackedLinks::isShopUrl($link->url)) {
            return $this->go(route('home'));
        }

        try {
            if (! $request->isMethod('HEAD') && $this->tracking->enabled() && $this->withinLimit($request)) {
                $this->clicks->record($link, $this->carts->fromRequest($request), CarbonImmutable::now());
            }
        } catch (Throwable $exception) {
            report(new RuntimeException('Clique por contar: '.class_basename($exception)));
        }

        return $this->go($link->url);
    }

    /**
     * O limite `email-links` (AppServiceProvider) protege as escritas na BD,
     * nao o link: acima dele, quem clica segue na mesma, so nao conta.
     */
    private function withinLimit(Request $request): bool
    {
        $resolve = RateLimiter::limiter('email-links');
        $limit = $resolve === null ? null : $resolve($request);

        if (! $limit instanceof Limit) {
            return true;
        }

        if (RateLimiter::tooManyAttempts($limit->key, $limit->maxAttempts)) {
            return false;
        }

        RateLimiter::hit($limit->key, $limit->decaySeconds);

        return true;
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
