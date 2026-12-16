<?php

namespace App\Http\Requests\Translation;

use App\Http\Requests\AdminFormRequest;
use App\Services\TranslationService;
use Closure;

/**
 * Um produto noutro idioma, pelo separador "Traduções" do formulário. A
 * descricao e sanitizada pelo TranslationService (o mesmo perfil do
 * portugues).
 */
class ProductTranslationRequest extends AdminFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $limits = TranslationService::LIMITS;

        return [
            'name' => ['nullable', 'string', 'max:'.$limits['name']],
            'description' => ['nullable', 'string', 'max:'.$limits['description']],
            'seo_title' => ['nullable', 'string', 'max:'.$limits['seo_title']],
            'seo_description' => ['nullable', 'string', 'max:'.$limits['seo_description']],
            'personalization' => ['nullable', 'array'],
            'personalization.*' => ['nullable', 'string', 'max:60'],
            // chave do campo => [value da opcao => rotulo]; o value pode ter
            // pontos, por isso valida-se a mao em vez de `*.*`.
            'personalization_options' => ['nullable', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                foreach ((array) $value as $labels) {
                    foreach (is_array($labels) ? $labels : [] as $label) {
                        if ($label !== null && (! is_string($label) || mb_strlen($label) > 60)) {
                            $fail('Cada tradução de opção tem de ter no máximo 60 caracteres.');

                            return;
                        }
                    }
                }
            }],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'description' => 'descrição',
            'seo_title' => 'título para motores de busca',
            'seo_description' => 'descrição para motores de busca',
        ];
    }
}
