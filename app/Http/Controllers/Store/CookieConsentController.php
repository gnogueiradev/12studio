<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Store\CookieConsent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Guarda a escolha do aviso de cookies, do painel "Definições de cookies" ou
 * do botao "Permitir sempre" de um video. Responde em JSON (o aviso chama-o
 * por fetch, sem mudar de pagina) com o estado novo e o cookie.
 */
class CookieConsentController extends Controller
{
    public function __invoke(Request $request, CookieConsent $consent): JsonResponse
    {
        $data = $request->validate([
            'categories' => ['present', 'array', 'max:10'],
            'categories.*' => ['string', 'distinct', Rule::in($consent->offered())],
            'action' => ['required', 'string', Rule::in(CookieConsent::ACTIONS)],
        ]);

        /** @var list<string> $categories */
        $categories = array_values($data['categories']);
        $cookie = $consent->save($request, $categories, (string) $data['action']);
        $offered = $consent->offered();

        return response()
            ->json(['decided' => true, 'categories' => array_values(array_intersect($categories, $offered)), 'offered' => $offered])
            ->withCookie($cookie);
    }
}
