<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Http\Requests\Marketing\StoreContactNoteRequest;
use App\Marketing\ContactKey;
use App\Marketing\Contacts;
use App\Models\ContactNote;
use Illuminate\Http\RedirectResponse;

/**
 * As notas da equipa na ficha de um contacto. Presas ao email (o contacto nao
 * tem tabela), que sai sempre da chave da rota.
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

        return to_route('admin.marketing.contacts.show', $key);
    }

    /**
     * Qualquer admin apaga qualquer nota, mas so pela ficha do contacto a que
     * pertence: uma nota de outro email e um 404.
     */
    public function destroy(AdminActionRequest $request, string $key, ContactNote $note): RedirectResponse
    {
        abort_if($note->email !== ContactKey::decode($key), 404);

        $note->delete();

        $this->toast('Nota apagada.');

        return to_route('admin.marketing.contacts.show', $key);
    }
}
