<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ConversationService;
use App\Support\SafePageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Um `<!--<script>` escrito por um visitante nao pode partir a pagina do
 * backoffice que o mostra (revisao de seguranca de 2026-12-10).
 */
class PageJsonEscapingTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = 'Ana <!--<script> Silva </script><img src=x onerror=alert(1)> & co';

    public function test_the_page_json_has_no_html_markup_and_still_carries_the_text(): void
    {
        config(['access.store_open' => true]);
        Mail::fake();
        Storage::fake('local');
        $admin = User::factory()->admin()->create();

        [$conversation] = app(ConversationService::class)->open([
            'type' => 'contact',
            'name' => self::PAYLOAD,
            'email' => 'ana@example.com',
            'message' => self::PAYLOAD,
            'locale' => 'pt',
        ]);

        $html = $this->actingAs($admin)
            ->get(route('admin.conversas.show', $conversation))
            ->assertOk()
            ->getContent();

        $json = $this->pageJson((string) $html);

        $this->assertStringNotContainsString('<', $json);
        $this->assertStringNotContainsString('>', $json);
        $this->assertStringContainsString(self::PAYLOAD, json_encode(json_decode($json, true, flags: JSON_THROW_ON_ERROR), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function test_the_ssr_body_is_escaped_the_same_way(): void
    {
        // O formato do buildSSRBody do @inertiajs/core: JSON.stringify com as "/" escapadas.
        $page = ['component' => 'x', 'props' => ['name' => self::PAYLOAD]];
        $json = str_replace('/', '\\/', (string) json_encode($page, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        $body = '<script data-page="app" type="application/json">'.$json.'</script><div data-server-rendered="true" id="app"><p>Ana &lt;!--</p></div>';

        $safe = SafePageJson::ssrBody($body);

        $inner = $this->pageJson($safe);
        $this->assertStringNotContainsString('<', $inner);
        $this->assertSame($page, json_decode($inner, true, flags: JSON_THROW_ON_ERROR));
        $this->assertStringEndsWith('</script><div data-server-rendered="true" id="app"><p>Ana &lt;!--</p></div>', $safe);
    }

    public function test_an_ssr_body_in_another_shape_is_left_alone(): void
    {
        $this->assertSame('<div id="app"></div>', SafePageJson::ssrBody('<div id="app"></div>'));
    }

    private function pageJson(string $html): string
    {
        $open = '<script data-page="app" type="application/json">';
        $start = strpos($html, $open);
        $this->assertNotFalse($start, 'Sem o bloco data-page.');
        $from = $start + strlen($open);

        return substr($html, $from, (int) strpos($html, '</script>', $from) - $from);
    }
}
