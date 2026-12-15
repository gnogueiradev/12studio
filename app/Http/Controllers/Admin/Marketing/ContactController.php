<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Http\Controllers\Admin\PersonController;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Marketing\ContactKey;
use App\Marketing\ContactPrivacy;
use App\Marketing\Contacts;
use App\Support\QueryText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Os enderecos antigos dos Contactos (a lista e a ficha seguem para os
 * Clientes) e os direitos do RGPD por email: exportar e apagar os dados de
 * marketing. A pessoa vai por uma `ContactKey`, nunca pelo email no URL.
 */
class ContactController extends Controller
{
    public function __construct(
        private readonly Contacts $contacts,
        private readonly ContactPrivacy $privacy,
    ) {}

    /**
     * Os Contactos passaram para os Clientes: o endereco antigo (e os filtros
     * que alguem tenha guardado) segue para a lista nova, com os nomes novos.
     * Um valor que nao seja `1` ou `0` fica de fora.
     */
    public function index(Request $request): RedirectResponse
    {
        $query = [];

        $q = trim(QueryText::query($request, 'q', ''));

        if ($q !== '') {
            $query['search'] = $q;
        }

        foreach (['subscribed' => 'newsletter', 'in_customer_base' => 'base', 'suppressed' => 'suprimido'] as $old => $new) {
            $value = trim(QueryText::query($request, $old, ''));

            if (in_array($value, ['1', '0'], true)) {
                $query[$new] = $value;
            }
        }

        return redirect()->route('admin.clientes.index', $query, 301);
    }

    /**
     * A ficha dos Contactos passou para a ficha unica dos Clientes: o
     * endereco antigo segue (301) para a da conta ou para a da chave.
     */
    public function show(string $key): RedirectResponse
    {
        return redirect()->to(PersonController::urlForEmail(ContactKey::decode($key)), 301);
    }

    /**
     * Tudo o que o CRM guarda sobre o contacto, num ficheiro JSON para
     * descarregar. O nome do ficheiro leva a data, nunca o email.
     */
    public function export(string $key): JsonResponse
    {
        $email = ContactKey::decode($key);

        abort_if($this->contacts->find($email) === null, 404);

        $filename = 'contacto-'.now()->format('Y-m-d').'.json';

        return response()->json(
            $this->privacy->export($email),
            200,
            [
                'Content-Disposition' => 'attachment; filename="'.$filename.'"',
                'Cache-Control' => 'no-store, private',
            ],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );
    }

    /**
     * Apaga os dados de marketing (so o dono, com a password confirmada ha
     * pouco: ver as rotas). Nao procura o contacto primeiro: apagar duas
     * vezes nao faz mal, e a segunda ja nao o encontrava. A equipa e recusada
     * pelo `ContactPrivacy`, com o erro em `email`.
     */
    public function destroy(AdminActionRequest $request, string $key): RedirectResponse
    {
        $this->privacy->erase(ContactKey::decode($key));

        $this->toast('Dados de marketing apagados. As encomendas ficam.');

        return to_route('admin.clientes.index');
    }
}
