<?php

namespace Tests\Feature\Marketing;

use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\Suppressions;
use App\Marketing\ContactKey;
use App\Models\ContactNote;
use App\Models\EmailLink;
use App\Models\EmailSuppression;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Os contactos no backoffice: os enderecos antigos (a lista e a ficha seguem
 * para os Clientes), a ficha unica pela chave cifrada (nunca pelo email no
 * URL) e as notas da equipa.
 */
class ContactAdminTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create(['name' => 'Rita Admin']);
    }

    private function note(string $email, ?User $author = null, string $body = 'Prefere recolha na loja.'): ContactNote
    {
        return ContactNote::query()->create([
            'email' => $email,
            'user_id' => $author?->id,
            'body' => $body,
        ]);
    }

    /** O email por tras do endereco da ficha sem conta (a chave muda a cada `encode`). */
    private function profileEmail(string $url): string
    {
        $prefix = substr(route('admin.clientes.contact', 'KEY'), 0, -3);

        $this->assertStringStartsWith($prefix, $url);

        return ContactKey::decode(substr($url, strlen($prefix)));
    }

    public function test_production_staff_customers_and_guests_cannot_see_contacts(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $key = ContactKey::encode('ana@exemplo.pt');
        $note = $this->note('ana@exemplo.pt');

        $show = route('admin.marketing.contacts.show', $key);
        $profile = route('admin.clientes.contact', $key);
        $store = route('admin.marketing.contacts.notes.store', $key);
        $destroy = route('admin.marketing.contacts.notes.destroy', ['key' => $key, 'note' => $note]);

        $this->get(route('admin.marketing.contacts.index'))->assertRedirect('/login');
        $this->get($show)->assertRedirect('/login');
        $this->get($profile)->assertRedirect('/login');
        $this->post($store, ['body' => 'Olá'])->assertRedirect('/login');
        $this->delete($destroy)->assertRedirect('/login');

        $production = User::factory()->production()->create();
        $this->actingAs($production)->get(route('admin.marketing.contacts.index'))->assertForbidden();
        $this->actingAs($production)->get($show)->assertForbidden();
        $this->actingAs($production)->get($profile)->assertForbidden();
        $this->actingAs($production)->post($store, ['body' => 'Olá'])->assertForbidden();
        $this->actingAs($production)->delete($destroy)->assertForbidden();

        // Um cliente na guarda `web` sai dela (EnsureAccountUsable) e segue
        // como visitante: volta ao login.
        $customer = User::factory()->create();
        $this->actingAs($customer)->get(route('admin.marketing.contacts.index'))->assertRedirect('/login');
        $this->actingAs($customer)->get($show)->assertRedirect('/login');
        $this->actingAs($customer)->get($profile)->assertRedirect('/login');
        $this->actingAs($customer)->post($store, ['body' => 'Olá'])->assertRedirect('/login');
        $this->actingAs($customer)->delete($destroy)->assertRedirect('/login');

        $this->assertDatabaseCount('contact_notes', 1);
    }

    public function test_the_list_and_the_profile_render(): void
    {
        $admin = $this->admin();

        $customer = User::factory()->create(['name' => 'Ana Silva', 'email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->legacy()->create([
            'email' => 'ana@exemplo.pt',
            'source' => NewsletterSubscription::SOURCE_PURCHASE,
            'consent_version' => 1,
            'confirmed_at' => '2026-10-02 10:30:00',
        ]);
        Order::factory()->paid()->create([
            'email' => 'ana@exemplo.pt',
            'user_id' => $customer->id,
            'status' => 'shipped',
            'total_cents' => 2500,
            'created_at' => '2026-11-10 12:00:00',
        ]);
        // Cancelada: aparece na ficha, com o estado, mas nao conta no total.
        Order::factory()->create([
            'email' => 'ana@exemplo.pt',
            'status' => 'cancelled',
            'payment_status' => 'pending',
            'total_cents' => 9900,
            'created_at' => '2026-11-12 12:00:00',
        ]);
        OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'family' => EmailFamily::MARKETING,
            'kind' => OutboundEmail::KIND_NEWSLETTER,
            'status' => OutboundEmail::STATUS_SKIPPED,
            'skip_reason' => GateDecision::REASON_SUPPRESSED,
        ]);
        app(Suppressions::class)->suppress('ana@exemplo.pt', EmailSuppression::REASON_COMPLAINT);
        $this->note('ana@exemplo.pt', $admin, 'Ligou a pedir fatura.');

        // A lista passou para os Clientes: o endereco antigo redireciona.
        $this->actingAs($admin)
            ->get(route('admin.marketing.contacts.index'))
            ->assertStatus(301)
            ->assertRedirect(route('admin.clientes.index'));

        $this->actingAs($admin)
            ->get(route('admin.clientes.index', ['search' => 'ana']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/index')
                ->where('filters.search', 'ana')
                ->has('customers.data', 1)
                ->where('customers.data.0.email', 'ana@exemplo.pt')
                ->where('customers.data.0.name', 'Ana Silva')
                ->where('customers.data.0.subscribed', true)
                ->where('customers.data.0.suppression', EmailSuppression::REASON_COMPLAINT)
                ->where('customers.data.0.ordersCount', 1)
                ->where('customers.data.0.totalCents', 2500)
                ->where('customers.data.0.lastOrderAt', '2026-11-10 12:00'));

        // A ficha antiga segue (301) para a ficha unica, aqui a da conta.
        $this->actingAs($admin)
            ->get(route('admin.marketing.contacts.show', ContactKey::encode('ANA@exemplo.pt ')))
            ->assertStatus(301)
            ->assertRedirect(route('admin.clientes.show', $customer));

        $this->actingAs($admin)
            ->get(route('admin.clientes.show', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/show')
                ->where('person.email', 'ana@exemplo.pt')
                ->where('person.totalCents', 2500)
                ->where('person.suppression', EmailSuppression::REASON_COMPLAINT)
                ->where('account.name', 'Ana Silva')
                ->where('subscription.status', NewsletterSubscription::STATUS_CONFIRMED)
                ->where('subscription.source', NewsletterSubscription::SOURCE_PURCHASE)
                ->where('subscription.consentVersion', 1)
                // Uma inscricao v1 (sem temas): so o resumo mensal.
                ->where('subscription.topics', ['monthly'])
                // Em hora de Lisboa (outubro: UTC+1).
                ->where('subscription.confirmedAt', '2026-10-02 11:30')
                ->has('orders', 2)
                ->where('orders.0.status', 'cancelled')
                ->where('orders.0.paymentStatus', 'pending')
                ->where('orders.1.status', 'shipped')
                ->has('emails', 1)
                ->where('emails.0.status', OutboundEmail::STATUS_SKIPPED)
                ->where('emails.0.skipReason', GateDecision::REASON_SUPPRESSED)
                ->has('notes', 1)
                ->where('notes.0.body', 'Ligou a pedir fatura.')
                ->where('notes.0.author', 'Rita Admin'));
    }

    public function test_the_contact_page_shows_clicks_and_attributed_orders(): void
    {
        $newsletter = Newsletter::factory()->create(['subject' => 'Novidades de dezembro']);
        $clicked = OutboundEmail::factory()->create([
            'email' => 'ana@exemplo.pt',
            'created_at' => '2026-11-20 10:00:00',
            'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
            'source_id' => $newsletter->id,
        ]);
        $quiet = OutboundEmail::factory()->create(['email' => 'ana@exemplo.pt', 'created_at' => '2026-11-10 10:00:00']);
        EmailLink::factory()->create([
            'outbound_email_id' => $clicked->id,
            'clicks' => 2,
            'first_clicked_at' => '2026-11-21 09:00:00',
            'last_clicked_at' => '2026-11-22 09:00:00',
        ]);
        EmailLink::factory()->create([
            'outbound_email_id' => $clicked->id,
            'clicks' => 1,
            'first_clicked_at' => '2026-11-20 18:30:00',
            'last_clicked_at' => '2026-11-20 18:30:00',
        ]);
        EmailLink::factory()->create(['outbound_email_id' => $quiet->id, 'clicks' => 0]);

        Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'created_at' => '2026-11-23 12:00:00'])
            ->forceFill([
                'attribution_source_type' => OutboundEmail::SOURCE_NEWSLETTER,
                'attribution_source_id' => $newsletter->id,
            ])->save();
        Order::factory()->paid()->create(['email' => 'ana@exemplo.pt', 'created_at' => '2026-11-01 12:00:00']);

        // Sem conta: a ficha abre pela chave.
        $this->actingAs($this->admin())
            ->get(route('admin.clientes.contact', ContactKey::encode('ana@exemplo.pt')))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/show')
                ->has('emails', 2)
                ->where('emails.0.id', $clicked->id)
                ->where('emails.0.clicks', 3)
                ->where('emails.0.clickedAt', '2026-11-20 18:30')
                ->where('emails.1.clicks', 0)
                ->where('emails.1.clickedAt', null)
                ->has('orders', 2)
                ->where('orders.0.attribution', 'Novidades de dezembro')
                ->where('orders.1.attribution', null));
    }

    public function test_links_to_a_profile_never_contain_the_email(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'joaquim.ferreira@exemplo.pt']);
        Order::factory()->paid()->create(['email' => 'marta+loja@exemplo.pt', 'status' => 'shipped']);

        $response = $this->actingAs($this->admin())
            ->get(route('admin.clientes.index'))
            ->assertOk();

        /** @var list<array{href: string, email: string}> $rows */
        $rows = $response->viewData('page')['props']['customers']['data'];

        $this->assertCount(2, $rows);

        foreach ($rows as $row) {
            $local = strstr($row['email'], '@', true);
            $key = basename($row['href']);

            $this->assertStringStartsWith('/admin/clientes/contacto/', $row['href']);

            $this->assertIsString($local);
            $this->assertStringNotContainsString('@', $key);
            $this->assertStringNotContainsString($local, $key);
            $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $key);
            $this->assertSame($row['email'], ContactKey::decode($key));

            $this->actingAs($this->admin())
                ->get($row['href'])
                ->assertOk();
        }
    }

    public function test_a_tampered_key_is_404(): void
    {
        $admin = $this->admin();
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $key = ContactKey::encode('ana@exemplo.pt');

        $tampered = substr($key, 0, 20).($key[20] === 'A' ? 'B' : 'A').substr($key, 21);
        // Cifrado pela app, mas nao e um email (o `started` dos formularios da montra).
        $notAnEmail = rtrim(strtr(Crypt::encryptString('1733000000'), '+/', '-_'), '=');

        foreach ([$tampered, 'abc', base64_encode('ana@exemplo.pt'), $notAnEmail, ContactKey::encode('ninguem@exemplo.pt')] as $bad) {
            $this->actingAs($admin)
                ->get(route('admin.clientes.contact', $bad))
                ->assertNotFound();

            $this->actingAs($admin)
                ->post(route('admin.marketing.contacts.notes.store', $bad), ['body' => 'Olá'])
                ->assertNotFound();
        }

        // O endereco antigo: uma chave que nao se le e um 404, sem redirecionar.
        foreach ([$tampered, 'abc', $notAnEmail] as $bad) {
            $this->actingAs($admin)
                ->get(route('admin.marketing.contacts.show', $bad))
                ->assertNotFound();
        }

        $this->assertDatabaseCount('contact_notes', 0);
    }

    public function test_a_note_is_added_with_its_author_and_removed(): void
    {
        $admin = $this->admin();
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        $key = ContactKey::encode('ana@exemplo.pt');

        $this->actingAs($admin)
            ->post(route('admin.marketing.contacts.notes.store', $key), ['body' => ''])
            ->assertSessionHasErrors('body');

        $this->actingAs($admin)
            ->post(route('admin.marketing.contacts.notes.store', $key), ['body' => str_repeat('a', 2001)])
            ->assertSessionHasErrors('body');

        $response = $this->actingAs($admin)
            ->post(route('admin.marketing.contacts.notes.store', $key), ['body' => 'Quer o pack de 3.'])
            ->assertRedirect();
        $this->assertSame('ana@exemplo.pt', $this->profileEmail((string) $response->headers->get('Location')));

        $note = ContactNote::query()->sole();
        $this->assertSame('ana@exemplo.pt', $note->email);
        $this->assertSame($admin->id, $note->user_id);
        $this->assertSame('Quer o pack de 3.', $note->body);

        $response = $this->actingAs($admin)
            ->delete(route('admin.marketing.contacts.notes.destroy', ['key' => $key, 'note' => $note]))
            ->assertRedirect();
        $this->assertSame('ana@exemplo.pt', $this->profileEmail((string) $response->headers->get('Location')));

        $this->assertDatabaseCount('contact_notes', 0);
    }

    public function test_a_note_on_one_contact_cannot_be_deleted_through_another(): void
    {
        $admin = $this->admin();
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $note = $this->note('ana@exemplo.pt', $admin);

        $this->actingAs($admin)
            ->delete(route('admin.marketing.contacts.notes.destroy', [
                'key' => ContactKey::encode('rui@exemplo.pt'),
                'note' => $note,
            ]))
            ->assertNotFound();

        $this->assertModelExists($note);
    }

    public function test_the_contact_page_shows_the_language(): void
    {
        $admin = $this->admin();
        // A da inscricao primeiro (e onde esta o consentimento); sem ela, a da conta.
        NewsletterSubscription::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'en']);
        User::factory()->create(['email' => 'ana@exemplo.pt', 'locale' => 'fr']);
        User::factory()->create(['email' => 'rui@exemplo.pt', 'locale' => 'es']);
        User::factory()->create(['email' => 'eva@exemplo.pt', 'locale' => null]);

        foreach (['ana@exemplo.pt' => 'en', 'rui@exemplo.pt' => 'es', 'eva@exemplo.pt' => null] as $email => $locale) {
            $this->actingAs($admin)
                ->get(route('admin.clientes.show', User::query()->where('email', $email)->sole()))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('person.locale', $locale));
        }

        // Sem conta, so a inscricao.
        NewsletterSubscription::factory()->create(['email' => 'zoe@exemplo.pt', 'locale' => 'es']);

        $this->actingAs($admin)
            ->get(route('admin.clientes.contact', ContactKey::encode('zoe@exemplo.pt')))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('person.locale', 'es'));
    }

    public function test_old_contacts_list_redirects_with_its_filters(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->get('/admin/marketing/contactos?q=ana&subscribed=1&in_customer_base=0&suppressed=1')
            ->assertStatus(301)
            ->assertRedirect(route('admin.clientes.index', [
                'search' => 'ana',
                'newsletter' => '1',
                'base' => '0',
                'suprimido' => '1',
            ]));

        // Lixo na query: ignora-se, nunca um 500.
        $this->actingAs($admin)
            ->get('/admin/marketing/contactos?subscribed=talvez&suppressed=&in_customer_base[]=1&q[]=x&page=abc&outro=1')
            ->assertStatus(301)
            ->assertRedirect(route('admin.clientes.index'));
    }
}
