<?php

namespace Tests\Feature;

use App\Images\ImageVariants;
use App\Jobs\GenerateImageVariants;
use App\Models\Media;
use App\Models\Product;
use App\Models\ProductImage;
use App\Services\ImageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * As versoes reduzidas das fotografias: a montra serve WebP do tamanho certo
 * para cada ecra em vez de originais de 5 MB, e o Open Graph leva um JPEG.
 */
class ImageVariantsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function upload(int $width, int $height = 600): ProductImage
    {
        return app(ImageService::class)->store(
            Product::factory()->create(),
            UploadedFile::fake()->image('foto.jpg', $width, $height),
        )->refresh();
    }

    public function test_an_upload_gets_webp_widths_up_to_its_own_and_an_og_jpeg(): void
    {
        $image = $this->upload(800);

        $this->assertSame(800, $image->width);
        $this->assertSame(600, $image->height);
        $this->assertSame([320, 480, 640], array_keys($image->variants['webp']));

        foreach ($image->variants['webp'] as $path) {
            Storage::disk('public')->assertExists($path);
            $this->assertStringEndsWith('.webp', $path);
            $this->assertStringStartsWith('products/variants/', $path);
        }

        Storage::disk('public')->assertExists($image->variants['og']);
        $this->assertStringEndsWith('-og.jpg', $image->variants['og']);
    }

    /**
     * Um JPEG com um bloco EXIF (APP1) com coordenadas GPS logo a seguir ao
     * SOI, como os das fotografias de telemovel.
     */
    private function jpegWithGps(): UploadedFile
    {
        $image = imagecreatetruecolor(800, 600);
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();

        // TIFF big-endian valido: IFD0 com Make e ImageDescription (ASCII).
        $make = "iPhone 15 Pro\0";
        $description = "GPSLatitude 41.1579 GPSLongitude -8.6291\0";
        $data = 8 + 2 + 2 * 12 + 4;
        $tiff = "MM\0*".pack('N', 8).pack('n', 2)
            .pack('nnNN', 0x010E, 2, strlen($description), $data)
            .pack('nnNN', 0x010F, 2, strlen($make), $data + strlen($description))
            .pack('N', 0).$description.$make;
        $payload = "Exif\0\0".$tiff;
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;
        $path = tempnam(sys_get_temp_dir(), 'gps').'.jpg';
        file_put_contents($path, substr($jpeg, 0, 2).$app1.substr($jpeg, 2));

        return new UploadedFile($path, 'IMG_0001.jpg', 'image/jpeg', null, true);
    }

    public function test_the_published_original_and_variants_carry_no_location(): void
    {
        // Pen testing de 2026-12-09: o original e publico (src da montra e
        // das newsletters) e guardava-se tal e qual, com a localizacao GPS de
        // quem tirou a foto. As versoes no Imagick tambem a guardavam.
        $file = $this->jpegWithGps();
        $this->assertStringContainsString('GPSLatitude', (string) file_get_contents($file->getRealPath()));

        $image = app(ImageService::class)->store(Product::factory()->create(), $file)->refresh();
        $disk = Storage::disk('public');

        foreach ([$image->path, $image->variants['og'], ...array_values($image->variants['webp'])] as $path) {
            $bytes = (string) $disk->get($path);

            $this->assertFalse(str_contains($bytes, 'GPSLatitude'), "{$path} ainda leva a localizacao.");
            $this->assertFalse(str_contains($bytes, 'iPhone'), "{$path} ainda leva o modelo do telemovel.");
        }

        $this->assertSame([800, 600], array_slice((array) getimagesizefromstring((string) $disk->get($image->path)), 0, 2));
    }

    public function test_the_command_cleans_photos_uploaded_before_the_fix(): void
    {
        // As fotografias carregadas antes de 2026-12-09 ficaram com o GPS.
        $disk = Storage::disk('public');
        $disk->put('products/antiga.jpg', (string) file_get_contents($this->jpegWithGps()->getRealPath()));
        $old = ProductImage::query()->create(['product_id' => Product::factory()->create()->id, 'path' => 'products/antiga.jpg', 'sort_order' => 1]);
        $clean = $this->upload(800);

        $this->artisan('images:strip-metadata', ['--dry-run' => true])
            ->expectsOutputToContain('1 fotografia(s) com metadados')
            ->assertSuccessful();
        $this->assertTrue(str_contains((string) $disk->get($old->path), 'GPSLatitude'), 'O --dry-run mexeu no ficheiro.');

        $this->artisan('images:strip-metadata')->assertSuccessful();

        $this->assertFalse(str_contains((string) $disk->get($old->path), 'GPSLatitude'));
        $this->assertNotNull($old->refresh()->variants);
        $this->artisan('images:strip-metadata')->expectsOutputToContain('Nenhuma fotografia tem metadados')->assertSuccessful();
        $this->assertNotNull($clean->refresh()->variants);
    }

    public function test_variants_are_never_upscaled(): void
    {
        $image = $this->upload(200, 150);

        $this->assertSame([200], array_keys($image->variants['webp']));

        [$width] = getimagesizefromstring(Storage::disk('public')->get($image->variants['og']));
        $this->assertSame(200, $width);
    }

    public function test_the_responsive_payload_has_a_srcset_once_the_variants_exist(): void
    {
        $image = $this->upload(800);
        $responsive = $image->responsive('Vaso');

        $this->assertSame($image->url, $responsive['src']);
        $this->assertStringContainsString('-320.webp 320w', (string) $responsive['srcset']);
        $this->assertStringContainsString('-640.webp 640w', (string) $responsive['srcset']);
        $this->assertSame(800, $responsive['width']);
        $this->assertSame('Vaso', $responsive['alt']);
        $this->assertStringEndsWith('-og.jpg', $image->og_url);
    }

    public function test_before_the_job_runs_the_original_is_served(): void
    {
        Queue::fake();

        $image = $this->upload(800);

        Queue::assertPushed(GenerateImageVariants::class, fn (GenerateImageVariants $job): bool => $job->id === $image->id);
        $this->assertNull($image->responsive()['srcset']);
        $this->assertSame($image->url, $image->og_url);
    }

    public function test_deleting_an_image_deletes_its_variants(): void
    {
        $image = $this->upload(800);
        $files = [...array_values($image->variants['webp']), $image->variants['og']];

        app(ImageService::class)->delete($image);

        foreach ($files as $path) {
            Storage::disk('public')->assertMissing($path);
        }
    }

    public function test_an_image_deleted_before_the_job_runs_is_skipped(): void
    {
        (new GenerateImageVariants(ProductImage::class, 999))->handle(app(ImageVariants::class));

        $this->assertDatabaseCount('product_images', 0);
    }

    public function test_an_unreadable_file_leaves_the_original_alone(): void
    {
        Storage::disk('public')->put('products/estragada.jpg', 'isto nao e uma imagem');

        $image = ProductImage::factory()->create(['path' => 'products/estragada.jpg']);

        (new GenerateImageVariants(ProductImage::class, $image->id))->handle(app(ImageVariants::class));

        $this->assertNull($image->refresh()->variants);
    }

    public function test_the_backfill_command_queues_only_images_without_variants(): void
    {
        $done = $this->upload(800);

        Queue::fake();

        $missing = ProductImage::factory()->create(['path' => 'products/antiga.jpg']);

        $this->artisan('images:variants')->assertSuccessful();

        Queue::assertPushed(GenerateImageVariants::class, 1);
        Queue::assertPushed(GenerateImageVariants::class, fn (GenerateImageVariants $job): bool => $job->id === $missing->id);

        $this->artisan('images:variants', ['--force' => true])->assertSuccessful();

        Queue::assertPushed(GenerateImageVariants::class, fn (GenerateImageVariants $job): bool => $job->id === $done->id);
    }

    public function test_the_backfill_command_redoes_images_missing_a_current_width(): void
    {
        // Feitas antes de haver a largura de 480: o deploy (que corre o
        // images:variants) refaz-as sem passo a mao. As que ja tem as
        // larguras certas, e as estreitas que so cabem numa, ficam.
        $old = ['webp' => [320 => 'products/variants/a-320.webp', 640 => 'products/variants/a-640.webp'], 'og' => 'products/variants/a-og.jpg'];
        $behind = ProductImage::factory()->create(['width' => 800, 'height' => 600, 'variants' => $old]);
        $current = ProductImage::factory()->create(['width' => 800, 'height' => 600, 'variants' => [...$old, 'webp' => [320 => 'x', 480 => 'y', 640 => 'z']]]);
        $narrow = ProductImage::factory()->create(['width' => 200, 'height' => 200, 'variants' => [...$old, 'webp' => [200 => 'n']]]);
        $media = Media::factory()->create(['width' => 2172, 'height' => 724, 'variants' => $old]);

        Queue::fake();

        $this->artisan('images:variants')->assertSuccessful();

        Queue::assertPushed(GenerateImageVariants::class, 2);
        Queue::assertPushed(GenerateImageVariants::class, fn (GenerateImageVariants $job): bool => $job->model === ProductImage::class && $job->id === $behind->id);
        Queue::assertPushed(GenerateImageVariants::class, fn (GenerateImageVariants $job): bool => $job->model === Media::class && $job->id === $media->id);
        Queue::assertNotPushed(GenerateImageVariants::class, fn (GenerateImageVariants $job): bool => in_array($job->id, [$current->id, $narrow->id], true) && $job->model === ProductImage::class);
    }
}
