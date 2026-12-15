<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\StoreSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Definicoes -> Montra: abrir ou fechar a loja, e os contactos e redes que a
 * montra mostra. Vivem na BD e nao no .env, como a marca — cada loja tem os
 * seus.
 */
class StoreSettingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return array_replace_recursive([
            'open' => false,
            'shop' => 'off',
            'contact_email' => 'ola@oficina.pt',
            'phone' => '+351 912 345 678',
            'address' => 'Rua das Flores 12, Porto',
            'opening_hours' => 'Seg–Sex, 10h–18h',
            'response_hours' => 24,
            'social' => [
                'instagram' => 'https://www.instagram.com/oficina',
                'tiktok' => '',
                'facebook' => '',
                'pinterest' => '',
                'youtube' => '',
                'etsy' => 'https://www.etsy.com/shop/Oficina',
            ],
        ], $overrides);
    }

    private function save(array $overrides = []): TestResponse
    {
        return $this->actingAs(User::factory()->admin()->create())
            ->patch(route('admin.montra.update'), $this->form($overrides));
    }

    public function test_without_settings_the_store_follows_the_config(): void
    {
        config(['access.store_open' => true]);
        $this->assertTrue(app(StoreSettings::class)->isOpen());

        config(['access.store_open' => false]);
        $this->assertFalse(app(StoreSettings::class)->isOpen());
    }

    public function test_the_page_shows_the_current_values(): void
    {
        $this->save()->assertSessionHasNoErrors()->assertRedirect(route('admin.montra.index'));

        $this->get(route('admin.montra.index'))->assertInertia(fn (Assert $page) => $page
            ->component('admin/definicoes/montra')
            ->where('store.open', false)
            ->where('store.contact_email', 'ola@oficina.pt')
            ->where('store.response_hours', 24)
            ->where('store.social.instagram', 'https://www.instagram.com/oficina')
            ->where('store.social.tiktok', '')
            ->has('networks', count(StoreSettings::SOCIAL_NETWORKS)));
    }

    public function test_a_saved_setting_wins_over_the_config(): void
    {
        config(['access.store_open' => false]);

        $this->save(['open' => true])->assertSessionHasNoErrors();

        $this->assertTrue(app(StoreSettings::class)->isOpen());
    }

    public function test_empty_fields_are_stored_empty_and_trimmed(): void
    {
        $this->save([
            'contact_email' => '',
            'phone' => '  ',
            'address' => '  Rua A  ',
            'response_hours' => null,
        ])->assertSessionHasNoErrors();

        $contact = app(StoreSettings::class)->toForm();
        $this->assertSame('', $contact['contact_email']);
        $this->assertSame('', $contact['phone']);
        $this->assertSame('Rua A', $contact['address']);
        $this->assertNull($contact['response_hours']);
    }

    public function test_invalid_values_are_refused(): void
    {
        $this->save([
            'contact_email' => 'isto-nao-e-email',
            'phone' => 'liga-me',
            'response_hours' => 0,
        ])->assertSessionHasErrors(['contact_email', 'phone', 'response_hours']);
    }

    public function test_a_social_link_must_be_https_and_on_its_own_network(): void
    {
        $this->save(['social' => ['instagram' => 'http://www.instagram.com/oficina']])
            ->assertSessionHasErrors('social.instagram');

        $this->save(['social' => ['instagram' => 'https://www.tiktok.com/@oficina']])
            ->assertSessionHasErrors('social.instagram');

        $this->save(['social' => ['tiktok' => 'https://www.tiktok.com/@oficina']])
            ->assertSessionHasNoErrors();
    }

    public function test_unknown_networks_are_ignored(): void
    {
        $this->save(['social' => ['myspace' => 'https://myspace.com/oficina']])->assertSessionHasNoErrors();

        $this->assertArrayNotHasKey('myspace', app(StoreSettings::class)->toForm()['social']);
    }

    public function test_the_announcement_is_saved_trimmed_with_every_locale(): void
    {
        $this->save(['announcement' => [
            'enabled' => true,
            'text' => ['pt' => '  Portes grátis acima de 25 €  ', 'en' => 'Free shipping over €25'],
            'link' => '/envios-e-devolucoes',
        ]])->assertSessionHasNoErrors();

        $this->assertSame([
            'enabled' => true,
            'text' => ['pt' => 'Portes grátis acima de 25 €', 'es' => '', 'en' => 'Free shipping over €25', 'fr' => ''],
            'link' => '/envios-e-devolucoes',
        ], app(StoreSettings::class)->toForm()['announcement']);
    }

    public function test_a_request_without_the_announcement_keeps_it(): void
    {
        $this->save(['announcement' => ['enabled' => true, 'text' => ['pt' => 'Portes grátis'], 'link' => '']]);

        $this->save()->assertSessionHasNoErrors();

        $this->assertTrue(app(StoreSettings::class)->toForm()['announcement']['enabled']);
    }

    public function test_an_enabled_announcement_needs_the_portuguese_text(): void
    {
        $this->save(['announcement' => ['enabled' => true, 'text' => ['pt' => '', 'en' => 'Free shipping'], 'link' => '']])
            ->assertSessionHasErrors('announcement.text.pt');

        // Desligada pode ficar vazia: e assim que se tira.
        $this->save(['announcement' => ['enabled' => false, 'text' => ['pt' => ''], 'link' => '']])
            ->assertSessionHasNoErrors();
    }

    public function test_the_announcement_link_is_a_store_path_or_https(): void
    {
        foreach (['//outro.site', '/\\outro.site', 'http://outro.site', 'HTTPS://outro.site', 'javascript:alert(1)', 'envios'] as $link) {
            $this->save(['announcement' => ['enabled' => true, 'text' => ['pt' => 'Olá'], 'link' => $link]])
                ->assertSessionHasErrors('announcement.link');
        }

        foreach (['/produtos', 'https://www.etsy.com/shop/Oficina'] as $link) {
            $this->save(['announcement' => ['enabled' => true, 'text' => ['pt' => 'Olá'], 'link' => $link]])
                ->assertSessionHasNoErrors();
        }
    }

    public function test_the_announcement_text_fits_one_line(): void
    {
        $this->save(['announcement' => [
            'enabled' => true,
            'text' => ['pt' => str_repeat('a', StoreSettings::ANNOUNCEMENT_MAX + 1)],
            'link' => '',
        ]])->assertSessionHasErrors('announcement.text.pt');
    }

    /**
     * Estado, Montra e Promocoes: tres paginas com os mesmos dados, porque
     * gravam todas pelo mesmo pedido.
     */
    public function test_the_status_and_promotions_pages_open_for_the_admin(): void
    {
        $this->actingAs(User::factory()->admin()->create());

        foreach ([
            'admin.definicoes.estado' => 'admin/definicoes/estado',
            'admin.montra.index' => 'admin/definicoes/montra',
            'admin.definicoes.promocoes' => 'admin/definicoes/promocoes',
        ] as $route => $component) {
            $this->get(route($route))->assertOk()->assertInertia(fn (Assert $page) => $page
                ->component($component)
                ->has('store.open')
                ->has('store.announcement')
                ->has('store.offers')
                ->has('networks')
                ->has('languages'));
        }
    }

    public function test_each_section_returns_to_its_page(): void
    {
        $this->save(['section' => 'estado'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.definicoes.estado'));

        $this->save(['section' => 'promocoes'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.definicoes.promocoes'));

        $this->save(['section' => 'montra'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.montra.index'));
    }

    public function test_an_unknown_section_is_refused(): void
    {
        $this->save(['section' => 'outra'])->assertSessionHasErrors('section');
    }

    public function test_the_section_is_not_stored(): void
    {
        $this->save(['section' => 'estado'])->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('settings', ['key' => 'section']);
    }

    /**
     * Com `section`, cada pagina so manda a sua parte e o resto vem do que esta
     * gravado: props velhas (o Back do browser) ja nao repoem nada das outras.
     */
    private function saveSection(string $section, array $payload): TestResponse
    {
        return $this->actingAs(User::factory()->admin()->create())
            ->patch(route('admin.montra.update'), ['section' => $section, ...$payload]);
    }

    public function test_the_owner_saves_hand_delivery(): void
    {
        $this->saveSection('estado', ['hand_delivery' => [
            'enabled' => true,
            'postal_codes' => ['4400', '4405', '4400'],
        ]])->assertSessionHasNoErrors();

        $this->assertSame(
            ['enabled' => true, 'postal_codes' => ['4400', '4405']],
            app(StoreSettings::class)->handDelivery(),
        );
    }

    public function test_bad_postal_codes_are_refused(): void
    {
        $this->saveSection('estado', ['hand_delivery' => [
            'enabled' => true,
            'postal_codes' => ['4400-12', 'abcd'],
        ]])->assertSessionHasErrors(['hand_delivery.postal_codes.0', 'hand_delivery.postal_codes.1']);
    }

    public function test_enabled_with_an_empty_list_is_refused(): void
    {
        $this->saveSection('estado', ['hand_delivery' => [
            'enabled' => true,
            'postal_codes' => [],
        ]])->assertSessionHasErrors('hand_delivery.postal_codes');
    }

    public function test_saving_the_promotions_leaves_the_status_and_contacts_alone(): void
    {
        $this->save(['open' => true, 'shop' => 'staff'])->assertSessionHasNoErrors();

        $this->saveSection('promocoes', ['announcement' => [
            'enabled' => true,
            'text' => ['pt' => 'Portes grátis'],
            'link' => '',
        ]])->assertSessionHasNoErrors()->assertRedirect(route('admin.definicoes.promocoes'));

        $store = app(StoreSettings::class)->toForm();
        $this->assertTrue($store['open']);
        $this->assertSame('staff', $store['shop']);
        $this->assertSame('ola@oficina.pt', $store['contact_email']);
        $this->assertSame('+351 912 345 678', $store['phone']);
        $this->assertSame(24, $store['response_hours']);
        $this->assertTrue($store['announcement']['enabled']);
        $this->assertSame('Portes grátis', $store['announcement']['text']['pt']);
    }

    public function test_saving_the_status_keeps_contacts_and_networks(): void
    {
        $this->save()->assertSessionHasNoErrors();

        $this->saveSection('estado', ['open' => true, 'shop' => 'on'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.definicoes.estado'));

        $store = app(StoreSettings::class)->toForm();
        $this->assertTrue($store['open']);
        $this->assertSame('on', $store['shop']);
        $this->assertSame('ola@oficina.pt', $store['contact_email']);
        $this->assertSame('Rua das Flores 12, Porto', $store['address']);
        $this->assertSame('https://www.instagram.com/oficina', $store['social']['instagram']);
        $this->assertSame('https://www.etsy.com/shop/Oficina', $store['social']['etsy']);
    }

    /**
     * A lista do pedido substitui a gravada: fundida indice a indice, o ingles
     * ficava ligado.
     */
    public function test_saving_the_storefront_with_fewer_locales_turns_them_off(): void
    {
        $this->save(['locales' => ['pt', 'es', 'en', 'fr']])->assertSessionHasNoErrors();

        $this->saveSection('montra', ['locales' => ['pt', 'fr']])->assertSessionHasNoErrors();

        $store = app(StoreSettings::class)->toForm();
        $this->assertSame(['pt', 'fr'], $store['locales']);
        $this->assertSame('ola@oficina.pt', $store['contact_email']);
    }

    public function test_a_section_fills_in_the_saved_networks_it_does_not_send(): void
    {
        $this->save()->assertSessionHasNoErrors();

        $this->saveSection('montra', ['social' => ['tiktok' => 'https://www.tiktok.com/@oficina']])
            ->assertSessionHasNoErrors();

        $social = app(StoreSettings::class)->toForm()['social'];
        $this->assertSame('https://www.tiktok.com/@oficina', $social['tiktok']);
        $this->assertSame('https://www.instagram.com/oficina', $social['instagram']);
    }

    /**
     * Sem `section` (o MCP, um cliente antigo) nada se completa: o pedido vale
     * como veio, como antes.
     */
    public function test_without_a_section_nothing_is_filled_in(): void
    {
        $this->save()->assertSessionHasNoErrors();

        $this->actingAs(User::factory()->admin()->create())
            ->patch(route('admin.montra.update'), ['announcement' => ['enabled' => false, 'text' => [], 'link' => '']])
            ->assertSessionHasErrors(['open', 'shop']);

        $form = $this->form();
        unset($form['phone']);

        $this->actingAs(User::factory()->admin()->create())
            ->patch(route('admin.montra.update'), $form)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('admin.montra.index'));

        $this->assertSame('', app(StoreSettings::class)->toForm()['phone']);
    }

    public function test_only_admins_reach_the_page(): void
    {
        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.montra.index'))
            ->assertForbidden();

        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.definicoes.estado'))
            ->assertForbidden();

        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.definicoes.promocoes'))
            ->assertForbidden();

        $this->actingAs(User::factory()->production()->create())
            ->patch(route('admin.montra.update'), $this->form())
            ->assertForbidden();
    }

    public function test_the_dashboard_reads_the_saved_state(): void
    {
        config(['access.store_open' => false]);
        $this->save(['open' => true]);

        $this->get(route('admin.dashboard'))->assertInertia(fn (Assert $page) => $page
            ->where('storeOpen', true));
    }
}
