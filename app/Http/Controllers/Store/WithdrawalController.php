<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Http\Requests\Conversation\WithdrawalRequest;
use App\Services\ConversationService;
use App\Support\LocalizedUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O direito de livre resolucao, em linha e sem conta (Diretiva (UE)
 * 2023/2673): a pessoa preenche, confirma, e recebe por email uma copia da
 * declaracao com a data e a hora. Do lado da loja e uma conversa (tipo
 * `withdrawal`).
 *
 * Nada muda na encomenda e nada se reembolsa aqui: quem decide e a loja. E a
 * resposta e a mesma exista ou nao a encomenda, para ninguem descobrir
 * numeros de encomendas por tentativas.
 */
class WithdrawalController extends Controller
{
    public function __construct(
        private ConversationService $conversations,
    ) {}

    public function show(): Response
    {
        return Inertia::render('store/withdrawal');
    }

    public function store(WithdrawalRequest $request): RedirectResponse
    {
        $declaration = $request->declaration();

        [$conversation, $token] = $this->conversations->open([
            'type' => 'withdrawal',
            'name' => $declaration['name'],
            'email' => $declaration['email'],
            'locale' => app()->getLocale(),
            'message' => trans('store.withdrawal.statement')."\n\n"
                .trans('store.withdrawal.order_number').': '.$declaration['order_number']."\n"
                .trans('store.withdrawal.items').': '.$declaration['items'],
            'details' => [
                'order_number' => $declaration['order_number'],
                'items' => $declaration['items'],
            ],
        ], ip: $request->ip());

        Log::info('Declaracao de livre resolucao recebida.', ['conversation_id' => $conversation->id]);

        Inertia::flash('conversation', ['url' => LocalizedUrl::path('/conversa/'.$token)]);

        return back();
    }
}
