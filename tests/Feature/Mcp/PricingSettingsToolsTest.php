<?php

namespace Tests\Feature\Mcp;

use App\Mcp\Servers\StudioServer;
use App\Mcp\Tools\Read\PricingSettingsGetTool;
use App\Mcp\Tools\Write\PricingSettingsSaveTool;
use App\Models\McpActivity;
use App\Models\Setting;
use App\Models\User;
use App\Models\Variant;
use App\Services\PricingSettings;
use App\Services\SettingService;
use Illuminate\Cache\Events\KeyForgotten;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Mcp\Server\Testing\PendingTestResponse;
use Laravel\Mcp\Server\Testing\TestResponse;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * As definicoes da calculadora pelo MCP: `pricing_settings_get` e o
 * `pricing_settings_save` em dois passos.
 */
class PricingSettingsToolsTest extends TestCase
{
    use RefreshDatabase;

    private const HOURLY = [
        'tier_minimum_profit_per_hour' => '1,00',
        'tier_recommended_profit_per_hour' => '1.30',
        'tier_premium_profit_per_hour' => 1.7,
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function writer(?User $as = null): PendingTestResponse
    {
        $as ??= $this->admin;
        Passport::actingAs($as, ['mcp:read', 'mcp:write']);

        return StudioServer::actingAs($as);
    }

    /** Cada pedido real comeca sem a cache de definicoes do anterior. */
    private function settings(): PricingSettings
    {
        $this->app->forgetScopedInstances();

        return app(PricingSettings::class);
    }

    /** @param  array<string, mixed>  $fields */
    private function ask(array $fields, ?User $as = null): string
    {
        $token = null;

        $this->writer($as)->tool(PricingSettingsSaveTool::class, ['fields' => $fields])
            ->assertOk()
            ->assertStructuredContent(function (AssertableJson $json) use (&$token): void {
                $token = $json->toArray()['confirmacao'] ?? null;
                $json->has('message')->has('changes')->has('expira_em')->etc();
            });

        $this->assertIsString($token);

        return $token;
    }

    public function test_get_shows_every_setting_of_the_form_with_label_and_unit(): void
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        StudioServer::actingAs($this->admin)->tool(PricingSettingsGetTool::class)
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->has('settings', count($this->settings()->toForm()))
                ->where('settings.tier_recommended_profit_per_hour', [
                    'label' => 'lucro por hora do Recomendado',
                    'value' => '1.90',
                    'unit' => '€/h',
                ])
                ->where('settings.electricity_price.unit', '€/kWh')
                ->where('settings.wholesale_margin_percent.unit', '%')
                ->where('settings.channel_percentage_fee.unit', '%')
                ->where('settings.channel_fixed_fee.unit', '€')
                ->where('settings.active_labor_minutes.unit', 'min')
                ->where('settings.print_hours_per_day.unit', 'h/dia'));
    }

    public function test_save_asks_first_and_only_saves_with_the_confirmation(): void
    {
        $token = $this->ask(self::HOURLY);

        $this->assertSame(0, Setting::query()->where('key', 'like', 'pricing.%')->count(), 'o primeiro passo nao grava');

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $token])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('changes.tier_minimum_profit_per_hour', ['label' => 'lucro por hora do Mínimo', 'before' => '1.40', 'after' => '1.00'])
                ->where('changes.tier_recommended_profit_per_hour.after', '1.30')
                ->where('changes.tier_premium_profit_per_hour.after', '1.70')
                ->has('changes', 3)
                ->etc());

        $settings = $this->settings();
        $this->assertSame(1_000_000, $settings->tierProfitMicrosPerHour('minimum'));
        $this->assertSame(1_300_000, $settings->tierProfitMicrosPerHour('recommended'));
        $this->assertSame(1_700_000, $settings->tierProfitMicrosPerHour('premium'));

        $activity = McpActivity::query()->where('tool', 'pricing_settings_save')->latest('id')->firstOrFail();
        $this->assertSame('1.40', $activity->changes['before']['tier_minimum_profit_per_hour']);
        $this->assertSame('1.00', $activity->changes['after']['tier_minimum_profit_per_hour']);
    }

    /** O que nao se pediu nao se grava: continua a vir do config. */
    public function test_only_the_changed_keys_are_written(): void
    {
        $fields = ['tier_minimum_profit_per_hour' => '1.00', 'labor_rate' => '8'];
        $token = $this->ask($fields);

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => $fields, 'confirmacao' => $token])->assertOk();

        $this->assertSame(
            ['pricing.tier_minimum_profit_micros_per_hour'],
            Setting::query()->where('key', 'like', 'pricing.%')->pluck('key')->all(),
        );
    }

    public function test_saved_prices_do_not_move(): void
    {
        $variant = Variant::factory()->create(['price_cents' => 1099, 'wholesale_price_cents' => 599]);
        $token = $this->ask(self::HOURLY);

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $token])->assertOk();

        $variant->refresh();
        $this->assertSame(1099, $variant->price_cents);
        $this->assertSame(599, $variant->wholesale_price_cents);
    }

    public function test_the_confirmation_only_covers_the_exact_request_account_and_use(): void
    {
        $token = $this->ask(self::HOURLY);
        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => ['tier_minimum_profit_per_hour' => '0.10'], 'confirmacao' => $token])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);

        // Gastou-se ao falhar: nem o pedido certo passa ja.
        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $token])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);

        $token = $this->ask(self::HOURLY);
        $this->writer(User::factory()->admin()->create())
            ->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $token])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(1_400_000, $this->settings()->tierProfitMicrosPerHour('minimum'));
    }

    /** O dono disse que sim a um "antes" que ja nao e o que la esta. */
    public function test_a_change_in_the_backoffice_meanwhile_voids_the_confirmation(): void
    {
        $token = $this->ask(self::HOURLY);

        app(SettingService::class)->set(PricingSettings::KEY_LABOR_RATE_MICROS_PER_HOUR, 12_000_000);
        $this->app->forgetScopedInstances();

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $token])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);

        $this->assertSame(1_400_000, $this->settings()->tierProfitMicrosPerHour('minimum'));
    }

    /**
     * @param  array<mixed>  $fields
     */
    #[DataProvider('refusedFields')]
    public function test_bad_fields_are_refused(array $fields, string $message): void
    {
        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => $fields])
            ->assertHasErrors()
            ->assertSee($message);

        $this->assertSame(0, Setting::query()->where('key', 'like', 'pricing.%')->count());
    }

    /** @return array<string, array{0: array<mixed>, 1: string}> */
    public static function refusedFields(): array
    {
        return [
            'nada' => [[], 'Não há nada para gravar'],
            'um campo que nao existe' => [['lucro' => '1'], 'lucro'],
            'uma lista em vez de campos' => [['1.00'], 'não existem'],
            'as regras do backoffice' => [['wholesale_margin_percent' => '100'], 'margem de revenda'],
            'negativo' => [['tier_minimum_profit_per_hour' => '-1'], 'lucro por hora do Mínimo'],
            'vazio' => [['tier_minimum_profit_per_hour' => null], 'lucro por hora do Mínimo'],
            'uma lista dentro do campo' => [['labor_rate' => ['1']], 'valor do meu trabalho'],
            // O que se mostra ao dono tem de ser o que se grava.
            'casas a mais' => [['tier_minimum_profit_per_hour' => '1.005'], '2 casas decimais'],
            'notacao cientifica' => [['tier_minimum_profit_per_hour' => '1e2'], '2 casas decimais'],
        ];
    }

    public function test_the_same_values_are_not_a_change_and_get_no_confirmation(): void
    {
        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => ['tier_minimum_profit_per_hour' => '1,4', 'active_labor_minutes' => '5']])
            ->assertOk()
            ->assertStructuredContent(fn (AssertableJson $json) => $json
                ->where('changes', [])
                ->missing('confirmacao')
                ->etc());
    }

    /**
     * O dono aprova por este texto: so pode prometer o que o campo faz.
     *
     * @param  array<string, mixed>  $fields
     */
    #[DataProvider('effects')]
    public function test_the_message_says_what_each_field_really_does(array $fields, string $says, ?string $silentAbout): void
    {
        $token = null;
        $check = function (AssertableJson $json) use ($says, $silentAbout, &$token): void {
            $token ??= $json->toArray()['confirmacao'] ?? null;
            $message = $json->toArray()['message'];
            $this->assertStringContainsString($says, $message);

            if ($silentAbout !== null) {
                $this->assertStringNotContainsString($silentAbout, $message);
            }

            $json->etc();
        };

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => $fields])->assertOk()->assertStructuredContent($check);
        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => $fields, 'confirmacao' => $token])->assertOk()->assertStructuredContent($check);
    }

    /** @return array<string, array{0: array<string, mixed>, 1: string, 2: string|null}> */
    public static function effects(): array
    {
        $catalogue = 'preços sugeridos de todos os produtos';

        return [
            'lucro por hora' => [self::HOURLY, $catalogue, 'prazos'],
            'horas por dia' => [['print_hours_per_day' => 16], 'peças demoradas', $catalogue],
            'comissao do canal' => [['channel_fixed_fee' => '1'], 'lucro líquido', $catalogue],
            'orcamentos' => [['tier_minimum_job_profit' => '6'], 'orçamentos', $catalogue],
            'lotes' => [['setup_labor_minutes' => 6], 'lote', $catalogue],
            'tolerancia' => [['filament_reference_tolerance_percent' => '20'], 'aviso', $catalogue],
            'orcamentos com catalogo' => [['tier_minimum_job_profit' => '6', 'labor_rate' => '9'], $catalogue, 'não os dos produtos'],
            'dois efeitos: o do catalogo' => [['print_hours_per_day' => 16, 'labor_rate' => '9'], $catalogue, null],
            'dois efeitos: o dos prazos' => [['print_hours_per_day' => 16, 'labor_rate' => '9'], 'prazos', null],
        ];
    }

    public function test_the_confirmation_is_bound_to_the_token_that_asked(): void
    {
        $call = function (string $tokenId, array $arguments): TestResponse {
            Passport::actingAs($this->admin, ['mcp:read', 'mcp:write']);
            $this->admin->withAccessToken(new AccessToken([
                'oauth_access_token_id' => $tokenId,
                'oauth_scopes' => ['mcp:read', 'mcp:write'],
            ]));

            return StudioServer::actingAs($this->admin)->tool(PricingSettingsSaveTool::class, $arguments);
        };
        $confirmation = null;

        $call('chave-a', ['fields' => self::HOURLY])
            ->assertStructuredContent(function (AssertableJson $json) use (&$confirmation): void {
                $confirmation = $json->toArray()['confirmacao'];
                $json->etc();
            });

        $call('chave-b', ['fields' => self::HOURLY, 'confirmacao' => $confirmation])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);
    }

    /** 8,005 e 8,014 mostram-se os dois como 8,01: conta o que esta gravado. */
    public function test_a_change_too_small_to_show_also_voids_the_confirmation(): void
    {
        app(SettingService::class)->set(PricingSettings::KEY_LABOR_RATE_MICROS_PER_HOUR, 8_005_000);
        $token = $this->ask(self::HOURLY);
        app(SettingService::class)->set(PricingSettings::KEY_LABOR_RATE_MICROS_PER_HOUR, 8_014_000);

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $token])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);
    }

    /** O dono voltou atras: uma segunda confirmacao por gastar nao o desfaz. */
    public function test_a_spare_confirmation_dies_when_the_owner_reverts(): void
    {
        $before = app(PricingSettings::class)->fromForm(app(PricingSettings::class)->toForm());
        app(SettingService::class)->setMany($before);
        $first = $this->ask(self::HOURLY);
        $spare = $this->ask(self::HOURLY);

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $first])->assertOk();
        $this->travel(1)->minutes();
        app(SettingService::class)->setMany($before);

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $spare])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);
        $this->assertSame(1_400_000, $this->settings()->tierProfitMicrosPerHour('minimum'));
    }

    /** Uma gravacao do backoffice entre a confirmacao aceite e a escrita. */
    public function test_a_save_landing_just_before_the_write_wins(): void
    {
        $token = $this->ask(self::HOURLY);

        Event::listen(KeyForgotten::class, function (): void {
            Setting::query()->updateOrCreate(['key' => 'pricing.tier_minimum_profit_micros_per_hour'], ['value' => 2_000_000]);
        });

        $this->writer()->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY, 'confirmacao' => $token])
            ->assertHasErrors([PricingSettingsSaveTool::EXPIRED_MESSAGE]);
        $this->assertSame(2_000_000, $this->settings()->tierProfitMicrosPerHour('minimum'));
    }

    public function test_a_read_key_cannot_save(): void
    {
        Passport::actingAs($this->admin, ['mcp:read']);

        StudioServer::actingAs($this->admin)->tool(PricingSettingsSaveTool::class, ['fields' => self::HOURLY])
            ->assertHasErrors();

        $this->assertSame(1_400_000, $this->settings()->tierProfitMicrosPerHour('minimum'));
    }
}
