<?php

namespace App\Http\Requests\Setting;

use App\Models\Media;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * O logotipo, a partir das Definicoes. E o mesmo do tema da montra (vai para
 * a montra, o backoffice e os emails), por isso so o dono — como o Tema.
 */
class UpdateLogoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isOwner() ?? false;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'logo' => ['nullable', 'integer', Rule::exists(Media::class, 'id')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'logo' => 'logotipo',
        ];
    }
}
