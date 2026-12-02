<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\NewsletterSignupRequest;
use App\Models\NewsletterSubscription;
use App\Newsletter\Subscriptions;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * "Newsletter" no rodape da montra: o email por provar fica `pending` e
 * recebe o link (Subscriptions::request). A resposta e sempre a mesma, seja o
 * email novo, por confirmar, ja confirmado ou de um robo, e nunca leva o
 * endereco: nao diz quem esta inscrito.
 */
class NewsletterSignupController extends Controller
{
    public function __construct(private readonly Subscriptions $subscriptions) {}

    public function __invoke(NewsletterSignupRequest $request): RedirectResponse
    {
        $email = $request->isSpam() ? null : $request->email();

        if ($email !== null) {
            $this->subscriptions->request($email, NewsletterSubscription::SOURCE_FOOTER, locale: app()->getLocale());
        }

        Inertia::flash('newsletter', ['signup_done' => trans('store.newsletter.signup_done')]);

        return back();
    }
}
