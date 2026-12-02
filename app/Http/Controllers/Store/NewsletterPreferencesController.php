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
 * pagina. Quem esta `pending` ou saiu nao volta so por este link: recebe o
 * email de confirmacao. Uma confirmada muda os temas nos dois sentidos (tira
 * e junta). Sai sem indexar e sem Referer, e o email so aparece mascarado.
 */
class NewsletterPreferencesController extends Controller
{
    private const SAVED = 'saved';

    private const LEFT_NEWSLETTER = 'left_newsletter';

    private const LEFT_ALL = 'left_all';

    private const CONFIRMATION_SENT = 'confirmation_sent';

    public function __construct(
        private Subscriptions $subscriptions,
    ) {}

    public function show(Request $request, NewsletterSubscription $subscription): Response
    {
        return $this->page($request, $subscription, outcome: null);
    }

    public function store(Request $request, NewsletterSubscription $subscription): Response
    {
        $data = $request->validate([
            'topics' => ['nullable', 'array'],
            'topics.*' => ['string'],
            'leave_all' => ['nullable', 'boolean'],
        ]);

        $topics = NewsletterTopics::normalize((array) ($data['topics'] ?? []));

        if ($request->boolean('leave_all')) {
            $this->subscriptions->unsubscribeEverything($subscription);
            $outcome = self::LEFT_ALL;
        } elseif ($subscription->status === NewsletterSubscription::STATUS_CONFIRMED) {
            // Uma confirmada muda os temas nos dois sentidos: tira e tambem
            // junta temas novos. Sem nenhum, sai (o updateTopics trata disso).
            $this->subscriptions->updateTopics($subscription, $topics);
            $outcome = $topics === [] ? self::LEFT_NEWSLETTER : self::SAVED;
        } elseif ($topics === []) {
            // Quem esta `pending` ou saiu e nao escolhe nada: nada a fazer.
            $outcome = self::LEFT_NEWSLETTER;
        } else {
            // O link assinado nao expira nem leva CSRF: nunca cria nem faz
            // renascer um consentimento. Quem volta a escolher temas recebe o
            // email de confirmacao (dupla confirmacao), com os temas
            // escolhidos. A fonte e a desta pagina, e nao a guardada: quem
            // veio da lista de espera recebia o convite "A loja abriu".
            $this->subscriptions->request($subscription->email, NewsletterSubscription::SOURCE_PREFERENCES, null, $topics);
            $outcome = self::CONFIRMATION_SENT;
        }

        return $this->page($request, $subscription->refresh(), outcome: $outcome);
    }

    private function page(Request $request, NewsletterSubscription $subscription, ?string $outcome): Response
    {
        $response = Inertia::render('store/newsletter/preferences', [
            // O proprio endereco assinado, para os botoes fazerem o POST.
            'action' => $request->getRequestUri(),
            'email' => $this->mask($subscription->email),
            'topics' => $subscription->status === NewsletterSubscription::STATUS_CONFIRMED ? $subscription->topicList() : [],
            'allTopics' => NewsletterTopics::ALL,
            // O que o POST fez (a pagina escolhe o texto); null ao abrir.
            'outcome' => $outcome,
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
