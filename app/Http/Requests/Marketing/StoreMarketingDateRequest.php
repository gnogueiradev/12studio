<?php

namespace App\Http\Requests\Marketing;

use App\Http\Requests\AdminFormRequest;
use App\Models\MarketingDate;
use Illuminate\Validation\Validator;

/**
 * Uma data do dono no calendario de marketing: repete-se todos os anos, por
 * isso so leva o mes e o dia. O 29/2 vale (existe nos anos bissextos).
 */
class StoreMarketingDateRequest extends AdminFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:80'],
            'month' => ['required', 'integer', 'between:1,12'],
            'day' => ['required', 'integer', 'between:1,31'],
            'lead_days' => ['required', 'integer', 'between:0,'.MarketingDate::MAX_LEAD_DAYS],
            'subject' => ['nullable', 'string', 'max:150'],
        ];
    }

    /** @return array<int, callable(Validator): void> */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $data = $validator->getData();

                // Um ano bissexto, para o 29/2 passar e o 31/4 nao.
                if (! $validator->errors()->hasAny(['month', 'day']) && ! checkdate((int) $data['month'], (int) $data['day'], 2024)) {
                    $validator->errors()->add('day', 'Esse dia não existe nesse mês.');
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'month' => 'mês',
            'day' => 'dia',
            'lead_days' => 'antecedência',
            'subject' => 'assunto',
        ];
    }
}
