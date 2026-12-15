<?php

namespace Tests\Feature\Marketing;

use App\Email\EmailFamily;
use App\Email\Tracking\ClickTracking;
use App\Marketing\ContactKey;
use App\Models\AutomationRun;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * A pagina dos emails enviados: tudo o que a loja mandou (menos a familia
 * interna e a equipa), com filtros, cliques e o detalhe de cada um.
 */
class SentEmailsPageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    private function email(array $attributes = []): OutboundEmail
    {
        return OutboundEmail::factory()->create($attributes + [
            'status' => OutboundEmail::STATUS_SENT,
            'sent_at' => '2026-12-10 10:00:00',
        ]);
    }

    public function test_lists_every_family_but_internal_newest_first(): void
    {
        $this->email(['email' => 'a@exemplo.pt', 'family' => EmailFamily::TRANSACTIONAL, 'sent_at' => '2026-12-01 10:00:00']);
        $this->email(['email' => 'b@exemplo.pt', 'family' => EmailFamily::CUSTOMER, 'sent_at' => '2026-12-03 10:00:00']);
        $this->email(['email' => 'c@exemplo.pt', 'family' => EmailFamily::MARKETING, 'sent_at' => '2026-12-02 10:00:00']);
        $this->email(['email' => 'd@exemplo.pt', 'family' => EmailFamily::INTERNAL, 'sent_at' => '2026-12-04 10:00:00']);

        $this->actingAs($this->admin())
            ->get(route('admin.marketing.emails.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/marketing/emails')
                ->has('emails.data', 3)
                ->where('emails.data.0.email', 'b@exemplo.pt')
                ->where('emails.data.1.email', 'c@exemplo.pt')
                ->where('emails.data.2.email', 'a@exemplo.pt')
                ->where('detail', null));
    }

    public function test_staff_emails_never_appear(): void
    {
        $staff = User::factory()->admin()->create(['email' => 'Equipa@Exemplo.pt']);
        $this->email(['email' => 'equipa@exemplo.pt']);
        $this->email(['email' => 'cliente@exemplo.pt']);

        $this->actingAs($staff)
            ->get(route('admin.marketing.emails.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('emails.data', 1)
                ->where('emails.data.0.email', 'cliente@exemplo.pt'));

        $this->actingAs($staff)
            ->get(route('admin.marketing.emails.index', ['q' => 'equipa@exemplo.pt']))
            ->assertInertia(fn (Assert $page) => $page->has('emails.data', 0));
    }

    public function test_filters_by_family_status_kind_and_dates(): void
    {
        $this->email(['email' => 'a@exemplo.pt', 'family' => EmailFamily::MARKETING, 'kind' => 'newsletter', 'sent_at' => '2026-12-10 23:30:00']);
        $this->email(['email' => 'b@exemplo.pt', 'family' => EmailFamily::CUSTOMER, 'kind' => 'abandoned_cart', 'sent_at' => '2026-12-11 00:30:00']);
        $this->email(['email' => 'c@exemplo.pt', 'family' => EmailFamily::CUSTOMER, 'kind' => 'care_tips', 'status' => OutboundEmail::STATUS_FAILED, 'sent_at' => null, 'created_at' => '2026-12-05 09:00:00']);
        $admin = $this->admin();

        $emails = fn (array $query): array => collect(
            $this->actingAs($admin)
                ->get(route('admin.marketing.emails.index', $query))
                ->assertOk()
                ->viewData('page')['props']['emails']['data'],
        )->pluck('email')->sort()->values()->all();

        $this->assertSame(['b@exemplo.pt', 'c@exemplo.pt'], $emails(['familia' => 'customer']));
        $this->assertSame(['c@exemplo.pt'], $emails(['estado' => 'failed']));
        $this->assertSame(['b@exemplo.pt'], $emails(['tipo' => 'abandoned_cart']));
        // Em Lisboa (hora de inverno = UTC) o dia 10 acaba a meia-noite.
        $this->assertSame(['a@exemplo.pt'], $emails(['de' => '2026-12-10', 'ate' => '2026-12-10']));
        $this->assertSame(['b@exemplo.pt'], $emails(['de' => '2026-12-11']));
        // Sem `sent_at` conta o `created_at`.
        $this->assertSame(['c@exemplo.pt'], $emails(['ate' => '2026-12-05']));
        $this->assertSame(['a@exemplo.pt'], $emails(['q' => 'a@exemplo.pt']));
        $this->assertSame(['a@exemplo.pt'], $emails(['q' => 'A@']));
    }

    public function test_the_person_filter_uses_a_contact_key_and_a_tampered_key_is_404(): void
    {
        $this->email(['email' => 'ana@exemplo.pt']);
        $this->email(['email' => 'rui@exemplo.pt']);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index', ['pessoa' => ContactKey::encode('ana@exemplo.pt')]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('emails.data', 1)
                ->where('emails.data.0.email', 'ana@exemplo.pt'));

        // Um carater trocado a meio do payload cifrado.
        $key = ContactKey::encode('ana@exemplo.pt');
        $tampered = substr_replace($key, $key[20] === 'A' ? 'B' : 'A', 20, 1);

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index', ['pessoa' => $tampered]))
            ->assertNotFound();
    }

    public function test_source_filter_and_label_for_automations_and_newsletters(): void
    {
        $run = AutomationRun::factory()->create(['automation' => 'abandoned_cart', 'step' => 1, 'email' => 'ana@exemplo.pt']);
        $other = AutomationRun::factory()->create(['automation' => 'care_tips', 'step' => 1, 'email' => 'rui@exemplo.pt']);
        $newsletter = Newsletter::factory()->create(['subject' => 'Novidades de dezembro']);
        $this->email(['email' => 'ana@exemplo.pt', 'kind' => 'abandoned_cart', 'source_type' => OutboundEmail::SOURCE_AUTOMATION, 'source_id' => $run->id, 'automation_run_id' => $run->id]);
        $this->email(['email' => 'rui@exemplo.pt', 'kind' => 'care_tips', 'source_type' => OutboundEmail::SOURCE_AUTOMATION, 'source_id' => $other->id, 'automation_run_id' => $other->id]);
        $this->email(['email' => 'eva@exemplo.pt', 'family' => EmailFamily::MARKETING, 'kind' => 'newsletter', 'source_type' => OutboundEmail::SOURCE_NEWSLETTER, 'source_id' => $newsletter->id]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index', ['origem' => 'automation:abandoned_cart']))
            ->assertInertia(fn (Assert $page) => $page
                ->has('emails.data', 1)
                ->where('emails.data.0.email', 'ana@exemplo.pt')
                ->where('emails.data.0.sourceLabel', 'Carrinho abandonado'));

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index', ['origem' => 'newsletter:'.$newsletter->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('emails.data', 1)
                ->where('emails.data.0.email', 'eva@exemplo.pt')
                ->where('emails.data.0.sourceLabel', 'Novidades de dezembro')
                ->has('sources.automations')
                ->where('sources.newsletters.0.value', 'newsletter:'.$newsletter->id));
    }

    public function test_known_contacts_get_a_key_and_strangers_do_not(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $this->email(['email' => 'ana@exemplo.pt']);
        $this->email(['email' => 'estranho@exemplo.pt']);

        $this->actingAs($this->admin())
            ->get(route('admin.marketing.emails.index'))
            ->assertInertia(function (Assert $page): void {
                $rows = collect($page->toArray()['props']['emails']['data'])->keyBy('email');

                $this->assertNotNull($rows['ana@exemplo.pt']['contactKey']);
                $this->assertSame('ana@exemplo.pt', ContactKey::decode($rows['ana@exemplo.pt']['contactKey']));
                $this->assertNull($rows['estranho@exemplo.pt']['contactKey']);
                $this->assertNull($rows['estranho@exemplo.pt']['name']);
            });
    }

    public function test_clicks_are_hidden_when_tracking_is_off(): void
    {
        $email = $this->email(['email' => 'ana@exemplo.pt']);
        EmailLink::factory()->create(['outbound_email_id' => $email->id, 'clicks' => 2]);
        EmailLink::factory()->create(['outbound_email_id' => $email->id, 'clicks' => 3]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('clickTracking', false)
                ->where('emails.data.0.clicks', null));

        app(ClickTracking::class)->enable();

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('clickTracking', true)
                ->where('emails.data.0.clicks', 5));
    }

    public function test_detail_loads_only_with_ver(): void
    {
        $email = $this->email([
            'email' => 'ana@exemplo.pt',
            'kind' => 'abandoned_cart',
            'attempts' => 2,
            'provider_message_id' => 'msg-1',
            'template_version' => 4,
            'locale' => 'pt',
            'variant' => 'b',
        ]);
        EmailLink::factory()->create(['outbound_email_id' => $email->id, 'url' => 'https://loja.test/carrinho', 'clicks' => 3]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index'))
            ->assertInertia(fn (Assert $page) => $page->where('detail', null));

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index', ['ver' => $email->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('detail.attempts', 2)
                ->where('detail.providerMessageId', 'msg-1')
                ->where('detail.templateVersion', 4)
                ->where('detail.locale', 'pt')
                ->where('detail.variant', 'b')
                ->has('detail.links', 1)
                ->where('detail.links.0.url', 'https://loja.test/carrinho')
                ->where('detail.links.0.clicks', 3)
                ->where('detail.templatePreviewUrl', route('admin.marketing.templates.preview', 'abandoned_cart')));
    }

    public function test_detail_of_an_internal_or_staff_email_is_empty(): void
    {
        $internal = $this->email(['family' => EmailFamily::INTERNAL]);
        User::factory()->production()->create(['email' => 'Oficina@Exemplo.pt']);
        $staff = $this->email(['email' => 'oficina@exemplo.pt', 'family' => EmailFamily::CUSTOMER]);
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index', ['ver' => $internal->id]))
            ->assertInertia(fn (Assert $page) => $page->where('detail', null));

        $this->actingAs($admin)
            ->get(route('admin.marketing.emails.index', ['ver' => $staff->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('emails.data', 0)
                ->where('detail', null));
    }

    public function test_bad_query_strings_are_ignored(): void
    {
        $this->email(['email' => 'a@exemplo.pt']);
        $this->email(['email' => 'b@exemplo.pt', 'family' => EmailFamily::MARKETING]);

        $this->actingAs($this->admin())
            ->get('/admin/marketing/emails?estado[]=x&de=ontem&familia=internal&tipo=../x&ver=abc&origem=talvez&ate=2026-02-31&q[]=x&pessoa[]=x')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('emails.data', 2)
                ->where('detail', null)
                ->where('filters.familia', '')
                ->where('filters.de', ''));
    }

    public function test_production_staff_cannot_open_it(): void
    {
        $this->get(route('admin.marketing.emails.index'))->assertRedirect('/login');

        $this->actingAs(User::factory()->production()->create())
            ->get(route('admin.marketing.emails.index'))
            ->assertForbidden();
    }
}
