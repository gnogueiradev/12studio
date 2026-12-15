<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\PrivacyEmailRequest;
use App\Marketing\ContactPrivacy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;

/**
 * O pedido RGPD por email, no ecra de Clientes: exportar e apagar para um
 * email qualquer, seja ou nao um Contacto (quem so tem um carrinho com email,
 * esta na lista "em breve" ou so tem encomendas por pagar). Corre o mesmo
 * `ContactPrivacy` do menu da ficha, que ja regista quem exportou e apagou
 * (so o hash do email). Rotas so do dono, com a password confirmada, e o email
 * vai no corpo do POST.
 */
class PrivacyRequestController extends Controller
{
    public function __construct(private readonly ContactPrivacy $privacy) {}

    /** O mesmo ficheiro JSON do `Marketing\ContactController::export`: o nome leva a data, nunca o email. */
    public function export(PrivacyEmailRequest $request): JsonResponse
    {
        $filename = 'contacto-'.now()->format('Y-m-d').'.json';

        return response()->json(
            $this->privacy->export((string) $request->validated('email')),
            200,
            [
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'no-store, private',
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Apaga os dados de marketing do email. Pode correr duas vezes; um email
     * da equipa e recusado pelo `ContactPrivacy` (erro em `email`).
     */
    public function erase(PrivacyEmailRequest $request): RedirectResponse
    {
        $this->privacy->erase((string) $request->validated('email'));

        $this->toast('Dados apagados. As encomendas ficam.');

        return to_route('admin.clientes.index');
    }
}
