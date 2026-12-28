<?php

namespace App\Mcp\Tools\Read;

use App\Http\Requests\Setting\UpdatePricingSettingsRequest;
use App\Mcp\Tools\StudioTool;
use App\Models\User;
use App\Services\PricingSettings;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('pricing_settings_get')]
#[Title('Ver as definições de preço')]
#[Description('As definições da calculadora de preços, as mesmas do backoffice (Definições → Preços e produção): o lucro por hora de impressora de cada nível (Mínimo, Recomendado, Premium), as margens, a revenda, o valor do trabalho, a eletricidade, a taxa de falhas, os orçamentos e as horas de impressão por dia. Cada uma vem com o nome do campo (a chave, que pricing_settings_save pede), a descrição ("label"), o valor atual ("value") e a unidade ("unit"). O custo de cada impressora não é daqui: é do printers_list.')]
#[IsReadOnly]
#[IsIdempotent]
class PricingSettingsGetTool extends StudioTool
{
    public function __construct(
        private PricingSettings $settings,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $labels = (new UpdatePricingSettingsRequest)->attributes();

        return Response::structured([
            'settings' => collect($this->settings->toForm())
                ->map(fn (int|string $value, string $field): array => [
                    'label' => $labels[$field] ?? $field,
                    'value' => $value,
                    'unit' => self::unit($field),
                ])
                ->all(),
        ]);
    }

    /** A unidade le-se no nome do campo; o que sobra e dinheiro. */
    private static function unit(string $field): string
    {
        return match (true) {
            $field === 'electricity_price' => '€/kWh',
            $field === 'print_hours_per_day' => 'h/dia',
            Str::contains($field, 'percent') => '%',
            Str::contains($field, 'minutes') => 'min',
            Str::endsWith($field, ['_rate', '_per_hour']) => '€/h',
            default => '€',
        };
    }
}
