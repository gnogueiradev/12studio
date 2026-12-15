<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Http\Controllers\Admin\PersonController;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Http\Requests\Marketing\StoreContactNoteRequest;
use App\Marketing\ContactKey;
use App\Marketing\Contacts;
use App\Models\ContactNote;
use Illuminate\Http\RedirectResponse;

/**
 * As notas da equipa na ficha de uma pessoa. Presas ao email (o contacto nao
 * tem tabela), que sai sempre da chave da rota; voltam a ficha da pessoa.
 */
class ContactNoteController extends Controller
{
    public function __construct(private readonly Contacts $contacts) {}

    public function store(StoreContactNoteRequest $request, string $key): RedirectResponse
    {
        $email = ContactKey::decode($key);

        // Uma chave valida de quem ja nao e contacto (passou a equipa, por
        // exemplo) nao ganha notas soltas.
        abort_if($this->contacts->find($email) === null, 404);

        ContactNote::query()->create([
            'email' => $email,
            'user_id' => $request->user()?->id,
            'body' => (string) $request->validated('body'),
        ]);

        $this->toast('Nota adicionada.');

        return redirect()->to(PersonController::urlForEmail($email));
    }

    /**
     * Qualquer admin apaga qualquer nota, mas so pela chave do email a que
     * pertence: uma nota de outro email e um 404.
     */
    public function destroy(AdminActionRequest $request, string $key, ContactNote $note): RedirectResponse
    {
        $email = ContactKey::decode($key);

        abort_if($note->email !== $email, 404);

        $note->delete();

        $this->toast('Nota apagada.');

        return redirect()->to(PersonController::urlForEmail($email));
    }
}
