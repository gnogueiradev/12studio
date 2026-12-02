<?php

namespace Tests\Feature\Newsletter;

use App\Mail\NewsletterMail;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Product;
use App\Models\User;
use App\Models\Variant;
use App\Newsletter\NewsletterRenderer;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class NewsletterAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function onSale(string $name, int $price = 1500): Product
    {
        $product = Product::factory()->create(['name' => $name]);
        Variant::factory()->for($product)->isDefault()->create(['price_cents' => $price]);

        return $product;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function form(array $overrides = []): array
    {
        return [
            'subject' => 'Novidades de novembro',
            'preheader' => 'Há coisas novas',
            'sections' => [
                ['type' => 'heading', 'text' => 'Olá'],
                ['type' => 'text', 'html' => '<p>Bem-vindos</p>'],
            ],
            ...$overrides,
        ];
    }

    public function test_only_admins_reach_it(): void
    {
        $newsletter = Newsletter::factory()->create();

        $this->get(route('admin.newsletter.index'))->assertRedirect('/login');

        foreach ([User::factory()->production()->create(), User::factory()->create()] as $user) {
            foreach ([
                $this->actingAs($user)->get(route('admin.newsletter.index')),
                $this->actingAs($user)->post(route('admin.newsletter.store'), $this->form()),
                $this->actingAs($user)->get(route('admin.newsletter.preview', $newsletter)),
                $this->actingAs($user)->post(route('admin.newsletter.test', $newsletter)),
            ] as $response) {
                // 403 para a producao, redirect para um cliente.
                $this->assertContains($response->getStatusCode(), [302, 403]);
            }
        }

        $this->assertDatabaseCount('newsletters', 1);
    }

    public function test_the_pages_open(): void
    {
        $newsletter = Newsletter::factory()->create();
        $this->actingAs($this->admin());

        $this->get(route('admin.newsletter.create'))->assertOk();
        $this->get(route('admin.newsletter.edit', $newsletter))->assertInertia(fn (Assert $page) => $page
            ->component('admin/newsletter/edit', false)
            ->where('campaign.id', $newsletter->id));
    }

    public function test_a_draft_is_saved_with_clean_sections(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post(route('admin.newsletter.store'), $this->form([
                'sections' => [
                    ['type' => 'text', 'html' => '<p>Olá</p><script>alert(1)</script>'],
                    ['type' => 'button', 'label' => 'Ver a loja', 'url' => '/produtos'],
                ],
            ]))
            ->assertRedirect();

        $newsletter = Newsletter::query()->firstOrFail();
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->status);
        $this->assertSame($admin->id, $newsletter->created_by);
        $this->assertNull($newsletter->html);
        $this->assertStringNotContainsString('script', $newsletter->sections[0]['html']);
        $this->assertStringContainsString('Olá', $newsletter->sections[0]['html']);
    }

    public function test_an_unsafe_button_url_is_refused_with_its_path(): void
    {
        $this->actingAs($this->admin());

        foreach (['javascript:alert(1)', '//evil.com', 'http://insecure.test', '/\\evil.com', 'mailto:a@b.pt'] as $url) {
            $this->post(route('admin.newsletter.store'), $this->form([
                'sections' => [
                    ['type' => 'heading', 'text' => 'Um'],
                    ['type' => 'button', 'label' => 'Ir', 'url' => $url],
                ],
            ]))->assertSessionHasErrors('sections.1.url');
        }

        $this->assertDatabaseCount('newsletters', 0);
    }

    public function test_more_than_6_products_or_30_sections_are_refused(): void
    {
        $this->actingAs($this->admin());
        $ids = [];
        foreach (range(1, 7) as $n) {
            $ids[] = $this->onSale("Produto {$n}")->id;
        }

        $this->post(route('admin.newsletter.store'), $this->form([
            'sections' => [['type' => 'products', 'product_ids' => $ids]],
        ]))->assertSessionHasErrors('sections.0.product_ids');

        $this->post(route('admin.newsletter.store'), $this->form([
            'sections' => [['type' => 'products', 'product_ids' => []]],
        ]))->assertSessionHasErrors('sections.0.product_ids');

        $this->post(route('admin.newsletter.store'), $this->form([
            'sections' => array_fill(0, 31, ['type' => 'heading', 'text' => 'Olá']),
        ]))->assertSessionHasErrors('sections');

        $this->assertDatabaseCount('newsletters', 0);
    }

    public function test_an_unknown_type_and_a_missing_image_are_refused(): void
    {
        $this->actingAs($this->admin());

        $this->post(route('admin.newsletter.store'), $this->form([
            'sections' => [['type' => 'video', 'url' => 'https://x.test']],
        ]))->assertSessionHasErrors('sections.0.type');

        $this->post(route('admin.newsletter.store'), $this->form([
            'sections' => [['type' => 'image', 'media_id' => 9999, 'alt' => 'x']],
        ]))->assertSessionHasErrors('sections.0.media_id');
    }

    public function test_a_draft_is_updated_and_deleted(): void
    {
        $newsletter = Newsletter::factory()->create();
        $this->actingAs($this->admin());

        $this->put(route('admin.newsletter.update', $newsletter), $this->form(['subject' => 'Outro assunto']))
            ->assertRedirect();
        $this->assertSame('Outro assunto', $newsletter->fresh()->subject);

        $this->delete(route('admin.newsletter.destroy', $newsletter))->assertRedirect(route('admin.newsletter.index'));
        $this->assertDatabaseCount('newsletters', 0);
    }

    public function test_a_sent_newsletter_cannot_be_edited_or_deleted(): void
    {
        $this->actingAs($this->admin());

        foreach ([Newsletter::STATUS_SENDING, Newsletter::STATUS_SENT] as $status) {
            $newsletter = Newsletter::factory()->create(['status' => $status, 'subject' => 'Original']);

            $this->put(route('admin.newsletter.update', $newsletter), $this->form(['subject' => 'Mudado']))->assertForbidden();
            $this->delete(route('admin.newsletter.destroy', $newsletter))->assertForbidden();

            $this->assertSame('Original', $newsletter->fresh()->subject);
        }
    }

    public function test_the_preview_renders_the_products_on_sale_only(): void
    {
        $first = $this->onSale('Porta-chaves Lua', 1290);
        $gone = $this->onSale('Produto Arquivado', 500);
        $gone->update(['status' => 'archived']);
        $third = $this->onSale('Vaso Sol', 2000);
        Variant::factory()->for($third)->create(['price_cents' => 3000]);

        $newsletter = Newsletter::factory()->create([
            'subject' => 'Novidades',
            'sections' => [
                ['type' => 'heading', 'text' => 'Chegou'],
                ['type' => 'products', 'product_ids' => [$third->id, $gone->id, $first->id]],
            ],
        ]);

        $response = $this->actingAs($this->admin())->get(route('admin.newsletter.preview', $newsletter));

        $response->assertOk();
        $this->assertStringContainsString('text/html', (string) $response->headers->get('Content-Type'));
        $this->assertSame('SAMEORIGIN', $response->headers->get('X-Frame-Options'));
        $response->assertSeeInOrder(['Vaso Sol', 'desde 20,00', 'Porta-chaves Lua', '12,90']);
        $response->assertDontSee('Produto Arquivado');
        $response->assertSee(rtrim((string) config('app.url'), '/').'/produtos/'.$first->slug, false);
        // Nenhum link vivo: so ha de sair e de preferencias por destinatario.
        $response->assertDontSee('__UNSUBSCRIBE_URL__', false);
        $response->assertDontSee('__PREFERENCES_URL__', false);
        $response->assertSee('href="#"', false);
        $response->assertDontSee('/email/preferencias/', false);
    }

    public function test_a_products_section_without_products_on_sale_renders_nothing(): void
    {
        $gone = $this->onSale('Produto Arquivado');
        $gone->update(['status' => 'archived']);

        $newsletter = Newsletter::factory()->create([
            'sections' => [
                ['type' => 'heading', 'text' => 'Titulo dos produtos'],
                ['type' => 'products', 'product_ids' => [$gone->id, 99999]],
            ],
        ]);

        $rendered = app(NewsletterRenderer::class)->render($newsletter);

        $this->assertStringNotContainsString('Produto Arquivado', $rendered['html']);
        $this->assertStringNotContainsString('newsletter-products', $rendered['html']);
        $this->assertStringNotContainsString('Produto Arquivado', $rendered['text']);
    }

    public function test_images_and_links_are_absolute(): void
    {
        $media = Media::factory()->create(['path' => 'media/foto.jpg']);
        $newsletter = Newsletter::factory()->create([
            'sections' => [
                ['type' => 'image', 'media_id' => $media->id, 'alt' => 'Uma foto'],
                ['type' => 'button', 'label' => 'Ver tudo', 'url' => '/produtos'],
                ['type' => 'button', 'label' => 'Fora', 'url' => 'https://exemplo.pt/x'],
            ],
        ]);

        $rendered = app(NewsletterRenderer::class)->render($newsletter);
        $base = rtrim((string) config('app.url'), '/');

        $this->assertStringContainsString('src="'.$base.'/storage/media/foto.jpg"', $rendered['html']);
        $this->assertStringContainsString('href="'.$base.'/produtos"', $rendered['html']);
        $this->assertStringContainsString('href="https://exemplo.pt/x"', $rendered['html']);
        $this->assertStringContainsString('Ver tudo: '.$base.'/produtos', $rendered['text']);
    }

    public function test_relative_links_in_the_text_become_absolute(): void
    {
        $newsletter = Newsletter::factory()->create([
            'sections' => [
                ['type' => 'text', 'html' => '<p>Vê <a href="/produtos/lua">a Lua</a>, <a href="//cdn.exemplo.pt/x">o cdn</a>, <a href="https://exemplo.pt/y">fora</a> e <a href="mailto:ola@exemplo.pt">escreve</a>.</p>'],
            ],
        ]);

        $rendered = app(NewsletterRenderer::class)->render($newsletter);
        $base = rtrim((string) config('app.url'), '/');

        $this->assertStringContainsString('href="'.$base.'/produtos/lua"', $rendered['html']);
        $this->assertStringNotContainsString('href="/produtos/lua"', $rendered['html']);
        $this->assertStringContainsString('a Lua ('.$base.'/produtos/lua)', $rendered['text']);
        // So o que comeca por uma barra: o resto fica como esta.
        $this->assertStringContainsString('href="//cdn.exemplo.pt/x"', $rendered['html']);
        $this->assertStringContainsString('href="https://exemplo.pt/y"', $rendered['html']);
        $this->assertStringContainsString('href="mailto:ola@exemplo.pt"', $rendered['html']);
    }

    public function test_the_test_send_goes_to_the_admin_only(): void
    {
        Mail::fake();
        $admin = $this->admin();
        NewsletterSubscription::factory()->create();
        $newsletter = Newsletter::factory()->create(['subject' => 'Novidades']);

        $this->actingAs($admin)
            ->post(route('admin.newsletter.test', $newsletter))
            ->assertRedirect();

        Mail::assertSent(NewsletterMail::class, 1);
        Mail::assertSent(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo($admin->email)
            && str_starts_with($mail->subject, '[Teste] Novidades')
            && $mail->unsubscribeUrl === rtrim((string) config('app.url'), '/').'/');

        $newsletter->refresh();
        $this->assertSame(0, $newsletter->recipients_count);
        $this->assertSame(Newsletter::STATUS_DRAFT, $newsletter->status);
        $this->assertNull($newsletter->html);
    }

    public function test_the_mail_replaces_the_marker_and_carries_the_unsubscribe_headers(): void
    {
        $mail = new NewsletterMail('Assunto', 'Pré', '<a href="__UNSUBSCRIBE_URL__">sair</a>', 'sair: __UNSUBSCRIBE_URL__', 'https://loja.test/sair/1');

        $mail->assertSeeInHtml('https://loja.test/sair/1', false);
        $mail->assertDontSeeInHtml('__UNSUBSCRIBE_URL__', false);
        $mail->assertSeeInText('sair: https://loja.test/sair/1');
        $this->assertSame('<https://loja.test/sair/1>', $mail->headers()->text['List-Unsubscribe']);
        $this->assertSame('List-Unsubscribe=One-Click', $mail->headers()->text['List-Unsubscribe-Post']);
        $this->assertNotInstanceOf(ShouldQueue::class, $mail);
    }

    public function test_the_mail_replaces_the_preferences_marker(): void
    {
        $html = '<a href="__PREFERENCES_URL__">temas</a>';
        $text = 'temas: __PREFERENCES_URL__';

        $mail = new NewsletterMail('Assunto', 'Pré', $html, $text, 'https://loja.test/sair/1', 'https://loja.test/email/preferencias/1');
        $mail->assertSeeInHtml('https://loja.test/email/preferencias/1', false);
        $mail->assertSeeInText('temas: https://loja.test/email/preferencias/1');
        $mail->assertDontSeeInHtml('__PREFERENCES_URL__', false);

        // Sem o link (o teste do admin): fica o endereco da loja.
        $inert = new NewsletterMail('Assunto', 'Pré', $html, $text, 'https://loja.test/sair/1');
        $inert->assertSeeInText('temas: '.rtrim((string) config('app.url'), '/').'/');
    }

    public function test_the_list_shows_each_campaigns_language(): void
    {
        Newsletter::factory()->create(['locale' => null]);
        Newsletter::factory()->create(['locale' => 'en']);

        $this->actingAs($this->admin())
            ->get(route('admin.newsletter.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('newsletters.0.language', 'Inglês')
                ->where('newsletters.1.language', 'Todas, em português'));
    }

    public function test_the_list_shows_the_confirmed_count(): void
    {
        NewsletterSubscription::factory()->count(2)->create();
        NewsletterSubscription::factory()->pending()->create();
        NewsletterSubscription::factory()->unsubscribed()->create();
        Newsletter::factory()->create(['status' => Newsletter::STATUS_SENT, 'finished_at' => '2026-11-01 10:00:00']);

        $this->actingAs($this->admin())
            ->get(route('admin.newsletter.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/newsletter/index', false)
                ->where('confirmedCount', 2)
                ->has('newsletters', 1)
                ->whereNot('lastSentAt', null));
    }
}
