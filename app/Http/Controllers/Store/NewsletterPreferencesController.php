<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\NewsletterSubscription;
use App\Newsletter\NewsletterTopics;
use App\Newsletter\Subscriptions;
use App\Store\Seo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * O centro de preferencias da newsletter, pelo link do rodape dos emails: a
 * pessoa escolhe os temas ou sai de tudo.
 *
 * Como o "sair": sem sessao nem CSRF (fica de fora no bootstrap/app.php) e
 * guardado pela assinatura, que prova o email. Fora da porta das compras. O
 * GET so mostra a pagina; quem grava e o POST, que responde com a propria
 * pagina. Sai sem indexar e sem Referer, e o email so aparece mascarado.
 */
class NewsletterPreferencesController extends Controller
{
    public function __construct(
        private Subscriptions $subscriptions,
    ) {}

    public function show(Request $request, NewsletterSubscription $subscription): Response
    {
        return $this->page($request, $subscription, saved: false);
    }

    public function store(Request $request, NewsletterSubscription $subscription): Response
    {
        $data = $request->validate([
            'topics' => ['nullable', 'array'],
            'topics.*' => ['string'],
            'leave_all' => ['nullable', 'boolean'],
        ]);

        if ($request->boolean('leave_all')) {
            $this->subscriptions->unsubscribeEverything($subscription);
        } else {
            // Sem nenhum tema, sai (o updateTopics trata disso).
            $this->subscriptions->updateTopics($subscription, (array) ($data['topics'] ?? []));
        }

        return $this->page($request, $subscription->refresh(), saved: true);
    }

    private function page(Request $request, NewsletterSubscription $subscription, bool $saved): Response
    {
        $response = Inertia::render('store/newsletter/preferences', [
            // O proprio endereco assinado, para os botoes fazerem o POST.
            'action' => $request->getRequestUri(),
            'email' => $this->mask($subscription->email),
            'topics' => $subscription->status === NewsletterSubscription::STATUS_CONFIRMED ? $subscription->topicList() : [],
            'allTopics' => NewsletterTopics::ALL,
            'status' => $subscription->status,
            'saved' => $saved,
        ])->withViewData(['seo' => Seo::make(path: '/', title: trans('store.newsletter.preferences.title'), index: false)])
            ->toResponse($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }

    /** "ana@exemplo.pt" fica "a***@exemplo.pt". */
    private function mask(string $email): string
    {
        return Str::substr($email, 0, 1).'***@'.Str::after($email, '@');
    }
}
