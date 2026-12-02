<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\NewsletterSubscription;
use App\Newsletter\Subscriptions;
use App\Store\Seo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Confirmar a inscricao na newsletter e sair, pelos links dos emails.
 *
 * Como o /entrar e o /ofertas/sair: o GET so mostra um botao (os leitores de
 * email e os antivirus abrem os links sozinhos), e quem age e o POST, que
 * responde com a propria pagina. Sair e a recusa de um clique do RFC 8058:
 * chega sem sessao nem CSRF (fica de fora no bootstrap/app.php) e guarda-a a
 * assinatura. Fora da porta das compras: com a loja desligada, confirmar e
 * sair continuam a funcionar. Tudo sai sem indexar e sem Referer.
 */
class NewsletterSubscriptionController extends Controller
{
    public function __construct(
        private Subscriptions $subscriptions,
    ) {}

    public function confirm(Request $request, string $token): Response
    {
        $state = $this->subscriptions->pendingFor($token) === null ? 'invalid' : 'ready';

        return $this->confirmPage($request, $token, $state);
    }

    public function confirmStore(Request $request, string $token): Response
    {
        $state = $this->subscriptions->confirm($token, app()->getLocale()) === null ? 'invalid' : 'done';

        return $this->confirmPage($request, $token, $state);
    }

    public function unsubscribe(Request $request, NewsletterSubscription $subscription): Response
    {
        return $this->unsubscribePage($request, $subscription->status === NewsletterSubscription::STATUS_UNSUBSCRIBED);
    }

    public function unsubscribeStore(Request $request, NewsletterSubscription $subscription): Response
    {
        $this->subscriptions->unsubscribe($subscription);

        return $this->unsubscribePage($request, true);
    }

    /** @param  'ready'|'done'|'invalid'  $state */
    private function confirmPage(Request $request, string $token, string $state): Response
    {
        // O caminho do SEO (canonical, hreflang) fica sem o segredo.
        return $this->private(Inertia::render('store/newsletter/confirm', [
            'token' => $token,
            'state' => $state,
        ])->withViewData(['seo' => Seo::make(path: '/', title: trans('store.newsletter.confirm_title'), index: false)])
            ->toResponse($request));
    }

    private function unsubscribePage(Request $request, bool $done): Response
    {
        return $this->private(Inertia::render('store/newsletter/unsubscribe', [
            // O proprio endereco assinado, para o botao fazer o POST.
            'action' => $request->getRequestUri(),
            'done' => $done,
        ])->withViewData(['seo' => Seo::make(path: '/', title: trans('store.newsletter.unsubscribe_title'), index: false)])
            ->toResponse($request));
    }

    private function private(Response $response): Response
    {
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
