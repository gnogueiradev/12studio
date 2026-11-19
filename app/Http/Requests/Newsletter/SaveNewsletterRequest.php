<?php

namespace App\Http\Requests\Newsletter;

use App\Http\Requests\AdminFormRequest;
use App\Models\Newsletter;
use App\Newsletter\NewsletterSections;

class SaveNewsletterRequest extends AdminFormRequest
{
    /**
     * So um admin, e so enquanto a newsletter e rascunho: depois de sair (ou
     * a meio de sair) fica como foi enviada.
     */
    public function authorize(): bool
    {
        $newsletter = $this->route('newsletter');

        return parent::authorize()
            && (! $newsletter instanceof Newsletter || $newsletter->isEditable());
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:150'],
            'preheader' => ['nullable', 'string', 'max:150'],
            'sections' => ['present', 'array'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function attributesForModel(): array
    {
        $preheader = trim((string) $this->validated('preheader'));

        return [
            'subject' => trim((string) $this->validated('subject')),
            'preheader' => $preheader === '' ? null : $preheader,
            // Lanca a ValidationException com o caminho do campo.
            'sections' => NewsletterSections::clean((array) $this->validated('sections')),
        ];
    }
}
