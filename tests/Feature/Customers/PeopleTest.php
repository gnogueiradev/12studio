<?php

namespace Tests\Feature\Customers;

use App\Customers\People;
use App\Customers\PersonRow;
use App\Email\Suppressions;
use App\Models\Checkout;
use App\Models\EmailSuppression;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * A lista unica de pessoas: clientes com ficha, inscritos na newsletter e
 * quem comprou sem conta, uma linha por pessoa e nunca a equipa.
 */
class PeopleTest extends TestCase
{
    use RefreshDatabase;

    private function people(): People
    {
        return app(People::class);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function order(?string $email, array $attributes = []): Order
    {
        return Order::factory()->paid()->create([
            'email' => $email,
            'status' => 'shipped',
            ...$attributes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function keys(array $filters = []): array
    {
        return array_map(
            fn (PersonRow $row): string => $row->key,
            $this->people()->list($filters, 1, 50)->items(),
        );
    }

    public function test_one_row_per_person_across_case_and_spaces(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Silva', 'email' => 'Ana@X.pt']);
        NewsletterSubscription::factory()->create(['email' => 'ana@x.pt ']);
        // Com o user_id conta para a Ana, mesmo com outro email na encomenda.
        $this->order('antiga@y.pt', ['user_id' => $ana->id, 'total_cents' => 1500, 'customer_name' => 'Outro Nome']);
        // So com o email, escrito de outra forma.
        $this->order(' ANA@x.PT', ['total_cents' => 2500]);

        $page = $this->people()->list([], 1);

        $this->assertSame(1, $page->total());
        $row = $page->items()[0];
        $this->assertInstanceOf(PersonRow::class, $row);
        $this->assertSame('ana@x.pt', $row->key);
        $this->assertSame($ana->id, $row->userId);
        $this->assertSame('ana@x.pt', $row->email);
        $this->assertSame('Ana Silva', $row->name);
        // Email confirmado (o do factory): tem conta na loja.
        $this->assertSame('account', $row->origin);
        $this->assertTrue($row->subscribed);
        $this->assertSame(2, $row->ordersCount);
        $this->assertSame(4000, $row->totalCents);
        $this->assertNotNull($row->lastOrderAt);
        $this->assertSame('particular', $row->customerType);
    }

    public function test_a_customer_without_email_appears_once_with_user_id_totals(): void
    {
        $rui = User::factory()->withoutEmail()->create(['name' => 'Rui Manual']);
        $this->order(null, ['user_id' => $rui->id, 'total_cents' => 1000, 'created_at' => now()->subDays(3)]);
        $this->order(null, ['user_id' => $rui->id, 'total_cents' => 2000, 'created_at' => now()->subDay()]);
        $this->order(null, ['user_id' => $rui->id, 'total_cents' => 700, 'status' => 'cancelled']);

        $page = $this->people()->list([], 1);

        $this->assertSame(1, $page->total());
        $row = $page->items()[0];
        $this->assertSame('#'.$rui->id, $row->key);
        $this->assertSame($rui->id, $row->userId);
        $this->assertNull($row->email);
        $this->assertSame('Rui Manual', $row->name);
        $this->assertSame('record', $row->origin);
        $this->assertFalse($row->subscribed);
        $this->assertNull($row->suppression);
        $this->assertSame(2, $row->ordersCount);
        $this->assertSame(3000, $row->totalCents);
        $this->assertSame(now()->subDay()->toDateString(), $row->lastOrderAt?->toDateString());
    }

    public function test_origin_is_account_then_record_then_bought_then_newsletter_and_counts_sum_to_total(): void
    {
        // Conta na loja (email confirmado), sem compras e sem inscricao.
        User::factory()->create(['email' => 'conta@x.pt']);
        // Ficha sem email confirmado (nasceu numa compra ou no backoffice).
        User::factory()->unverified()->create(['email' => 'ficha@x.pt']);
        // Comprou sem conta, e tambem inscrito: ganha "comprou".
        NewsletterSubscription::factory()->create(['email' => 'compra@x.pt']);
        $this->order('compra@x.pt', ['customer_name' => 'Marta Lopes']);
        // Comprou sem conta, sem inscricao.
        $this->order('outra@x.pt');
        // So newsletter, em qualquer estado.
        NewsletterSubscription::factory()->unsubscribed()->create(['email' => 'saiu@x.pt']);

        $rows = collect($this->people()->list([], 1, 50)->items())->keyBy('key');

        $this->assertSame('account', $rows['conta@x.pt']->origin);
        $this->assertSame('record', $rows['ficha@x.pt']->origin);
        $this->assertSame('bought', $rows['compra@x.pt']->origin);
        $this->assertSame('Marta Lopes', $rows['compra@x.pt']->name);
        $this->assertNull($rows['compra@x.pt']->userId);
        $this->assertSame('bought', $rows['outra@x.pt']->origin);
        $this->assertSame('newsletter', $rows['saiu@x.pt']->origin);
        $this->assertFalse($rows['saiu@x.pt']->subscribed);
        $this->assertSame([], $rows['saiu@x.pt']->tags);
        $this->assertNull($rows['saiu@x.pt']->customerType);

        $counts = $this->people()->originCounts([]);

        $this->assertSame(['account' => 1, 'record' => 1, 'bought' => 2, 'newsletter' => 1], $counts);
        $this->assertSame(5, array_sum($counts));
        $this->assertSame(5, $this->people()->list([], 1)->total());
        $this->assertSame(['conta@x.pt'], $this->keys(['origin' => 'account']));
        $this->assertSame(['ficha@x.pt'], $this->keys(['origin' => 'record']));
        $this->assertEqualsCanonicalizing(['compra@x.pt', 'outra@x.pt'], $this->keys(['origin' => 'bought']));
    }

    public function test_staff_never_appear_even_subscribed_or_with_orders(): void
    {
        $admin = User::factory()->admin()->create(['email' => 'Equipa@X.pt']);
        NewsletterSubscription::factory()->create(['email' => ' equipa@x.pt']);
        $this->order('EQUIPA@x.pt', ['user_id' => $admin->id]);
        $this->order('equipa@x.pt');
        $production = User::factory()->production()->create(['email' => 'producao@x.pt']);
        $this->order(null, ['user_id' => $production->id]);
        // Uma conta da equipa sem email nao pode esvaziar a lista (NOT IN com null).
        User::factory()->admin()->withoutEmail()->create();

        $this->assertSame([], $this->keys());
        $this->assertSame(['account' => 0, 'record' => 0, 'bought' => 0, 'newsletter' => 0], $this->people()->originCounts([]));

        $this->order('cliente@x.pt');

        $this->assertSame(['cliente@x.pt'], $this->keys());
    }

    public function test_totals_only_count_valid_orders(): void
    {
        $rita = User::factory()->create(['email' => 'rita@x.pt']);
        $this->order('rita@x.pt', ['total_cents' => 1000]);
        // Paga e depois cancelada, reembolsada, por pagar: nao contam.
        $this->order('rita@x.pt', ['total_cents' => 500, 'status' => 'cancelled']);
        $this->order(null, ['user_id' => $rita->id, 'total_cents' => 600, 'status' => 'cancelled']);
        $this->order('rita@x.pt', ['total_cents' => 700, 'status' => 'refunded', 'payment_status' => 'refunded']);
        $this->order('rita@x.pt', ['total_cents' => 900, 'status' => 'pending_payment', 'payment_status' => 'pending']);
        // Quem so tem encomendas que nao contam nao e ninguem.
        $this->order('cancelada@x.pt', ['status' => 'cancelled']);
        $this->order('porpagar@x.pt', ['status' => 'pending_payment', 'payment_status' => 'pending']);

        $page = $this->people()->list([], 1);

        $this->assertSame(1, $page->total());
        $row = $page->items()[0];
        $this->assertSame('rita@x.pt', $row->key);
        $this->assertSame(1, $row->ordersCount);
        $this->assertSame(1000, $row->totalCents);
    }

    public function test_customer_only_filters_drop_people_without_a_record(): void
    {
        $company = User::factory()->company()->create(['name' => 'Empresa Lda', 'email' => 'empresa@x.pt']);
        $vip = Tag::factory()->customer()->create(['name' => 'VIP', 'slug' => 'vip']);
        $company->tags()->attach($vip);
        $this->order(null, ['user_id' => $company->id, 'sales_channel' => 'instagram']);

        User::factory()->create(['email' => 'particular@x.pt']);
        // Comprou pelo Instagram, mas sem ficha.
        $this->order('convidado@x.pt', ['sales_channel' => 'instagram']);
        NewsletterSubscription::factory()->create(['email' => 'inscrito@x.pt']);

        $this->assertSame(['empresa@x.pt'], $this->keys(['customer_type' => 'empresa']));
        $this->assertSame(['particular@x.pt'], $this->keys(['customer_type' => 'particular']));
        $this->assertSame(['empresa@x.pt'], $this->keys(['sales_channel' => 'instagram']));
        $this->assertSame([], $this->keys(['sales_channel' => 'etsy']));
        $this->assertSame(['empresa@x.pt'], $this->keys(['tag' => 'vip']));

        // O canal e o dos Clientes de hoje: qualquer encomenda da ficha nesse
        // canal, em qualquer estado. So os numeros contam as validas.
        $vinted = User::factory()->create(['email' => 'vinted@x.pt']);
        Order::factory()->channel('vinted')->create(['user_id' => $vinted->id, 'email' => 'vinted@x.pt']);
        $this->order('convidado.vinted@x.pt', ['sales_channel' => 'vinted']);

        $this->assertSame(['vinted@x.pt'], $this->keys(['sales_channel' => 'vinted']));
        $this->assertSame(0, $this->people()->list(['sales_channel' => 'vinted'], 1)->items()[0]->ordersCount);

        $row = $this->people()->list(['tag' => 'vip'], 1)->items()[0];
        $this->assertSame(['VIP'], $row->tags);
        $this->assertSame('empresa', $row->customerType);
    }

    public function test_origin_counts_ignore_their_own_filter_but_respect_the_others(): void
    {
        User::factory()->create(['email' => 'ficha@x.pt']);
        NewsletterSubscription::factory()->create(['email' => 'ficha@x.pt']);
        $this->order('compra@x.pt');
        NewsletterSubscription::factory()->create(['email' => 'compra@x.pt']);
        $this->order('semnews@x.pt');
        NewsletterSubscription::factory()->create(['email' => 'news@x.pt']);
        NewsletterSubscription::factory()->pending()->create(['email' => 'pendente@x.pt']);

        $filters = ['origin' => 'bought', 'subscribed' => true];

        $this->assertSame(['compra@x.pt'], $this->keys($filters));
        $this->assertSame(
            ['account' => 1, 'record' => 0, 'bought' => 1, 'newsletter' => 1],
            $this->people()->originCounts($filters),
        );
    }

    public function test_search_matches_name_email_and_nif(): void
    {
        User::factory()->create(['name' => 'Álvaro Sá', 'email' => 'alvaro@x.pt']);
        User::factory()->company()->create(['name' => 'Fábrica', 'email' => 'fabrica@x.pt', 'nif' => '512345678']);
        $this->order('convidada@x.pt', ['customer_name' => 'Élia Costa']);
        NewsletterSubscription::factory()->create(['email' => 'rui.news@x.pt']);
        User::factory()->withoutEmail()->create(['name' => 'Sem Email']);

        $this->assertSame(['alvaro@x.pt'], $this->keys(['search' => 'Álvaro']));
        $this->assertSame(['fabrica@x.pt'], $this->keys(['search' => '51234']));
        $this->assertSame(['convidada@x.pt'], $this->keys(['search' => 'ÉLIA']));
        $this->assertSame(['rui.news@x.pt'], $this->keys(['search' => 'RUI.NEWS']));
        $this->assertCount(1, $this->keys(['search' => 'sem email']));
        // A chave "#id" nao e um email: os digitos nao a apanham.
        $this->assertSame([], $this->keys(['search' => '#']));
        $this->assertCount(5, $this->keys(['search' => '  ']));
    }

    public function test_sort_recent_puts_people_without_orders_last_and_name_sorts_alphabetically(): void
    {
        $duarte = User::factory()->create(['name' => 'Duarte', 'email' => 'duarte@x.pt']);
        $this->order(null, ['user_id' => $duarte->id, 'created_at' => now()->subDays(2)]);
        $this->order('bruno@x.pt', ['customer_name' => 'Bruno', 'created_at' => now()->subHour()]);
        User::factory()->create(['name' => 'Carla', 'email' => 'carla@x.pt']);
        NewsletterSubscription::factory()->create(['email' => 'alice@x.pt']);

        $this->assertSame(['bruno@x.pt', 'duarte@x.pt', 'alice@x.pt', 'carla@x.pt'], $this->keys());
        $this->assertSame(['bruno@x.pt', 'duarte@x.pt', 'alice@x.pt', 'carla@x.pt'], $this->keys(['sort' => 'recent']));
        $this->assertSame(['alice@x.pt', 'bruno@x.pt', 'carla@x.pt', 'duarte@x.pt'], $this->keys(['sort' => 'name']));
    }

    public function test_flags_follow_the_contacts_rules(): void
    {
        $base = User::factory()->create(['email' => 'base@x.pt']);
        $order = $this->order('base@x.pt', ['user_id' => $base->id, 'sales_channel' => 'website']);
        Checkout::factory()->create([
            'user_id' => $base->id,
            'order_id' => $order->id,
            'status' => 'completed',
            'marketing_opt_out' => false,
        ]);
        NewsletterSubscription::factory()->create(['email' => 'queixa@x.pt']);
        app(Suppressions::class)->suppress('Queixa@x.pt', EmailSuppression::REASON_COMPLAINT);

        $rows = collect($this->people()->list([], 1)->items())->keyBy('key');

        $this->assertTrue($rows['base@x.pt']->inCustomerBase);
        $this->assertNull($rows['base@x.pt']->suppression);
        $this->assertFalse($rows['queixa@x.pt']->inCustomerBase);
        $this->assertSame(EmailSuppression::REASON_COMPLAINT, $rows['queixa@x.pt']->suppression);

        $this->assertSame(['base@x.pt'], $this->keys(['in_customer_base' => true]));
        $this->assertSame(['queixa@x.pt'], $this->keys(['in_customer_base' => 'false']));
        $this->assertSame(['queixa@x.pt'], $this->keys(['suppressed' => '1']));
        $this->assertSame(['base@x.pt'], $this->keys(['suppressed' => false]));
    }

    public function test_unknown_filter_throws(): void
    {
        $invalid = [
            ['quem' => 'x'],
            ['origin' => 'talvez'],
            ['origin' => ['record']],
            ['subscribed' => 'talvez'],
            ['suppressed' => null],
            ['customer_type' => 'outro'],
            ['sales_channel' => 'loja'],
            ['tag' => ''],
            ['tag' => ['vip']],
            ['search' => ['x']],
            ['sort' => 'antigos'],
        ];

        foreach ($invalid as $filters) {
            foreach ([fn () => $this->people()->list($filters, 1), fn () => $this->people()->originCounts($filters)] as $call) {
                try {
                    $call();
                    $this->fail('Devia recusar '.json_encode($filters).'.');
                } catch (InvalidArgumentException) {
                    $this->addToAssertionCount(1);
                }
            }
        }
    }

    public function test_find_returns_the_same_row_as_the_list(): void
    {
        $ana = User::factory()->create(['name' => 'Ana Silva', 'email' => 'Ana@X.pt']);
        $this->order(' ANA@x.pt', ['total_cents' => 2500]);
        $rui = User::factory()->withoutEmail()->create(['name' => 'Rui Manual']);
        $this->order(null, ['user_id' => $rui->id, 'total_cents' => 1000]);
        User::factory()->admin()->create(['email' => 'equipa@x.pt']);
        NewsletterSubscription::factory()->create(['email' => 'equipa@x.pt']);

        $rows = collect($this->people()->list([], 1)->items())->keyBy('key');

        $this->assertEquals($rows['ana@x.pt'], $this->people()->find(' ANA@x.PT'));
        $this->assertSame($ana->id, $this->people()->find('ana@x.pt')?->userId);
        $this->assertEquals($rows['#'.$rui->id], $this->people()->find('#'.$rui->id));
        $this->assertSame(1000, $this->people()->find('#'.$rui->id)?->totalCents);
        $this->assertNull($this->people()->find('ninguem@x.pt'));
        $this->assertNull($this->people()->find('#999999'));
        $this->assertNull($this->people()->find(''));
        $this->assertNull($this->people()->find('equipa@x.pt'));
    }
}
