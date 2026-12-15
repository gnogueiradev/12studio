<?php

namespace Tests\Feature\Stats;

use App\Stats\OnlineNow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OnlineNowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::forget('stats:online');
    }

    public function test_dois_tabs_contam_dois(): void
    {
        OnlineNow::touch('a', false);
        OnlineNow::touch('b', false);

        $this->assertSame(2, OnlineNow::count()['total']);
    }

    public function test_o_mesmo_tab_duas_vezes_conta_um(): void
    {
        OnlineNow::touch('a', false);
        OnlineNow::touch('a', false);

        $this->assertSame(1, OnlineNow::count()['total']);
    }

    public function test_passados_121_segundos_ninguem_esta_online(): void
    {
        OnlineNow::touch('a', true);

        $this->travel(121)->seconds();

        $this->assertSame(['total' => 0, 'product' => 0], OnlineNow::count());
    }

    public function test_um_tab_renovado_nao_expira(): void
    {
        OnlineNow::touch('a', false);
        $this->travel(100)->seconds();
        OnlineNow::touch('a', false);
        $this->travel(100)->seconds();

        $this->assertSame(1, OnlineNow::count()['total']);
    }

    public function test_product_conta_so_os_que_estao_em_produto_e_acompanha_o_tab(): void
    {
        OnlineNow::touch('a', true);
        OnlineNow::touch('b', false);

        $this->assertSame(['total' => 2, 'product' => 1], OnlineNow::count());

        OnlineNow::touch('a', false);

        $this->assertSame(['total' => 2, 'product' => 0], OnlineNow::count());
    }

    public function test_as_expiradas_sao_podadas_a_cada_touch(): void
    {
        OnlineNow::touch('a', false);
        $this->travel(100)->seconds();
        // Renova a chave, para que so a poda (e nao o TTL da chave) possa tirar o 'a'.
        OnlineNow::touch('c', false);
        $this->travel(30)->seconds();
        OnlineNow::touch('b', false);

        $this->assertSame(['c', 'b'], array_keys(Cache::get('stats:online')));
    }

    public function test_funciona_na_cache_da_base_de_dados(): void
    {
        config(['cache.default' => 'database']);
        Cache::setDefaultDriver('database');
        Cache::forget('stats:online');

        OnlineNow::touch('a', false);
        OnlineNow::touch('b', true);
        OnlineNow::touch('a', false);

        $this->assertSame(['total' => 2, 'product' => 1], OnlineNow::count());
    }

    public function test_guarda_no_maximo_2000_entradas_e_descarta_a_mais_antiga(): void
    {
        for ($i = 0; $i < 2001; $i++) {
            OnlineNow::touch('t'.$i, false);
        }

        $entries = Cache::get('stats:online');

        $this->assertCount(2000, $entries);
        $this->assertArrayNotHasKey('t0', $entries);
        $this->assertArrayHasKey('t2000', $entries);
    }
}
