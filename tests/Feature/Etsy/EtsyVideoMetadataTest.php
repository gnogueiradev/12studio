<?php

namespace Tests\Feature\Etsy;

use App\Etsy\EtsyListingSync;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * Revisao de seguranca de 2026-12-10: o video do anuncio da Etsy fica no
 * disco publico, e um video do telemovel leva a localizacao GPS e o modelo.
 * Com o ffmpeg, os metadados saem ao chegar (sem reencodar); sem ele, o
 * video fica como veio e fica um aviso no registo.
 */
class EtsyVideoMetadataTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_ffmpeg_strips_the_metadata_in_place(): void
    {
        config(['etsy.listing.ffmpeg' => '/usr/bin/ffmpeg']);

        // O ffmpeg falso escreve o ficheiro limpo onde o verdadeiro o poria.
        Process::fake(function (PendingProcess $process) {
            $command = (array) $process->command;
            file_put_contents((string) end($command), 'video-sem-metadados');

            return Process::result();
        });

        $listing = app(EtsyListingSync::class)->storeVideo(
            Product::factory()->create(),
            UploadedFile::fake()->createWithContent('vaso.mp4', 'video-com-gps'),
        );

        $this->assertSame('video-sem-metadados', Storage::disk('public')->get((string) $listing->video_path));
        $this->assertCount(1, Storage::disk('public')->files('etsy-videos'));

        Process::assertRan(function (PendingProcess $process) use ($listing): bool {
            $command = (array) $process->command;

            return $command[0] === '/usr/bin/ffmpeg'
                && in_array(Storage::disk('public')->path((string) $listing->video_path), $command, true)
                && str_contains(implode(' ', $command), '-map_metadata -1')
                && str_contains(implode(' ', $command), '-c copy');
        });
    }

    public function test_a_failing_ffmpeg_keeps_the_video_and_logs(): void
    {
        config(['etsy.listing.ffmpeg' => '/usr/bin/ffmpeg']);
        Process::fake(fn () => Process::result(errorOutput: 'moov atom not found', exitCode: 1));
        Log::spy();

        $listing = app(EtsyListingSync::class)->storeVideo(
            Product::factory()->create(),
            UploadedFile::fake()->createWithContent('vaso.mp4', 'video-com-gps'),
        );

        $this->assertSame('video-com-gps', Storage::disk('public')->get((string) $listing->video_path));
        $this->assertCount(1, Storage::disk('public')->files('etsy-videos'));
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'ffmpeg'))->once();
    }

    public function test_without_ffmpeg_the_video_is_kept_and_logged(): void
    {
        if ((new ExecutableFinder)->find('ffmpeg') !== null) {
            $this->markTestSkipped('Esta maquina tem ffmpeg no PATH.');
        }

        config(['etsy.listing.ffmpeg' => null]);
        Process::fake();
        Log::spy();

        $listing = app(EtsyListingSync::class)->storeVideo(
            Product::factory()->create(),
            UploadedFile::fake()->createWithContent('vaso.mp4', 'video-com-gps'),
        );

        $this->assertSame('video-com-gps', Storage::disk('public')->get((string) $listing->video_path));
        Process::assertNothingRan();
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message): bool => str_contains($message, 'sem ffmpeg'))->once();
    }
}
