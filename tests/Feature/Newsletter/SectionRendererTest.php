<?php

namespace Tests\Feature\Newsletter;

use App\Email\Sections\SectionRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class SectionRendererTest extends TestCase
{
    use RefreshDatabase;

    public function test_prose_transforms_what_the_owner_wrote_and_nothing_else(): void
    {
        $renderer = app(SectionRenderer::class);
        $section = ['type' => 'heading', 'text' => 'Olá {nome}'];
        $prose = fn (string $text): string => str_replace('{nome}', 'Ana', $text);

        $this->assertSame('OLÁ {NOME}', $renderer->render($section, 'pt', new Collection)['text']);
        $this->assertSame('OLÁ ANA', $renderer->render($section, 'pt', new Collection, $prose)['text']);
        $this->assertStringContainsString('Olá Ana', $renderer->render($section, 'pt', new Collection, $prose)['html']);

        $this->assertNull($renderer->render(['type' => 'desconhecido'], 'pt', new Collection));
    }
}
