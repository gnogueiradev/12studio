<?php

namespace Tests\Feature;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateLayouts;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\PageBuilder\PageBuilderService;
use App\Services\SettingService;
use App\Services\ThemeSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A galeria de media (/admin/media): as imagens da biblioteca e as
 * fotografias dos produtos numa grelha, o detalhe com onde cada uma e usada,
 * e o apagar (uma ou varias) so das da biblioteca que ninguem usa.
 */
class MediaGalleryTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        config(['access.store_open' => true]);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_the_gallery_lists_library_and_product_images_newest_first(): void
    {
        $old = Media::factory()->create(['original_name' => 'antiga.jpg', 'created_at' => Carbon::parse('2026-01-01')]);
        $product = Product::factory()->create(['name' => 'Vaso Onda']);
        $photo = ProductImage::factory()->for($product)->create(['created_at' => Carbon::parse('2026-02-01')]);
        $new = Media::factory()->create(['original_name' => 'nova.jpg', 'created_at' => Carbon::parse('2026-03-01')]);

        // A fotografia de um produto na reciclagem nao entra.
        $trashed = Product::factory()->create();
        ProductImage::factory()->for($trashed)->create();
        $trashed->delete();

        $this->actingAs($this->admin)
            ->get(route('admin.media.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/media/index')
                ->has('items.data', 3)
                ->where('items.data.0.key', 'biblioteca-'.$new->id)
                ->where('items.data.1.key', 'produto-'.$photo->id)
                ->where('items.data.1.product.name', 'Vaso Onda')
                ->where('items.data.1.product.href', route('admin.produtos.edit', $product, false))
                ->where('items.data.2.key', 'biblioteca-'.$old->id)
                ->has('items.data.0.image.srcset')
                ->where('counts.biblioteca', 2)
                ->where('counts.produto', 1)
                ->where('filters.origem', null)
                ->where('detail', null));
    }

    public function test_the_origin_filter_shows_one_source(): void
    {
        Media::factory()->count(2)->create();
        ProductImage::factory()->count(3)->create();

        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['origem' => 'biblioteca']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 2)
                ->where('items.data.0.origin', 'biblioteca')
                ->where('filters.origem', 'biblioteca')
                // As contagens nao dependem do filtro de origem.
                ->where('counts.produto', 3));

        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['origem' => 'produtos']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 3)
                ->where('items.data.0.origin', 'produto'));

        // Um valor desconhecido vale "todas".
        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['origem' => 'outra']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 5)
                ->where('filters.origem', null));
    }

    public function test_the_pages_keep_the_filters_but_not_the_open_detail(): void
    {
        $media = Media::factory()->count(49)->create();

        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['origem' => 'biblioteca', 'ver' => 'biblioteca-'.$media->first()->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 48)
                ->where('items.last_page', 2)
                ->where('detail.id', $media->first()->id)
                ->where('items.next_page_url', fn (string $url): bool => str_contains($url, 'origem=biblioteca') && ! str_contains($url, 'ver=')));
    }

    public function test_the_search_looks_at_name_alt_and_product_name(): void
    {
        Media::factory()->create(['original_name' => 'natal_2026.jpg']);
        Media::factory()->create(['original_name' => 'x.jpg', 'alt' => 'Árvore de Natal']);
        Media::factory()->create(['original_name' => 'verao.jpg']);
        ProductImage::factory()->for(Product::factory()->create(['name' => 'Estrela de Natal']))->create();
        ProductImage::factory()->create(['alt' => 'Presépio de Natal']);
        ProductImage::factory()->create(['alt' => 'Outra coisa']);

        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['q' => 'natal']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('items.data', 4)
                ->where('counts.biblioteca', 2)
                ->where('counts.produto', 2)
                ->where('filters.q', 'natal'));

        // O "_" procura-se a letra, nao como curinga do LIKE.
        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['q' => 'l_2']))
            ->assertInertia(fn (Assert $page) => $page->has('items.data', 1));
    }

    public function test_the_grid_does_not_query_per_image(): void
    {
        $queries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get(route('admin.media.index'))->assertOk();

            return count(DB::getQueryLog());
        };

        Media::factory()->create();
        ProductImage::factory()->create();
        // A primeira visita le as definicoes (ficam em cache).
        $queries();
        $few = $queries();

        Media::factory()->count(10)->create();
        ProductImage::factory()->count(10)->create();

        $this->assertSame($few, $queries());
    }

    public function test_the_detail_of_a_library_image_says_where_it_is_used(): void
    {
        Storage::fake('public');
        $media = Media::factory()->create(['original_name' => 'topo.jpg', 'alt' => 'Vasos']);
        Media::factory()->create();

        $landing = app(PageBuilderService::class)->createLanding(['name' => 'Natal', 'slug' => 'natal']);
        app(PageBuilderService::class)->saveDraft($landing, [['type' => 'text_image', 'settings' => ['image' => $media->id], 'content' => ['pt' => ['title' => 'Olá']]]]);

        app(SettingService::class)->set(ThemeSettings::KEY, app(ThemeSettings::class)->withLogo($media->id));

        app(EmailTemplates::class)->saveLayered('abandoned_cart', [], 0, null, 'pt', TemplateLayouts::clean('abandoned_cart', [
            ['type' => 'image', 'media_id' => $media->id, 'alt' => 'Topo'],
            ['type' => 'intro'],
            ['type' => 'cart_items'],
            ['type' => 'recover_button'],
            ['type' => 'outro'],
        ]), true);

        $campaign = Newsletter::factory()->create([
            'subject' => 'Novidades de dezembro',
            'sections' => [['type' => 'columns', 'columns' => [['media_id' => $media->id, 'title' => 'A'], ['title' => 'B']]]],
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['ver' => 'biblioteca-'.$media->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('detail.key', 'biblioteca-'.$media->id)
                ->where('detail.name', 'topo.jpg')
                ->where('detail.alt', 'Vasos')
                ->where('detail.width', 1600)
                ->where('detail.mime', 'image/jpeg')
                ->where('detail.url', url(Storage::disk('public')->url($media->path)))
                ->where('detail.deletable', false)
                ->has('detail.usages', 4)
                ->where('detail.usages.0', ['type' => 'page', 'label' => 'Natal', 'href' => route('admin.montra.paginas.edit', $landing, false)])
                ->where('detail.usages.1.type', 'theme')
                ->where('detail.usages.2.label', 'Email «Carrinho abandonado»')
                ->where('detail.usages.2.href', route('admin.marketing.templates.edit', 'abandoned_cart', false))
                ->where('detail.usages.3.label', 'Campanha «Novidades de dezembro»')
                ->where('detail.usages.3.href', route('admin.newsletter.edit', $campaign, false)));
    }

    public function test_the_detail_of_a_product_photo_links_to_the_product(): void
    {
        Storage::fake('public');
        $product = Product::factory()->create(['name' => 'Vaso Onda']);
        $photo = ProductImage::factory()->for($product)->primary()->create(['alt' => 'De lado']);
        Storage::disk('public')->put($photo->path, str_repeat('x', 2048));

        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['ver' => 'produto-'.$photo->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('detail.origin', 'produto')
                ->where('detail.name', 'Vaso Onda')
                ->where('detail.size', 2048)
                ->where('detail.primary', true)
                ->where('detail.deletable', false)
                ->where('detail.usages', [])
                ->where('detail.product.href', route('admin.produtos.edit', $product, false)));

        // Uma chave que nao serve (ou de uma imagem que ja nao existe) nao abre nada.
        foreach (['produto-999', 'biblioteca-999', 'outra-1', 'biblioteca-x'] as $key) {
            $this->actingAs($this->admin)
                ->get(route('admin.media.index', ['ver' => $key]))
                ->assertInertia(fn (Assert $page) => $page->where('detail', null));
        }
    }

    public function test_an_image_used_by_an_email_is_not_deleted(): void
    {
        Storage::fake('public');
        $media = Media::factory()->create();

        $campaign = Newsletter::factory()->create([
            'subject' => 'Saldos',
            'sections' => [['type' => 'image', 'media_id' => $media->id, 'alt' => '']],
        ]);

        $this->actingAs($this->admin)
            ->from(route('admin.media.index'))
            ->delete(route('admin.montra.media.destroy', $media))
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHasErrors(['media' => 'Esta imagem está a ser usada em: Campanha «Saldos». Tira-a de lá primeiro.']);

        $this->assertNotNull($media->fresh());

        // Uma campanha cancelada antes de sair ja nao conta.
        $campaign->update(['status' => Newsletter::STATUS_CANCELLED]);

        $this->actingAs($this->admin)
            ->delete(route('admin.montra.media.destroy', $media))
            ->assertSessionHasNoErrors();

        $this->assertNull($media->fresh());
    }

    public function test_several_library_images_are_deleted_at_once_and_the_ones_in_use_stay(): void
    {
        Storage::fake('public');
        $free = Media::factory()->count(2)->create();
        $used = Media::factory()->create(['original_name' => 'logo.png']);
        foreach ([...$free, $used] as $media) {
            Storage::disk('public')->put($media->path, 'x');
        }
        app(SettingService::class)->set(ThemeSettings::KEY, app(ThemeSettings::class)->withLogo($used->id));

        $this->actingAs($this->admin)
            ->from(route('admin.media.index'))
            ->delete(route('admin.media.apagar'), ['ids' => [...$free->pluck('id')->all(), $used->id]])
            ->assertRedirect(route('admin.media.index'))
            ->assertSessionHasErrors(['media' => 'Ficou 1 por estar em uso: logo.png (Tema). Tira-a de lá primeiro.']);

        foreach ($free as $media) {
            $this->assertNull($media->fresh());
            Storage::disk('public')->assertMissing($media->path);
        }
        $this->assertNotNull($used->fresh());
        Storage::disk('public')->assertExists($used->path);

        // Sem nenhuma em uso, nao ha erro.
        $more = Media::factory()->count(2)->create();

        $this->actingAs($this->admin)
            ->delete(route('admin.media.apagar'), ['ids' => $more->pluck('id')->all()])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Media::query()->count());
    }

    public function test_the_bulk_delete_never_touches_product_photos(): void
    {
        $photo = ProductImage::factory()->create();

        // Os ids sao sempre de Media: o da fotografia nao existe na biblioteca.
        $this->actingAs($this->admin)
            ->delete(route('admin.media.apagar'), ['ids' => [$photo->id]])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($photo->fresh());

        $this->actingAs($this->admin)
            ->delete(route('admin.media.apagar'), ['ids' => []])
            ->assertSessionHasErrors('ids');
    }

    public function test_only_admins_see_and_delete(): void
    {
        $media = Media::factory()->create();

        $this->get(route('admin.media.index'))->assertRedirect(route('login'));

        // Um cliente nem chega ao backoffice; a equipa de producao da 403.
        $this->actingAs(User::factory()->create())
            ->get(route('admin.media.index'))
            ->assertRedirect(route('login'));

        $production = User::factory()->production()->create();
        $this->actingAs($production)->get(route('admin.media.index'))->assertForbidden();
        $this->actingAs($production)->delete(route('admin.media.apagar'), ['ids' => [$media->id]])->assertForbidden();
        $this->actingAs($production)->patch(route('admin.montra.media.update', $media), ['alt' => 'x'])->assertForbidden();
        $this->actingAs($production)->delete(route('admin.montra.media.destroy', $media))->assertForbidden();

        $this->assertNotNull($media->fresh());
    }

    public function test_the_old_library_page_redirects_to_the_gallery(): void
    {
        $this->actingAs($this->admin)
            ->get(route('admin.montra.media.index'))
            ->assertRedirect(route('admin.media.index', ['origem' => 'biblioteca']));

        $this->actingAs($this->admin)
            ->get(route('admin.media.index', ['origem' => 'biblioteca']))
            ->assertOk();
    }
}
