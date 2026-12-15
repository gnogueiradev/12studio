<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\AutomationRun;
use App\Models\ReminderOptOut;
use App\Store\Seo;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Nao quero mais lembretes", pelo link do email `reminder`
 * (`OptOutLink::forReminder`): so os lembretes do carrinho, nada mais.
 *
 * Como a saida das ofertas, o mesmo endereco assinado serve o GET (a pagina
 * com o botao: os leitores de email abrem os links sozinhos, por isso abrir
 * nao recusa) e o POST (o botao, ou a recusa de um clique do RFC 8058, sem
 * sessao nem CSRF). Fora da porta das compras: com a loja desligada, recusar
 * continua a funcionar.
 */
class ReminderOptOutController extends Controller
{
    public function show(Request $request, AutomationRun $run): Response
    {
        return $this->page($request, ReminderOptOut::blocks($run->email));
    }

    public function store(Request $request, AutomationRun $run): Response
    {
        ReminderOptOut::add($run->email);

        return $this->page($request, true);
    }

    private function page(Request $request, bool $done): Response
    {
        $response = Inertia::render('store/reminders-unsubscribe', [
            // O proprio endereco assinado, para o botao fazer o POST.
            'action' => $request->getRequestUri(),
            'done' => $done,
        ])->withViewData(['seo' => Seo::make(path: '/', title: trans('store.reminders.unsubscribe_title'), index: false)])
            ->toResponse($request);

        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
        $response->headers->set('Referrer-Policy', 'no-referrer');

        return $response;
    }
}
