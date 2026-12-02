<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Setting\UpdateStoreSettingsRequest;
use App\Services\SettingService;
use App\Services\StoreSettings;
use App\Shop\ShopGate;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As definicoes da montra, em tres paginas: Estado (abrir a loja ao publico e
 * ligar as compras), Montra (contactos, idiomas e redes) e Promocoes (faixa de
 * aviso e ofertas). A traducao entre o formulario e as chaves da tabela
 * `settings` vive toda no StoreSettings — o controlador so passa o payload.
 */
class StoreSettingsController extends Controller
{
    public function __construct(
        private SettingService $settings,
        private StoreSettings $store,
        private ShopGate $gate,
    ) {}

    public function index(): Response
    {
        return $this->page('admin/definicoes/montra');
    }

    public function status(): Response
    {
        return $this->page('admin/definicoes/estado');
    }

    public function promotions(): Response
    {
        return $this->page('admin/definicoes/promocoes');
    }

    /**
     * As tres paginas recebem os mesmos dados porque gravam pelo mesmo pedido:
     * cada uma envia so a sua parte, com a `section`, e o pedido completa o
     * resto com o que esta gravado (ver UpdateStoreSettingsRequest).
     */
    private function page(string $component): Response
    {
        return Inertia::render($component, [
            'store' => $this->store->toForm(),
            'networks' => $this->store->networkOptions(),
            'languages' => $this->store->localeOptions(),
            'shopReady' => $this->gate->ready(),
            'shopTestMode' => $this->gate->testMode(),
        ]);
    }

    public function update(UpdateStoreSettingsRequest $request): RedirectResponse
    {
        $wasOpen = $this->store->isOpen();

        $this->settings->setMany($this->store->fromForm($request->safe()->except('section')));

        $open = $this->store->isOpen();

        $this->toast(match (true) {
            $open && ! $wasOpen => 'Montra aberta ao público.',
            ! $open && $wasOpen => 'Montra fechada. Os visitantes voltam a ver o "em breve".',
            default => 'Montra atualizada.',
        });

        // De volta a pagina de onde veio o pedido. Sem `section` (o MCP, um
        // pedido antigo), a Montra, como sempre foi.
        return to_route(match ($request->validated('section')) {
            'estado' => 'admin.definicoes.estado',
            'promocoes' => 'admin.definicoes.promocoes',
            default => 'admin.montra.index',
        });
    }
}
