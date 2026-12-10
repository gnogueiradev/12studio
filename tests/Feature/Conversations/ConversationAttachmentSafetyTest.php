<?php

namespace Tests\Feature\Conversations;

use App\Models\ConversationAttachment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\AnimatedWebp;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10, nos anexos das conversas:
 *
 *   - um ".obj" que era um script com shebang (ou uma pagina HTML) entrava, e
 *     o download saia com o Content-Type que o finfo adivinhava
 *     (application/javascript, text/html) do dominio da loja. Agora o OBJ
 *     tem de se ler como OBJ, e qualquer anexo sai como octet-stream, sem
 *     cache e numa sandbox de CSP;
 *   - as fotos dos clientes guardavam o EXIF (GPS, telemovel). Agora saem
 *     ao chegar, como nas fotos dos produtos;
 *   - imagens animadas ficam a porta (o Imagick descodificava-as todas).
 */
class ConversationAttachmentSafetyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        Mail::fake();
        Storage::fake('local');
        RateLimiter::clear('conversations');
    }

    /** @return TestResponse<Response> */
    private function open(UploadedFile $file): TestResponse
    {
        return $this->from('/contacto')->post('/conversas', [
            'type' => 'quote',
            'consent' => '1',
            'name' => 'Ana',
            'email' => 'ana@example.com',
            'message' => 'Segue o modelo.',
            'started' => Crypt::encryptString((string) now()->subSeconds(20)->timestamp),
            'website' => '',
            'files' => [$file],
        ]);
    }

    public function test_an_obj_that_is_a_script_or_html_is_refused(): void
    {
        $this->open(UploadedFile::fake()->createWithContent('modelo.obj', "#!/usr/bin/env node\nfetch('/admin');\n"))
            ->assertSessionHasErrors('files.0');
        $this->open(UploadedFile::fake()->createWithContent('modelo.obj', "<!DOCTYPE html><script>alert(1)</script>\n"))
            ->assertSessionHasErrors('files.0');
        $this->open(UploadedFile::fake()->createWithContent('modelo.obj', "# ok\nfetch('/admin');\n"))
            ->assertSessionHasErrors('files.0');

        $this->assertDatabaseCount('conversation_attachments', 0);
    }

    public function test_a_real_obj_with_comments_is_accepted(): void
    {
        $obj = "\xEF\xBB\xBF# Blender 4.2\n# www.blender.org\nmtllib cubo.mtl\no Cubo\nv 1.0 1.0 -1.0\nv 1.0 -1.0 -1.0\nvn 0 1 0\nvt 0.5 0.5\nusemtl Material\ns 0\nf 1/1/1 2/1/1 3/1/1\n";

        $this->open(UploadedFile::fake()->createWithContent('cubo.obj', $obj))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('conversation_attachments', 1);
    }

    public function test_attachments_are_downloaded_as_opaque_sandboxed_files(): void
    {
        $this->open(UploadedFile::fake()->createWithContent('cubo.obj', "o Cubo\nv 0 0 0\n"))->assertSessionHasNoErrors();

        $url = session('inertia.flash_data.conversation.url');
        $attachment = ConversationAttachment::query()->firstOrFail();

        $customer = $this->get($url.'/anexos/'.$attachment->id)->assertOk();
        $admin = $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.conversas.anexo', $attachment))
            ->assertOk();

        foreach ([$customer, $admin] as $response) {
            $this->assertSame('application/octet-stream', $response->headers->get('Content-Type'));
            $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
            $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
            $this->assertSame("sandbox; default-src 'none'", $response->headers->get('Content-Security-Policy'));
            $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        }
    }

    public function test_photo_attachments_lose_their_exif_and_location(): void
    {
        $image = imagecreatetruecolor(400, 300);
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();

        // Um bloco EXIF (APP1) com "GPS" e o telemovel, logo a seguir ao SOI.
        $make = "iPhone 15 Pro\0";
        $description = "GPSLatitude 41.1579 GPSLongitude -8.6291\0";
        $data = 8 + 2 + 2 * 12 + 4;
        $tiff = "MM\0*".pack('N', 8).pack('n', 2)
            .pack('nnNN', 0x010E, 2, strlen($description), $data)
            .pack('nnNN', 0x010F, 2, strlen($make), $data + strlen($description))
            .pack('N', 0).$description.$make;
        $payload = "Exif\0\0".$tiff;
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        $this->open(UploadedFile::fake()->createWithContent('IMG_0001.jpg', substr($jpeg, 0, 2).$app1.substr($jpeg, 2)))
            ->assertSessionHasNoErrors();

        $attachment = ConversationAttachment::query()->firstOrFail();
        $stored = (string) Storage::disk('local')->get($attachment->path);

        $this->assertStringStartsWith("\xFF\xD8\xFF", $stored);
        $this->assertStringNotContainsString('GPSLatitude', $stored);
        $this->assertStringNotContainsString('iPhone', $stored);
        $this->assertSame(strlen($stored), $attachment->size);
    }

    public function test_an_animated_webp_is_refused(): void
    {
        $this->open(UploadedFile::fake()->createWithContent('anim.webp', AnimatedWebp::make()))
            ->assertSessionHasErrors('files.0');

        $this->assertDatabaseCount('conversation_attachments', 0);
    }
}
