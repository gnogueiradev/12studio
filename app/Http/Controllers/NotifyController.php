<?php

namespace App\Http\Controllers;

use App\Email\Locale\MailLocale;
use App\Http\Requests\Notify\StoreNotifyRequest;
use App\Models\NotifySubscription;
use Illuminate\Http\RedirectResponse;

class NotifyController extends Controller
{
    /**
     * Guarda o email deixado na landing "em breve".
     *
     * firstOrCreate e nao create: um segundo envio do mesmo email nao pode
     * rebentar contra o indice unico, nem responder "este email ja esta
     * registado" — isso transformava a landing num oraculo de quem subscreveu.
     * Repetir e silenciosamente idempotente.
     *
     * A lingua e a do pedido: esta landing nao tem prefixo de idioma (nao passa
     * pelo SetStoreLocale), por isso e a de omissao do site, e e a mesma que
     * a pagina mostrou.
     */
    public function __invoke(StoreNotifyRequest $request): RedirectResponse
    {
        $locale = MailLocale::storable(app()->getLocale());

        $subscription = NotifySubscription::firstOrCreate(
            ['email' => $request->validated('email')],
            ['locale' => $locale],
        );

        // Quem volta a deixar o email fica com a lingua de agora.
        if ($locale !== null && $subscription->locale !== $locale) {
            $subscription->forceFill(['locale' => $locale])->save();
        }

        return back();
    }
}
