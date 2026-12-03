<?php

namespace Tests\Feature\Email;

use App\Mail\OrderShippedMail;
use App\Models\Media;
use App\Models\Order;
use App\Services\BrandSettings;
use App\Services\SettingService;
use App\Services\ThemeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * O logotipo do tema no cabecalho dos emails. So PNG e JPG: o Outlook do
 * computador nao mostra webp, e um email com uma imagem partida e pior do que
 * o nome em texto. Sem logotipo (ou com um que ja nao existe) fica o nome.
 */
class MailLogoTest extends TestCase
{
    use RefreshDatabase;

    private function logo(int $id): void
    {
        app(SettingService::class)->set(ThemeSettings::KEY, ['logo' => $id]);
    }

    /** O <td class="header"> do email, onde vai o logotipo ou o nome. */
    private function header(): string
    {
        $html = (new OrderShippedMail(Order::factory()->create()))->render();

        $this->assertSame(1, preg_match('/<td class="header"[^>]*>(.*?)<\/td>/s', $html, $match));

        return $match[1];
    }

    public function test_without_logo_the_header_is_the_shop_name(): void
    {
        $header = $this->header();

        $this->assertStringContainsString(app(BrandSettings::class)->name(), $header);
        $this->assertStringNotContainsString('<img', $header);
    }

    public function test_png_logo_goes_in_the_header_with_an_absolute_url(): void
    {
        config(['app.url' => 'https://loja.test']);
        $media = Media::factory()->create(['mime' => 'image/png', 'path' => 'media/x.png']);
        $this->logo($media->id);

        $header = $this->header();

        $this->assertStringContainsString('src="https://loja.test/storage/media/x.png"', $header);
        $this->assertStringContainsString('alt="'.e(app(BrandSettings::class)->name()).'"', $header);
        $this->assertStringNotContainsString('class="logo"', $header);
    }

    /**
     * O Outlook do computador nao respeita o tamanho de uma imagem posto so
     * em CSS: sem os atributos, um logotipo de 1200px rebentava o email.
     */
    public function test_logo_carries_html_dimensions_for_outlook(): void
    {
        $media = Media::factory()->create(['mime' => 'image/png', 'path' => 'media/x.png', 'width' => 480, 'height' => 120]);
        $this->logo($media->id);

        $header = $this->header();

        $this->assertStringContainsString('width="192"', $header);
        $this->assertStringContainsString('height="48"', $header);
    }

    public function test_logo_without_known_dimensions_keeps_only_the_css_size(): void
    {
        $media = Media::factory()->create(['mime' => 'image/png', 'path' => 'media/x.png', 'width' => null, 'height' => null]);
        $this->logo($media->id);

        $header = $this->header();

        $this->assertStringContainsString('/storage/media/x.png"', $header);
        $this->assertStringNotContainsString('width="', $header);
    }

    public function test_jpeg_logo_goes_in_the_header(): void
    {
        $media = Media::factory()->create(['mime' => 'image/jpeg', 'path' => 'media/x.jpg']);
        $this->logo($media->id);

        $this->assertStringContainsString('/storage/media/x.jpg"', $this->header());
    }

    public function test_webp_logo_falls_back_to_the_name(): void
    {
        $media = Media::factory()->create(['mime' => 'image/webp', 'path' => 'media/x.webp']);
        $this->logo($media->id);

        $header = $this->header();

        $this->assertStringNotContainsString('<img', $header);
        $this->assertStringContainsString(app(BrandSettings::class)->name(), $header);
    }

    public function test_deleted_logo_media_falls_back_to_the_name(): void
    {
        $this->logo(999);

        $this->assertStringNotContainsString('<img', $this->header());
    }
}
