<?php

namespace Tests\Feature\Marketing;

use App\Email\EmailFamily;
use App\Email\Suppressions;
use App\Marketing\ContactRow;
use App\Marketing\Contacts;
use App\Models\Checkout;
use App\Models\ContactNote;
use App\Models\EmailSuppression;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Os contactos: uma vista de leitura sobre os clientes com conta, as
 * inscricoes na newsletter e as encomendas pagas, pelo email normalizado.
 */
class ContactsTest extends TestCase
{
    use RefreshDatabase;

    private function contacts(): Contacts
    {
        return app(Contacts::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function order(string $email, array $attributes = []): Order
    {
        return Order::factory()->paid()->create([
            'email' => $email,
            'status' => 'shipped',
            ...$attributes,
        ]);
    }

    /** Uma compra no checkout da loja, sem a caixa marcada: entra na base. */
    private function basePurchase(User $user): Order
    {
        $order = $this->order((string) $user->email, ['user_id' => $user->id, 'sales_channel' => 'website']);

        Checkout::factory()->create([
            'user_id' => $user->id,
            'order_id' => $order->id,
            'status' => 'completed',
            'marketing_opt_out' => false,
        ]);

        return $order;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function emails(?string $search = null, array $filters = []): array
    {
        return array_map(
            fn (ContactRow $row): string => $row->email,
            $this->contacts()->list($search, 1, 25, $filters)->items(),
        );
    }

    public function test_a_person_in_three_places_is_one_contact(): void
    {
        User::factory()->create(['name' => 'Ana Silva', 'email' => 'Ana@X.pt']);
        NewsletterSubscription::factory()->create(['email' => 'ana@x.pt ']);
        $this->order('ANA@x.pt', ['total_cents' => 1500, 'customer_name' => 'Outro Nome']);

        $page = $this->contacts()->list(null, 1);

        $this->assertSame(1, $page->total());
        $row = $page->items()[0];
        $this->assertInstanceOf(ContactRow::class, $row);
        $this->assertSame('ana@x.pt', $row->email);
        $this->assertSame('Ana Silva', $row->name);
        $this->assertTrue($row->subscribed);
        $this->assertSame(1, $row->ordersCount);
        $this->assertSame(1500, $row->totalCents);
        $this->assertNotNull($row->lastOrderAt);
    }

    public function test_known_keeps_only_the_contacts_without_staff_in_one_query(): void
    {
        User::factory()->create(['name' => 'Ana Silva', 'email' => 'Ana@X.pt']);
        NewsletterSubscription::factory()->create(['email' => 'rui@x.pt']);
        NewsletterSubscription::factory()->create(['email' => 'equipa@x.pt']);
        User::factory()->admin()->create(['email' => 'equipa@x.pt']);

        DB::enableQueryLog();
        $known = $this->contacts()->known(['ana@x.pt', 'rui@x.pt', 'equipa@x.pt', 'estranho@x.pt', 'ana@x.pt']);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertEqualsCanonicalizing(['ana@x.pt', 'rui@x.pt'], $known);
        $this->assertSame(1, $queries);
        $this->assertSame([], $this->contacts()->known([]));
        $this->assertSame(['ana@x.pt' => 'Ana Silva', 'rui@x.pt' => null], $this->contacts()->knownNames(['ana@x.pt', 'rui@x.pt', 'equipa@x.pt']));
    }

    public function test_staff_and_order_less_checkouts_are_not_contacts(): void
    {
        // A equipa sai, mesmo inscrita e com encomendas com o seu email.
        User::factory()->admin()->create(['email' => 'Admin@X.pt']);
        User::factory()->production()->create(['email' => 'producao@x.pt']);
        // Uma conta da equipa sem email nao pode esvaziar a lista (NOT IN com null).
        User::factory()->admin()->withoutEmail()->create();
        NewsletterSubscription::factory()->create(['email' => 'admin@x.pt']);
        $this->order(' ADMIN@x.pt');
        $this->order('producao@x.pt');

        // Um checkout sem encomenda e uma encomenda por pagar nao sao ninguem.
        Checkout::factory()->create();
        $this->order('porpagar@x.pt', ['payment_status' => 'pending', 'status' => 'pending_payment']);

        $this->order('cliente@x.pt');

        $this->assertSame(['cliente@x.pt'], $this->emails());
        $this->assertNull($this->contacts()->find('admin@x.pt'));
    }

    public function test_totals_ignore_unpaid_cancelled_and_refunded_orders(): void
    {
        $this->order('rita@x.pt', ['total_cents' => 1000, 'created_at' => now()->subDays(10)]);
        $last = $this->order('rita@x.pt', ['total_cents' => 2000, 'created_at' => now()->subDays(5)]);
        $this->order('rita@x.pt', ['total_cents' => 500, 'status' => 'cancelled', 'created_at' => now()->subDay()]);
        $this->order('rita@x.pt', ['total_cents' => 700, 'status' => 'refunded', 'payment_status' => 'refunded', 'created_at' => now()->subDay()]);
        $this->order('rita@x.pt', ['total_cents' => 900, 'status' => 'pending_payment', 'payment_status' => 'pending', 'created_at' => now()->subDay()]);

        $row = $this->contacts()->list(null, 1)->items()[0];

        $this->assertSame(2, $row->ordersCount);
        $this->assertSame(3000, $row->totalCents);
        $this->assertSame($last->created_at?->toDateTimeString(), $row->lastOrderAt?->toDateTimeString());
    }

    public function test_a_subscriber_without_orders_has_zero_totals(): void
    {
        NewsletterSubscription::factory()->pending()->create(['email' => 'so@x.pt']);

        $row = $this->contacts()->list(null, 1)->items()[0];

        $this->assertFalse($row->subscribed);
        $this->assertSame(0, $row->ordersCount);
        $this->assertSame(0, $row->totalCents);
        $this->assertNull($row->lastOrderAt);
        $this->assertNull($row->name);
    }

    public function test_contacts_are_sorted_by_last_order_with_the_order_less_at_the_end(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'b-sem@x.pt']);
        NewsletterSubscription::factory()->create(['email' => 'a-sem@x.pt']);
        $this->order('antiga@x.pt', ['created_at' => now()->subDays(9)]);
        $this->order('recente@x.pt', ['created_at' => now()->subDay()]);

        $this->assertSame(['recente@x.pt', 'antiga@x.pt', 'a-sem@x.pt', 'b-sem@x.pt'], $this->emails());
    }

    public function test_without_an_account_the_name_is_the_one_of_the_latest_order(): void
    {
        $this->order('guest@x.pt', ['customer_name' => 'Nome Antigo', 'created_at' => now()->subDays(3)]);
        $this->order('Guest@X.pt', ['customer_name' => 'Nome Novo', 'created_at' => now()->subDay()]);
        $this->order('guest@x.pt', ['customer_name' => 'Cancelado', 'status' => 'cancelled', 'created_at' => now()]);

        $this->assertSame('Nome Novo', $this->contacts()->list(null, 1)->items()[0]->name);
    }

    public function test_a_guest_account_named_after_its_email_takes_the_name_of_the_paid_order(): void
    {
        // O que o checkout de convidado grava: o nome e o que vem antes do @.
        $guest = User::factory()->create(['name' => 'goncalo', 'email' => 'goncalo@hotmail.com']);
        $this->order('goncalo@hotmail.com', ['user_id' => $guest->id, 'customer_name' => 'Gonçalo Ribeiro']);

        $this->assertSame('Gonçalo Ribeiro', $this->contacts()->find('goncalo@hotmail.com')?->row->name);
        $this->assertSame('Gonçalo Ribeiro', $this->contacts()->list('Ribeiro', 1)->first()?->name);
    }

    public function test_an_account_with_a_real_name_keeps_it(): void
    {
        $user = User::factory()->create(['name' => 'Ana Maria', 'email' => 'ana@exemplo.pt']);
        $this->order('ana@exemplo.pt', ['user_id' => $user->id, 'customer_name' => 'Outro Nome']);

        $this->assertSame('Ana Maria', $this->contacts()->find('ana@exemplo.pt')?->row->name);
    }

    public function test_a_guest_account_without_a_paid_order_has_no_name(): void
    {
        User::factory()->create(['name' => 'rui', 'email' => 'rui@exemplo.pt']);

        $this->assertNull($this->contacts()->find('rui@exemplo.pt')?->row->name);
    }

    public function test_search_matches_email_or_name(): void
    {
        User::factory()->create(['name' => 'Beatriz Lopes', 'email' => 'bea@x.pt']);
        $this->order('c@x.pt', ['customer_name' => 'Carlos Dias']);
        NewsletterSubscription::factory()->create(['email' => 'diana@exemplo.pt']);

        $this->assertSame(['bea@x.pt'], $this->emails('beatriz'));
        $this->assertSame(['c@x.pt'], $this->emails('CARLOS'));
        $this->assertSame(['diana@exemplo.pt'], $this->emails('exemplo'));
        $this->assertSame([], $this->emails('ninguem'));
        $this->assertCount(3, $this->emails('  '));
    }

    public function test_search_finds_names_with_accented_capitals(): void
    {
        User::factory()->create(['name' => 'Álvaro Sá', 'email' => 'alvaro@x.pt']);
        $this->order('guest@x.pt', ['customer_name' => 'élia costa']);

        // O LIKE do SQLite ignora so as maiusculas ASCII: o termo vai como
        // foi escrito e tambem em minusculas.
        $this->assertSame(['alvaro@x.pt'], $this->emails('Álvaro'));
        $this->assertSame(['alvaro@x.pt'], $this->emails('Sá'));
        $this->assertSame(['alvaro@x.pt'], $this->emails('sá'));
        $this->assertSame(['guest@x.pt'], $this->emails('Élia'));
        $this->assertSame(['guest@x.pt'], $this->emails('élia COSTA'));
    }

    public function test_filter_values_are_read_as_booleans(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'inscrita@x.pt']);
        $this->order('compra@x.pt');

