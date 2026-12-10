<?php

namespace Tests\Feature\Security;

use App\Images\ImageRefused;
use App\Images\ImageVariants;
use App\Images\IncomingImage;
use App\Models\User;
use App\Rules\MaxMegapixels;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Imagick;
use Tests\Support\AnimatedWebp;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10: um WebP animado passava no teto de
 * megapixeis (conta so uma imagem), e o Imagick descodificava-as todas. Os
 * uploads recusam imagens animadas, e o ImageVariants le so a primeira
 * (`decodeAnimation: false`) para o que entrou antes.
 */
class AnimatedImageTest extends TestCase
{
    use RefreshDatabase;

    private function file(string $bytes, string $name): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'anim').'-'.$name;
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function stillWebp(): string
    {
        $image = imagecreatetruecolor(64, 64);
        ob_start();
        imagewebp($image, null, 80);

        return (string) ob_get_clean();
    }

    public function test_the_generated_webp_is_really_animated(): void
    {
        $bytes = AnimatedWebp::make(frames: 3);

        $size = getimagesizefromstring($bytes);
        $this->assertNotFalse($size);
        $this->assertSame([64, 64], [$size[0], $size[1]]);
        $this->assertTrue(ImageVariants::isAnimated($bytes));
        $this->assertFalse(ImageVariants::isAnimated($this->stillWebp()));

        if (extension_loaded('imagick')) {
            $imagick = new Imagick;
            $imagick->readImageBlob($bytes);
            $this->assertSame(3, $imagick->getNumberImages());
        }
    }

    public function test_backoffice_uploads_refuse_an_animated_webp(): void
    {
        $validator = Validator::make(
            ['file' => $this->file(AnimatedWebp::make(), 'anim.webp')],
            ['file' => [new MaxMegapixels]],
        );
        $this->assertTrue($validator->fails());

        $still = Validator::make(
            ['file' => $this->file($this->stillWebp(), 'still.webp')],
            ['file' => [new MaxMegapixels]],
        );
        $this->assertFalse($still->fails());

        Storage::fake('public');
        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.montra.media.store'), ['files' => [$this->file(AnimatedWebp::make(), 'anim.webp')]])
            ->assertSessionHasErrors('files.0');
        $this->assertDatabaseCount('media', 0);
    }

    public function test_mcp_uploads_refuse_an_animated_webp(): void
    {
        config(['mcp.images.min_side' => 10]);

        try {
            IncomingImage::fromFile((string) $this->file(AnimatedWebp::make(), 'anim.webp')->getRealPath());
            $this->fail('A imagem animada entrou.');
        } catch (ImageRefused $exception) {
            $this->assertSame('animada', $exception->reason);
        }
    }

    public function test_an_animated_webp_already_on_disk_keeps_only_the_first_frame(): void
    {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Sem Imagick: o GD so le a primeira imagem de qualquer forma.');
        }

        Storage::fake('public');
        Storage::disk('public')->put('media/anim.webp', AnimatedWebp::make(frames: 3));

        app(ImageVariants::class)->stripMetadata('public', 'media/anim.webp');

        $imagick = new Imagick;
        $imagick->readImageBlob((string) Storage::disk('public')->get('media/anim.webp'));
        $this->assertSame(1, $imagick->getNumberImages());
        $this->assertFalse(ImageVariants::isAnimated((string) Storage::disk('public')->get('media/anim.webp')));
    }
}
