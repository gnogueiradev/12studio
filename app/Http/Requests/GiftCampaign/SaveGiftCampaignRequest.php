<?php

namespace App\Http\Requests\GiftCampaign;

use App\Gifts\GiftCampaignService;
use App\Http\Requests\AdminFormRequest;
use App\Models\GiftCampaign;
use App\Models\Variant;
use App\Support\LisbonTime;
use App\Support\Money;
use Closure;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Criar ou editar uma campanha de brinde. O backoffice e o MCP (pelo
 * FormRequestRunner) passam por aqui: as regras vivem num so sitio.
 *
 * Datas em hora de Lisboa ("Y-m-d H:i"); minimos em euros ("40,00").
 * `is_active` e opcional: sem ele, a campanha fica como estava (nova: desligada).
 */
class SaveGiftCampaignRequest extends AdminFormRequest
{
    public const MAX_TIERS = 5;

    public const MAX_VARIANTS_PER_TIER = 12;

    protected function prepareForValidation(): void
    {
        // O datetime-local do browser manda "2027-01-10T00:00".
        foreach (['starts_at', 'ends_at'] as $field) {
            if (is_string($this->input($field))) {
                $this->merge([$field => str_replace('T', ' ', trim($this->input($field)))]);
            }
        }

        $tiers = $this->input('tiers');

        if (is_array($tiers)) {
            $this->merge([
                'tiers' => array_map(fn (mixed $tier): mixed => is_array($tier) && is_scalar($tier['min'] ?? null)
                    ? [...$tier, 'min' => str_replace(',', '.', trim((string) $tier['min']))]
                    : $tier, $tiers),
            ]);
        }
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'starts_at' => ['required', 'date_format:Y-m-d H:i'],
            'ends_at' => ['required', 'date_format:Y-m-d H:i', 'after:starts_at'],
            'is_active' => ['sometimes', 'boolean'],
            'tiers' => ['required', 'array', 'min:1', 'max:'.self::MAX_TIERS],
            'tiers.*' => ['required', 'array'],
            // So euros com ate 2 casas: o `numeric` aceita expoentes ("1e2") que
            // o Money le doutra maneira, ate dar um minimo negativo.
            'tiers.*.min' => ['required', 'numeric', 'regex:/^\d{1,5}(\.\d{1,2})?$/', 'min:0.01', 'max:99999.99'],
            'tiers.*.variant_ids' => ['required', 'array', 'min:1', 'max:'.self::MAX_VARIANTS_PER_TIER],
            // Sem `distinct`: com dois `*` compara entre escaloes, e a mesma
            // peca pode estar em dois. As repetidas no mesmo escalao saem no
            // GiftCampaignService.
            'tiers.*.variant_ids.*' => ['required', 'integer', $this->variantRule()],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                $mins = array_map(
                    fn (array $tier): int => Money::fromDecimal((string) $tier['min']),
                    (array) $this->input('tiers'),
                );

                if (count($mins) !== count(array_unique($mins))) {
                    $validator->errors()->add('tiers', 'Cada escalão tem de ter um valor mínimo diferente.');

                    return;
                }

                $campaign = $this->campaign();

                if (! $this->boolean('is_active', $campaign->is_active ?? false)) {
                    return;
                }

                $service = app(GiftCampaignService::class);
                $other = $service->overlapping(
                    LisbonTime::parse((string) $this->input('starts_at')),
                    LisbonTime::parse((string) $this->input('ends_at')),
                    $campaign?->id,
                );

                if ($other !== null) {
                    $validator->errors()->add('is_active', GiftCampaignService::overlapMessage($other));
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ends_at.after' => 'O fim tem de ser depois do início.',
            'starts_at.date_format' => 'O início tem de vir como "AAAA-MM-DD HH:MM", em hora de Lisboa.',
            'ends_at.date_format' => 'O fim tem de vir como "AAAA-MM-DD HH:MM", em hora de Lisboa.',
            'tiers.required' => 'Uma campanha precisa de pelo menos um escalão.',
            'tiers.max' => 'Uma campanha tem no máximo '.self::MAX_TIERS.' escalões.',
            'tiers.*.min.min' => 'O valor mínimo de um escalão tem de ser maior que zero.',
            'tiers.*.variant_ids.required' => 'Cada escalão precisa de pelo menos um brinde.',
            'tiers.*.variant_ids.max' => 'Cada escalão tem no máximo '.self::MAX_VARIANTS_PER_TIER.' brindes à escolha.',
        ];
    }

    /**
     * Os campos validados na forma que o GiftCampaignService::save recebe.
     * Sem `is_active` quando nao veio: a campanha fica como estava.
     *
     * @return array{name: string, starts_at: string, ends_at: string, is_active?: bool, tiers: list<array{min: string, variant_ids: list<int>}>}
     */
    public function campaignData(): array
    {
        $validated = $this->validated();
        $tiers = [];

        foreach ((array) $validated['tiers'] as $tier) {
            $ids = [];

            foreach ((array) $tier['variant_ids'] as $id) {
                $ids[] = (int) $id;
            }

            $tiers[] = ['min' => (string) $tier['min'], 'variant_ids' => $ids];
        }

        $data = [
            'name' => (string) $validated['name'],
            'starts_at' => (string) $validated['starts_at'],
            'ends_at' => (string) $validated['ends_at'],
            'tiers' => $tiers,
        ];

        if (array_key_exists('is_active', $validated)) {
            $data['is_active'] = (bool) $validated['is_active'];
        }

        return $data;
    }

    /** A variante existe e nao esta arquivada (nem ela, nem o produto). */
    private function variantRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            // O `integer` e o `max` ja recusam: sem isto, cada elemento de uma
            // lista enorme ia a BD, e um array acabava numa string (500).
            $siblings = $this->input(Str::beforeLast($attribute, '.'));

            $isId = is_int($value) || (is_string($value) && ctype_digit($value));

            if (! $isId || ! is_array($siblings) || count($siblings) > self::MAX_VARIANTS_PER_TIER) {
                return;
            }

            $variant = Variant::query()->with('product')->find((int) $value);

            // Um produto apagado (product_delete) continua na relacao: conta como inexistente.
            if ($variant === null || $variant->product->trashed()) {
                $fail("A variante {$value} não existe.");

                return;
            }

            if (! $variant->active || $variant->product->status === 'archived') {
                $fail("A variante {$value} está arquivada.");
            }
        };
    }

    private function campaign(): ?GiftCampaign
    {
        $campaign = $this->route('giftCampaign');

        return $campaign instanceof GiftCampaign ? $campaign : null;
    }
}
