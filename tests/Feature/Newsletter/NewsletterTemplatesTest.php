<?php

namespace Tests\Feature\Newsletter;

use App\Email\Templates\EmailTemplates;
use App\Models\EmailTemplate;
use App\Models\Newsletter;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Os modelos de newsletter: guarda-se uma newsletter como modelo e comeca-se
 * outra a partir dele.
 */
class NewsletterTemplatesTest extends TestCase
{
    use RefreshDatabase;

    public function test_save_as_template_and_start_a_newsletter_from_it(): void
    {
        $admin = User::factory()->admin()->create();
        PromoCode::factory()->create(['code' => 'NATAL10']);
        $sections = [
            ['type' => 'heading', 'text' => 'Olá'],
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => 'Para ti'],
            ['type' => 'divider'],
        ];
        $newsletter = Newsletter::factory()->create([
            'subject' => 'Novidades de dezembro',
            'preheader' => 'Há um código',
            'sections' => $sections,
        ]);

        $this->actingAs($admin);

        // O nome tem de 1 a 80 caracteres.
        foreach (['', '   ', str_repeat('a', 81)] as $name) {
            $this->post(route('admin.newsletter.save-template', $newsletter), ['name' => $name])
                ->assertSessionHasErrors('name');
        }
        $this->assertDatabaseCount('email_templates', 0);

        $this->from(route('admin.newsletter.edit', $newsletter))
            ->post(route('admin.newsletter.save-template', $newsletter), ['name' => ' Mensal '])
            ->assertRedirect(route('admin.newsletter.edit', $newsletter))
            ->assertSessionHasNoErrors();

        $template = EmailTemplate::query()->sole();
        $this->assertSame(EmailTemplate::TYPE_BLOCKS, $template->type);
        $this->assertNull($template->key);
        $this->assertSame('Mensal', $template->name);
        $this->assertSame('Novidades de dezembro', $template->subject);
        $this->assertSame('Há um código', $template->preheader);
        $this->assertSame(['sections' => $sections], $template->content);
        $this->assertSame($admin->id, $template->updated_by);
        $this->assertSame(1, $template->revisions()->count());

        // Um template do catalogo (layered) nao e um modelo.
        app(EmailTemplates::class)->saveLayered('order_shipped', ['subject' => 'Já seguiu'], 0, $admin);
        $layered = EmailTemplate::query()->where('type', EmailTemplate::TYPE_LAYERED)->sole();

        $this->get(route('admin.newsletter.create', ['modelo' => $template->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/newsletter/create', false)
                ->where('templates', [['id' => $template->id, 'name' => 'Mensal']])
                ->where('fromTemplate.id', $template->id)
                ->where('fromTemplate.name', 'Mensal')
                ->where('fromTemplate.subject', 'Novidades de dezembro')
                ->where('fromTemplate.preheader', 'Há um código')
                ->where('fromTemplate.sections', $sections));

        // Um id que nao e de um modelo e ignorado: comeca em branco.
        foreach ([$layered->id, 999, 'abc'] as $unknown) {
            $this->get(route('admin.newsletter.create', ['modelo' => $unknown]))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->where('templates', [['id' => $template->id, 'name' => 'Mensal']])
                    ->where('fromTemplate', null));
        }

        // A newsletter nova grava-se a partir do que o modelo encheu.
        $this->post(route('admin.newsletter.store'), [
            'subject' => 'Novidades de dezembro',
            'preheader' => 'Há um código',
            'sections' => $sections,
        ])->assertSessionHasNoErrors();

        $this->assertSame($sections, Newsletter::query()->latest('id')->firstOrFail()->sections);
    }

    public function test_saving_as_template_says_which_section_is_wrong(): void
    {
        $promoCode = PromoCode::factory()->create(['code' => 'NATAL10']);
        $newsletter = Newsletter::factory()->create(['sections' => [
            ['type' => 'heading', 'text' => 'Olá'],
            ['type' => 'coupon', 'code' => 'NATAL10', 'text' => 'Para ti'],
        ]]);

        // O cupao deixou de servir depois de a newsletter ser gravada.
        $promoCode->update(['is_active' => false]);

        $this->actingAs(User::factory()->admin()->create())
            ->post(route('admin.newsletter.save-template', $newsletter), ['name' => 'Mensal'])
            ->assertSessionHasErrors([
                'sections.1.code' => 'Há uma secção inválida: O cupão NATAL10 já não é válido. Este código não está ativo.',
            ]);

        $this->assertDatabaseCount('email_templates', 0);
    }

    public function test_production_staff_cannot_save_templates(): void
    {
        $newsletter = Newsletter::factory()->create();

        $this->actingAs(User::factory()->production()->create())
            ->post(route('admin.newsletter.save-template', $newsletter), ['name' => 'Mensal'])
            ->assertForbidden();

        // Um cliente: 403 ou para fora, como no resto do backoffice.
        $status = $this->actingAs(User::factory()->create())
            ->post(route('admin.newsletter.save-template', $newsletter), ['name' => 'Mensal'])
            ->getStatusCode();
        $this->assertContains($status, [302, 403]);

        $this->assertDatabaseCount('email_templates', 0);
    }
}
