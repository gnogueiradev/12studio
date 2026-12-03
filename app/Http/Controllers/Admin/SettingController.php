<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Setting\UpdateBrandSettingsRequest;
use App\Http\Requests\Setting\UpdateLogoRequest;
use App\Http\Requests\Setting\UpdatePricingSettingsRequest;
use App\Http\Requests\Setting\UpdateSettingsRequest;
use App\Models\Setting;
use App\Services\BrandSettings;
use App\Services\PricingSettings;
use App\Services\SettingService;
use App\Services\ThemeSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Definicoes que o dono pode mudar sem deploy: a identidade da loja, a moeda e
 * os parametros da calculadora de precos.
 *
 * Um formulario e uma rota por seccao, e nao um so. Um endpoint unico obrigava todas
 * as regras de preco a `sometimes` — e uma gravacao parcial saltava a validacao
 * em silencio — e a pagina precisa de dois estados "por guardar" independentes
 * de qualquer forma: quem vem mudar o simbolo da moeda nao quer levar com um
 * erro numa faixa de manuseamento que nao tocou.
 */
class SettingController extends Controller
{
    public function __construct(
        private SettingService $settings,
        private PricingSettings $pricing,
        private BrandSettings $brand,
        private ThemeSettings $theme,
    ) {}

    /**
     * Definicoes -> Geral: a identidade da loja e a moeda. E o logotipo, que
     * e o do tema da montra, so para o dono (como o Tema).
     */
    public function index(Request $request): Response
    {
        return $this->page('admin/definicoes/index')->with([
            'logo' => [
                'id' => $this->theme->values()['logo'],
                'url' => $this->theme->logoUrl(),
            ],
            'canEditLogo' => $request->user()?->isOwner() ?? false,
        ]);
    }

    /** Definicoes -> Precos e producao: os parametros da calculadora. */
    public function production(): Response
    {
        return $this->page('admin/definicoes/producao');
    }

    /**
     * As duas paginas recebem os mesmos dados: sao poucos, e assim nenhuma
     * fica a depender de qual delas os pediu.
     */
    private function page(string $component): Response
    {
        return Inertia::render($component, [
            'settings' => [
                'currency' => $this->settings->currency(),
            ],
            'currencies' => $this->currencyOptions(),
            'pricing' => $this->pricing->toForm(),
            // Com o logotipo, como o `brand` partilhado: o Inertia junta as
            // props so ao primeiro nivel, e este tapa aquele por inteiro.
            'brand' => [...$this->brand->toArray(), 'logo' => $this->theme->logoUrl()],
        ]);
    }

    /**
     * Formato { value, label } — o mesmo `Option` que o resto do frontend usa
     * (resources/js/lib/options.ts). A lista vai do servidor em vez de haver
     * uma gemea em TypeScript: aqui, ao contrario das cores das categorias,
     * so a pagina das definicoes precisa dela.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function currencyOptions(): array
    {
        return collect(Setting::CURRENCIES)
            ->map(fn (string $name, string $code): array => [
                'value' => $code,
                'label' => $name,
            ])
            ->values()
            ->all();
    }

    /**
     * Agnostico da chave: o que existe e o que a UpdateSettingsRequest validou.
     * Quem sabe que definicoes ha e o Form Request, nao o controlador.
     */
    public function update(UpdateSettingsRequest $request): RedirectResponse
    {
        $this->settings->setMany($request->validated());

        $this->toast('Definições guardadas.');

        return to_route('admin.definicoes.index');
    }

    /**
     * Os parametros da calculadora. A traducao entre o que o formulario mostra
     * (percentagem, euros, "1,75") e o que se guarda (pontos base, centimos)
     * vive toda no PricingSettings — o controlador so passa o payload.
     */
    public function updatePricing(UpdatePricingSettingsRequest $request): RedirectResponse
    {
        $this->settings->setMany($this->pricing->fromForm($request->validated()));

        $this->toast('Preços atualizados.');

        return to_route('admin.definicoes.producao');
    }

    /**
     * O nome da loja e a frase do rodape. Muda o cabecalho da montra, o
     * <title>, os emails e o nome do servidor MCP — tudo le do BrandSettings.
     */
    public function updateBrand(UpdateBrandSettingsRequest $request): RedirectResponse
    {
        $this->settings->setMany($this->brand->fromForm($request->validated()));

        $this->toast('Identidade da loja atualizada.');

        return to_route('admin.definicoes.index');
    }

    /**
     * O logotipo, gravado no tema da montra sem mexer no resto dele: as
     * Definicoes e o Tema mostram sempre o mesmo.
     */
    public function updateLogo(UpdateLogoRequest $request): RedirectResponse
    {
        $logo = $request->validated('logo');

        $this->settings->set(ThemeSettings::KEY, $this->theme->withLogo($logo === null ? null : (int) $logo));

        $this->toast('Logotipo atualizado.');

        return to_route('admin.definicoes.index');
    }
}
