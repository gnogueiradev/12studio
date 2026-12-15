<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\PersonController;
use App\Marketing\ContactKey;
use App\Models\ContactNote;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * A ficha unica de uma pessoa: por id com ficha (`/admin/clientes/{id}`),
 * pela `ContactKey` sem ficha (`/admin/clientes/contacto/{key}`), nunca a
 * equipa, e os enderecos antigos dos Contactos a levar ate ela.
 */
class PersonProfilePageTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->admin()->create();
    }

    /**
     * O email por tras de um endereco da ficha sem conta (a chave muda a cada
     * `encode`, por isso compara-se o que ela guarda).
     */
    private function contactEmail(string $url): string
    {
        $prefix = substr(route('admin.clientes.contact', 'KEY'), 0, -3);

        $this->assertStringStartsWith($prefix, $url);

        return ContactKey::decode(substr($url, strlen($prefix)));
    }

    /** @param  TestResponse<Response>  $response */
    private function location(TestResponse $response): string
    {
        return (string) $response->headers->get('Location');
    }

    public function test_a_customer_with_email_opens_by_id_with_orders_from_user_and_email_once(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Sousa', 'email' => 'Ana@Exemplo.pt', 'nif' => '123456789']);

        // Pela conta e pelo email: aparece uma vez.
        $both = Order::factory()->paid()->create(['user_id' => $ana->id, 'email' => 'ana@exemplo.pt', 'sales_channel' => 'website', 'created_at' => '2026-11-10 12:00:00']);
        // So pela conta (outro email na encomenda).
        $byUser = Order::factory()->paid()->create(['user_id' => $ana->id, 'email' => 'outro@exemplo.pt', 'sales_channel' => 'website', 'created_at' => '2026-11-11 12:00:00']);
        // So pelo email, escrito de outra forma, e cancelada: aparece com o estado.
        $byEmail = Order::factory()->create(['user_id' => null, 'email' => ' ANA@exemplo.pt', 'status' => 'cancelled', 'sales_channel' => 'etsy', 'created_at' => '2026-11-12 12:00:00']);
        // De outra pessoa.
        Order::factory()->paid()->create(['email' => 'rui@exemplo.pt']);

        $this->actingAs($this->admin())
            ->get(route('admin.clientes.show', $ana))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/show')
                ->where('person.userId', $ana->id)
                ->where('person.email', 'ana@exemplo.pt')
                ->where('person.origin', 'record')
                ->where('person.ordersCount', 2)
                ->where('person.usualChannel', 'website')
                ->where('person.contactKey', fn (string $key) => ContactKey::decode($key) === 'ana@exemplo.pt')
                ->where('account.id', $ana->id)
                ->where('account.nif', '123456789')
                ->where('emailsHref', fn (string $href) => str_starts_with($href, '/admin/marketing/emails?pessoa='))
                ->where('editing.customer.id', $ana->id)
                ->has('orders', 3)
                ->where('orders.0.id', $byEmail->id)
                ->where('orders.0.status', 'cancelled')
                ->where('orders.0.salesChannel', 'etsy')
                ->where('orders.1.id', $byUser->id)
                ->where('orders.2.id', $both->id));
    }

    public function test_a_customer_without_email_opens_by_id_without_notes_tab(): void
    {
        $customer = User::factory()->create(['name' => 'Joaquim Sem Email', 'email' => null]);
        Order::factory()->paid()->create(['user_id' => $customer->id, 'email' => null, 'total_cents' => 4200, 'sales_channel' => 'manual']);

        $this->actingAs($this->admin())
            ->get(route('admin.clientes.show', $customer))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/show')
                ->where('person.key', '#'.$customer->id)
                ->where('person.email', null)
                ->where('person.contactKey', null)
                ->where('person.ordersCount', 1)
                ->where('person.totalCents', 4200)
                ->where('person.usualChannel', 'manual')
                ->where('emailsHref', null)
                ->where('subscription', null)
                ->has('orders', 1)
                ->has('emails', 0)
                ->has('notes', 0)
                ->where('editing.customer.id', $customer->id));
    }

    public function test_a_subscriber_opens_by_key_and_a_key_of_someone_with_a_record_redirects_to_the_id(): void
    {
        $admin = $this->admin();
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->actingAs($admin)
            ->get(route('admin.clientes.contact', ContactKey::encode('rui@exemplo.pt')))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/clientes/show')
                ->where('person.userId', null)
                ->where('person.email', 'rui@exemplo.pt')
                ->where('person.origin', 'newsletter')
                ->where('person.usualChannel', null)
                ->where('account', null)
                ->where('editing', null)
                ->where('subscription.status', NewsletterSubscription::STATUS_CONFIRMED)
                ->has('orders', 0));

        $this->actingAs($admin)
            ->get(route('admin.clientes.contact', ContactKey::encode('ANA@exemplo.pt')))
            ->assertStatus(302)
            ->assertRedirect(route('admin.clientes.show', $ana));
    }

    public function test_staff_are_404_by_id_and_by_key(): void
    {
        $admin = $this->admin();
        $colleague = User::factory()->admin()->create(['email' => 'equipa@exemplo.pt']);
        $production = User::factory()->production()->create(['email' => 'oficina@exemplo.pt']);
        // Inscrito e com uma encomenda: continua a ser da equipa.
        NewsletterSubscription::factory()->create(['email' => 'equipa@exemplo.pt']);
        Order::factory()->paid()->create(['email' => 'equipa@exemplo.pt']);

        foreach ([$colleague, $production] as $staff) {
            $this->actingAs($admin)->get(route('admin.clientes.show', $staff))->assertNotFound();
            $this->actingAs($admin)->get(route('admin.clientes.contact', ContactKey::encode((string) $staff->email)))->assertNotFound();
        }

        $this->actingAs($admin)->get('/admin/clientes/999999')->assertNotFound();
    }

    public function test_old_contact_profile_url_redirects_to_the_new_one(): void
    {
        $admin = $this->admin();
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt']);

        $response = $this->actingAs($admin)
            ->get(route('admin.marketing.contacts.show', ContactKey::encode('rui@exemplo.pt')))
            ->assertStatus(301);
        $this->assertSame('rui@exemplo.pt', $this->contactEmail($this->location($response)));

        $this->actingAs($admin)
            ->get(route('admin.marketing.contacts.show', ContactKey::encode('ana@exemplo.pt')))
            ->assertStatus(301)
            ->assertRedirect(route('admin.clientes.show', $ana));

        $this->actingAs($admin)
            ->get(route('admin.marketing.contacts.show', 'nao-e-uma-chave'))
            ->assertNotFound();

        $this->assertSame(route('admin.clientes.show', $ana), PersonController::urlForEmail(' ANA@exemplo.pt'));
    }

    public function test_notes_added_from_the_profile_come_back_to_it(): void
    {
        $admin = $this->admin();
        NewsletterSubscription::factory()->create(['email' => 'rui@exemplo.pt']);
        $ana = User::factory()->create(['email' => 'ana@exemplo.pt']);

        $this->actingAs($admin)
            ->post(route('admin.marketing.contacts.notes.store', ContactKey::encode('ana@exemplo.pt')), ['body' => 'Prefere recolha.'])
            ->assertRedirect(route('admin.clientes.show', $ana));

        $response = $this->actingAs($admin)
            ->post(route('admin.marketing.contacts.notes.store', ContactKey::encode('rui@exemplo.pt')), ['body' => 'Quer o pack de 3.'])
            ->assertRedirect();
        $this->assertSame('rui@exemplo.pt', $this->contactEmail($this->location($response)));

        $note = ContactNote::query()->where('email', 'ana@exemplo.pt')->sole();

        $this->actingAs($admin)
            ->delete(route('admin.marketing.contacts.notes.destroy', ['key' => ContactKey::encode('ana@exemplo.pt'), 'note' => $note]))
            ->assertRedirect(route('admin.clientes.show', $ana));

        $this->actingAs($admin)
            ->get(route('admin.clientes.show', $ana))
            ->assertInertia(fn (Assert $page) => $page->has('notes', 0));
    }

    public function test_editing_from_the_profile_returns_to_the_profile(): void
    {
        $admin = $this->admin();
        $customer = User::factory()->create(['name' => 'Ana', 'email' => 'ana@exemplo.pt']);
        $profile = route('admin.clientes.show', $customer);

        $payload = [
            'name' => 'Ana Sousa',
            'email' => 'ana@exemplo.pt',
            'customer_type' => 'particular',
        ];

        $this->actingAs($admin)
            ->from($profile)
            ->put(route('admin.clientes.update', $customer), [...$payload, 'from' => 'ficha'])
            ->assertRedirect($profile);

        $this->assertSame('Ana Sousa', $customer->fresh()?->name);

        // Da lista, sem o `from`: volta a lista, como antes.
        $this->actingAs($admin)
            ->from($profile)
            ->put(route('admin.clientes.update', $customer), $payload)
            ->assertRedirect(route('admin.clientes.index'));
    }

    public function test_erase_actions_are_owner_only_and_explain_what_stays(): void
    {
        $owner = User::factory()->owner()->create();
        $admin = $this->admin();
        $customer = User::factory()->create(['email' => 'ana@exemplo.pt']);
        $key = ContactKey::encode('ana@exemplo.pt');

        $this->actingAs($owner)
            ->get(route('admin.clientes.show', $customer))
            ->assertInertia(fn (Assert $page) => $page->where('canErase', true));

        $this->actingAs($admin)
            ->get(route('admin.clientes.show', $customer))
            ->assertInertia(fn (Assert $page) => $page->where('canErase', false));

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.marketing.contacts.destroy', $key))
            ->assertForbidden();

        $this->actingAs($admin)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.clientes.erase', $customer))
            ->assertForbidden();

        $this->assertModelExists($customer);

        // O dono apaga os dados de marketing e volta a lista dos Clientes.
        $this->actingAs($owner)
            ->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('admin.marketing.contacts.destroy', $key))
            ->assertRedirect(route('admin.clientes.index'));
    }
}