        // Como chegam de uma query string.
        $this->assertSame(['compra@x.pt'], $this->emails(filters: ['subscribed' => 'false']));
        $this->assertSame(['inscrita@x.pt'], $this->emails(filters: ['subscribed' => '1']));
        $this->assertSame(['compra@x.pt'], $this->emails(filters: ['subscribed' => 0]));
    }

    public function test_a_non_boolean_filter_value_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->contacts()->list(null, 1, 25, ['subscribed' => 'talvez']);
    }

    public function test_a_null_filter_value_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->contacts()->list(null, 1, 25, ['suppressed' => null]);
    }

    public function test_an_unknown_filter_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->contacts()->list(null, 1, 25, ['subscribe' => true]);
    }

    public function test_a_note_with_a_blank_email_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ContactNote::query()->create(['email' => '   ', 'body' => 'Sem dono.']);
    }

    public function test_the_subscribed_filter(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'inscrita@x.pt']);
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'saiu@x.pt']);
        $this->order('compra@x.pt');

        $this->assertSame(['inscrita@x.pt'], $this->emails(filters: ['subscribed' => true]));
        $this->assertSame(['compra@x.pt', 'saiu@x.pt'], $this->emails(filters: ['subscribed' => false]));
    }

    public function test_the_customer_base_filter(): void
    {
        $base = User::factory()->create(['email' => 'Base@X.pt']);
        $this->basePurchase($base);
        $this->order('convidado@x.pt', ['created_at' => now()->subDays(5)]);
        // Um cliente da base sem email (ao balcao) nao pode esvaziar o "exceto".
        $this->basePurchase(User::factory()->withoutEmail()->create());

        $this->assertSame(['base@x.pt'], $this->emails(filters: ['in_customer_base' => true]));
        $this->assertSame(['convidado@x.pt'], $this->emails(filters: ['in_customer_base' => false]));
        $this->assertCount(2, $this->emails(filters: []));
    }

    public function test_the_suppressed_filter_and_an_erased_person_only_shows_in_the_flag(): void
    {
        $suppressions = app(Suppressions::class);
        $this->order('queixa@x.pt', ['created_at' => now()->subDays(1)]);
        $this->order('apagada@x.pt', ['created_at' => now()->subDays(2)]);
        $this->order('limpa@x.pt', ['created_at' => now()->subDays(3)]);
        $suppressions->suppress('Queixa@x.pt', EmailSuppression::REASON_COMPLAINT);
        $suppressions->suppress('apagada@x.pt', EmailSuppression::REASON_ERASURE);

        $this->assertSame(['queixa@x.pt'], $this->emails(filters: ['suppressed' => true]));
        $this->assertSame(['apagada@x.pt', 'limpa@x.pt'], $this->emails(filters: ['suppressed' => false]));

        // A linha apagada so guarda o hash: o filtro nao a ve, a flag sim.
        $rows = collect($this->contacts()->list(null, 1)->items())->keyBy('email');
        $this->assertSame(EmailSuppression::REASON_COMPLAINT, $rows['queixa@x.pt']->suppression);
        $this->assertSame(EmailSuppression::REASON_ERASURE, $rows['apagada@x.pt']->suppression);
        $this->assertNull($rows['limpa@x.pt']->suppression);
    }

    public function test_filters_and_search_combine_and_pages_count(): void
    {
        foreach (range(1, 5) as $day) {
            $this->order("p{$day}@x.pt", ['created_at' => now()->subDays($day)]);
        }
        NewsletterSubscription::factory()->create(['email' => 'p1@x.pt']);

        $page = $this->contacts()->list(null, 2, 2);
        $this->assertSame(5, $page->total());
        $this->assertSame(['p3@x.pt', 'p4@x.pt'], array_map(fn (ContactRow $row): string => $row->email, $page->items()));

        $this->assertSame(['p1@x.pt'], $this->emails('p1', ['subscribed' => true, 'suppressed' => false]));
        $this->assertSame([], $this->emails('p2', ['subscribed' => true]));
    }

    public function test_the_profile_has_flags_orders_emails_and_notes(): void
    {
        $author = User::factory()->admin()->create(['name' => 'Gestora']);
        $user = User::factory()->create(['name' => 'Ana Silva', 'email' => 'Ana@X.pt']);
        $order = $this->basePurchase($user);
        $cancelled = $this->order('ana@x.pt', ['status' => 'cancelled', 'created_at' => now()->subDays(3)]);
        $subscription = NewsletterSubscription::factory()->create(['email' => 'ana@x.pt']);
        app(Suppressions::class)->suppress('ana@x.pt', EmailSuppression::REASON_MANUAL);

        OutboundEmail::factory()->count(2)->create(['email' => 'ana@x.pt', 'family' => EmailFamily::CUSTOMER]);
        OutboundEmail::factory()->create(['email' => 'outra@x.pt']);
        ContactNote::query()->create(['email' => ' ANA@x.pt ', 'user_id' => $author->id, 'body' => 'Prefere o telefone.']);
        ContactNote::query()->create(['email' => 'outra@x.pt', 'user_id' => $author->id, 'body' => 'Nao e dela.']);

        $profile = $this->contacts()->find('  ANA@x.pt');

        $this->assertNotNull($profile);
        $this->assertSame('ana@x.pt', $profile->row->email);
        $this->assertTrue($profile->row->inCustomerBase);
        $this->assertTrue($profile->row->subscribed);
        $this->assertSame(EmailSuppression::REASON_MANUAL, $profile->row->suppression);
        $this->assertSame(1, $profile->row->ordersCount);
        $this->assertSame($user->id, $profile->user?->id);
        $this->assertSame($subscription->id, $profile->subscription?->id);

        // As encomendas todas do email, a cancelada tambem, a mais recente primeiro.
        $this->assertSame([$order->id, $cancelled->id], $profile->orders->pluck('id')->all());
        $this->assertSame($order->order_number, $profile->orders->first()?->order_number);

        $this->assertCount(2, $profile->emails);
        $this->assertCount(1, $profile->notes);
        $note = $profile->notes->first();
        $this->assertSame('ana@x.pt', $note?->email);
        $this->assertSame('Gestora', $note?->author?->name);
    }

    public function test_the_profile_keeps_only_the_last_100_emails(): void
    {
        NewsletterSubscription::factory()->create(['email' => 'muitos@x.pt']);
        $first = OutboundEmail::factory()->create(['email' => 'muitos@x.pt', 'created_at' => now()->subYear()]);
        OutboundEmail::factory()->count(100)->sequence(
            fn ($sequence) => ['email' => 'muitos@x.pt', 'kind' => 'k'.$sequence->index],
        )->create();

        $profile = $this->contacts()->find('muitos@x.pt');

        $this->assertCount(100, $profile?->emails ?? []);
        $this->assertNotContains($first->id, $profile?->emails->pluck('id')->all() ?? []);
    }

    public function test_an_unknown_email_has_no_profile(): void
    {
        $this->order('porpagar@x.pt', ['payment_status' => 'pending', 'status' => 'pending_payment']);

        $this->assertNull($this->contacts()->find('ninguem@x.pt'));
        $this->assertNull($this->contacts()->find('porpagar@x.pt'));
        $this->assertNull($this->contacts()->find('   '));
    }
}
