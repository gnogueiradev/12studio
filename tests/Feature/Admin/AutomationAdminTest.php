<?php

namespace Tests\Feature\Admin;

use App\Automations\AbandonedCartAutomation;
use App\Automations\AbandonedPaymentAutomation;
use App\Automations\AutomationCandidate;
use App\Automations\Automations;
use App\Automations\BackInStockAutomation;
use App\Automations\MultibancoExpiringAutomation;
use App\Automations\RepeatOfferAutomation;
use App\Automations\ReviewRequestAutomation;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Models\Automation as AutomationState;
use App\Models\EmailLink;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\User;
use App\Services\StoreSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Feature\Automations\TestAutomation;
use Tests\TestCase;

/**
 * O backoffice das automacoes: a lista com os numeros, ligar (com a contagem
 * que o dialogo mostrou), desligar e o link das opinioes. So para admins.
 */
class AutomationAdminTest extends TestCase
{
    use RefreshDatabase;

    private TestAutomation $automation;

    protected function setUp(): void
    {
        parent::setUp();

        CarbonImmutable::setTestNow('2026-12-02 10:00:00');

        $this->automation = new TestAutomation;
        $this->automations()->register($this->automation);
    }

    private function automations(): Automations
    {
        return app(Automations::class);
    }

    private function admin(): User
    {
        return User::factory()->admin()->create(['name' => 'Rita Admin']);
    }

    private function candidate(int $subjectId, string $email): AutomationCandidate
    {
        return new AutomationCandidate('order', $subjectId, 1, $email, EmailFamily::CUSTOMER, CarbonImmutable::now());
    }

    public function test_lists_every_automation_with_numbers(): void
    {
        $admin = $this->admin();

        // Dois agendados (um saiu, outro nao saiu por estar desligada) e
        // tres candidatos por agendar.
        $this->automations()->enable(TestAutomation::KEY, $admin);
        $this->automations()->schedule($this->automation, $this->candidate(1, 'ana@exemplo.pt'));
        $this->automations()->schedule($this->automation, $this->candidate(2, 'rui@exemplo.pt'));
        $rows = OutboundEmail::query()->orderBy('id')->get();
        $rows[0]->forceFill(['status' => OutboundEmail::STATUS_SENT, 'sent_at' => now()])->save();
        $rows[1]->forceFill(['status' => OutboundEmail::STATUS_SKIPPED, 'skip_reason' => GateDecision::REASON_AUTOMATION_OFF])->save();
        // Um clique no email que saiu e uma compra paga atribuida a ele.
        EmailLink::factory()->create(['outbound_email_id' => $rows[0]->id, 'clicks' => 3]);
        Order::factory()->paid()->channel('website')->create(['total_cents' => 1999])
            ->forceFill(['attribution_source_type' => OutboundEmail::SOURCE_AUTOMATION, 'attribution_source_id' => $rows[0]->source_id])
            ->save();
        $this->automation->candidates = [
            $this->candidate(1, 'ana@exemplo.pt'),
            $this->candidate(3, 'eva@exemplo.pt'),
            $this->candidate(4, 'ivo@exemplo.pt'),
            $this->candidate(5, 'joao@exemplo.pt'),
        ];

        $response = $this->actingAs($admin)->get(route('admin.marketing.automations.index'));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('admin/automacoes/index')
            ->where('clickTracking', false)
            ->has('automations', count(Automations::AUTOMATIONS) + 1));

        // Pela chave, nao pela posicao: a ordem da lista pode mudar.
        $rows = collect($response->viewData('page')['props']['automations'])->keyBy('key');

        $offers = $rows[RepeatOfferAutomation::KEY];
        $this->assertTrue($offers['external']);
        $this->assertFalse($offers['enabled']);
        $this->assertSame(['key' => 'repeat_offer', 'label' => 'Oferta para voltar a comprar'], $offers['templates'][0]);
        $this->assertSame('repeat_offer_reminder', $offers['templates'][1]['key']);
        $this->assertSame([EmailFamily::CUSTOMER], $offers['families']);

        $this->assertSame(['url' => null], $rows[ReviewRequestAutomation::KEY]['settings']);

        $test = $rows[TestAutomation::KEY];
        $this->assertSame('Automação de teste', $test['label']);
        $this->assertSame('Só existe nos testes.', $test['description']);
        $this->assertFalse($test['external']);
        $this->assertTrue($test['enabled']);
        $this->assertSame('2026-12-02 10:00', $test['enabledAt']);
        $this->assertSame('Rita Admin', $test['changedBy']);
        // Um template fora do catalogo nao da link nem familia.
        $this->assertSame([], $test['templates']);
        $this->assertSame([], $test['families']);
        $this->assertNull($test['settings']);
        $this->assertSame(3, $test['dueCount']);
        $this->assertSame([
            'scheduled' => 2,
            'sent' => 1,
            'waiting' => 0,
            'skipped' => [GateDecision::REASON_AUTOMATION_OFF => 1],
        ], $test['stats']);
        $this->assertSame(['clickers' => 1, 'clicks' => 3, 'orders' => 1, 'revenue_cents' => 1999], $test['results']);
        $this->assertSame(['clickers' => 0, 'clicks' => 0, 'orders' => 0, 'revenue_cents' => 0], $offers['results']);

        // Nenhum email na pagina.
        $this->assertStringNotContainsString('@exemplo.pt', (string) $response->getContent());
    }

    /**
     * As linhas da pagina, pela chave.
     *
     * @return array<string, array<string, mixed>>
     */
    private function rowsByKey(User $admin): array
    {
        $rows = $this->actingAs($admin)
            ->get(route('admin.marketing.automations.index'))
            ->assertOk()
            ->viewData('page')['props']['automations'];

        return collect($rows)->keyBy('key')->all();
    }

    public function test_families_are_every_family_an_automation_can_send_as(): void
    {
        $rows = $this->rowsByKey($this->admin());

        // O pagamento e o carrinho abandonados saem como cliente ou, a quem
        // ainda nao e cliente, como marketing, ou como lembrete unico do carrinho.
        $this->assertSame([EmailFamily::CUSTOMER, EmailFamily::MARKETING, EmailFamily::REMINDER], $rows[AbandonedPaymentAutomation::KEY]['families']);
        $this->assertSame([EmailFamily::CUSTOMER, EmailFamily::MARKETING, EmailFamily::REMINDER], $rows[AbandonedCartAutomation::KEY]['families']);
        // As outras, as dos templates, sem repetir.
        $this->assertSame([EmailFamily::CUSTOMER], $rows[RepeatOfferAutomation::KEY]['families']);
        $this->assertSame([EmailFamily::TRANSACTIONAL], $rows[MultibancoExpiringAutomation::KEY]['families']);
        $this->assertSame([EmailFamily::REQUEST], $rows[BackInStockAutomation::KEY]['families']);
        // Um template fora do catalogo nao da familia.
        $this->assertSame([], $rows[TestAutomation::KEY]['families']);
        $this->assertArrayNotHasKey('family', $rows[TestAutomation::KEY]);
    }

    public function test_enable_with_the_same_count_and_refuse_when_it_changed(): void
    {
        $admin = $this->admin();
        $this->automation->candidates = [$this->candidate(1, 'ana@exemplo.pt'), $this->candidate(2, 'rui@exemplo.pt')];

        // O dialogo mostrou 1, mas agora saem 2: nada muda.
        $this->actingAs($admin)
            ->from(route('admin.marketing.automations.index'))
            ->post(route('admin.marketing.automations.enable', TestAutomation::KEY), ['expected' => 1])
            ->assertRedirect(route('admin.marketing.automations.index'))
            ->assertSessionHasErrors(['expected' => 'O número mudou entretanto. Vê outra vez.']);

        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
        $this->assertDatabaseCount('automations', 0);

        // Sem numero tambem nao liga.
        $this->actingAs($admin)
            ->post(route('admin.marketing.automations.enable', TestAutomation::KEY))
            ->assertSessionHasErrors('expected');
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));

        $this->actingAs($admin)
            ->from(route('admin.marketing.automations.index'))
            ->post(route('admin.marketing.automations.enable', TestAutomation::KEY), ['expected' => 2])
            ->assertRedirect(route('admin.marketing.automations.index'))
            ->assertSessionHasNoErrors();

        $this->assertTrue($this->automations()->enabled(TestAutomation::KEY));
        $state = AutomationState::query()->sole();
        $this->assertSame($admin->id, $state->enabled_by);
        $this->assertSame('2026-12-02 10:00:00', $state->enabled_at?->format('Y-m-d H:i:s'));
        // Ligar nao agenda nada: isso e do varrimento.
        $this->assertDatabaseCount('automation_runs', 0);

        // A de interruptor proprio liga-se nas definicoes da montra.
        $this->actingAs($admin)
            ->post(route('admin.marketing.automations.enable', RepeatOfferAutomation::KEY), ['expected' => 0])
            ->assertSessionHasNoErrors();
        $this->assertTrue(app(StoreSettings::class)->offers()['enabled']);
    }

    public function test_repeat_offer_with_a_changed_count_leaves_the_store_settings_alone(): void
    {
        $settings = app(StoreSettings::class);
        $before = $settings->offers();
        $this->assertFalse($before['enabled']);

        // O dialogo mostrou 3, mas agora sai 0: nada muda, nem nas
        // definicoes da montra.
        $this->actingAs($this->admin())
            ->from(route('admin.marketing.automations.index'))
            ->post(route('admin.marketing.automations.enable', RepeatOfferAutomation::KEY), ['expected' => 3])
            ->assertRedirect(route('admin.marketing.automations.index'))
            ->assertSessionHasErrors(['expected' => 'O número mudou entretanto. Vê outra vez.']);

        $this->assertSame($before, $settings->offers());
        $this->assertFalse($this->automations()->enabled(RepeatOfferAutomation::KEY));
        $this->assertDatabaseMissing('settings', ['key' => StoreSettings::KEY_OFFERS]);
        $this->assertDatabaseCount('automations', 0);
    }

    public function test_disable(): void
    {
        $admin = $this->admin();
        $this->automations()->enable(TestAutomation::KEY, null);

        $this->actingAs($admin)
            ->from(route('admin.marketing.automations.index'))
            ->post(route('admin.marketing.automations.disable', TestAutomation::KEY))
            ->assertRedirect(route('admin.marketing.automations.index'))
            ->assertSessionHasNoErrors();

        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
        $state = AutomationState::query()->sole();
        $this->assertNull($state->enabled_at);
        $this->assertSame($admin->id, $state->enabled_by);
    }

    public function test_enable_or_disable_in_the_same_state_changes_nothing(): void
    {
        $owner = $this->admin();
        $other = User::factory()->admin()->create(['name' => 'Ivo Admin']);
        $this->automations()->enable(TestAutomation::KEY, $owner);

        // Ja ligada (outro separador, o MCP): a mensagem neutra, e nem quem
        // nem quando mudam, mesmo com uma contagem que ja nao bate certo.
        $this->travel(1)->hours();
        $this->actingAs($other)
            ->from(route('admin.marketing.automations.index'))
            ->post(route('admin.marketing.automations.enable', TestAutomation::KEY), ['expected' => 7])
            ->assertRedirect(route('admin.marketing.automations.index'))
            ->assertSessionHasNoErrors();
        $this->assertSame(['type' => 'info', 'message' => 'Automação de teste: já está ligada. Nada mudou.'], session('inertia.flash_data.toast'));

        $state = AutomationState::query()->sole();
        $this->assertSame($owner->id, $state->enabled_by);
        $this->assertSame('2026-12-02 10:00:00', $state->enabled_at?->format('Y-m-d H:i:s'));

        $this->actingAs($owner)->post(route('admin.marketing.automations.disable', TestAutomation::KEY))->assertSessionHasNoErrors();
        $this->assertSame(['type' => 'success', 'message' => 'Automação de teste: desligada.'], session('inertia.flash_data.toast'));

        $this->actingAs($other)
            ->post(route('admin.marketing.automations.disable', TestAutomation::KEY))
            ->assertSessionHasNoErrors();
        $this->assertSame(['type' => 'info', 'message' => 'Automação de teste: já está desligada. Nada mudou.'], session('inertia.flash_data.toast'));
        $this->assertSame($owner->id, $state->refresh()->enabled_by);
        $this->assertNull($state->enabled_at);
    }

    /** A de teste, com um `due()` que rebenta (com um email na mensagem). */
    private function failingCount(): TestAutomation
    {
        $failing = new class extends TestAutomation
        {
            public function due(CarbonImmutable $now): iterable
            {
                throw new RuntimeException('A consulta rebentou com ana@exemplo.pt.');
            }
        };
        $this->automations()->register($failing);

        return $failing;
    }

    public function test_a_failing_count_does_not_break_the_page(): void
    {
        Exceptions::fake();
        $this->failingCount();

        $rows = $this->rowsByKey($this->admin());

        // So essa fica sem numero; as outras contam.
        $this->assertNull($rows[TestAutomation::KEY]['dueCount']);
        $this->assertSame(0, $rows[RepeatOfferAutomation::KEY]['dueCount']);
        $this->assertSame(0, $rows[TestAutomation::KEY]['stats']['scheduled']);

        // O relatorio diz qual, sem o email.
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), TestAutomation::KEY)
            && ! str_contains($exception->getMessage(), '@'));
    }

    public function test_enable_with_a_failing_count_changes_nothing(): void
    {
        Exceptions::fake();
        $this->failingCount();

        $this->actingAs($this->admin())
            ->from(route('admin.marketing.automations.index'))
            ->post(route('admin.marketing.automations.enable', TestAutomation::KEY), ['expected' => 0])
            ->assertRedirect(route('admin.marketing.automations.index'))
            ->assertSessionHasErrors(['expected' => 'Não deu para contar os emails desta automação. Nada mudou; tenta outra vez mais tarde.']);

        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
        $this->assertDatabaseCount('automations', 0);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => ! str_contains($exception->getMessage(), '@'));
    }

    public function test_review_url_is_validated(): void
    {
        $admin = $this->admin();
        $url = route('admin.marketing.automations.settings', ReviewRequestAutomation::KEY);

        $invalids = [
            'http://exemplo.pt/opiniao',
            'não é um link',
            'https://'.str_repeat('a', 500).'.pt',
            'javascript:alert(1)',
            'javascript://exemplo.pt/%0Aalert(1)',
            'JavaScript://exemplo.pt/',
        ];

        foreach ($invalids as $invalid) {
            $this->actingAs($admin)->put($url, ['url' => $invalid])->assertSessionHasErrors('url');
        }

        // Um `url[]=` (uma lista em vez de texto): o erro do campo, nao um 500.
        $this->actingAs($admin)->put($url, ['url' => ['https://exemplo.pt']])
            ->assertSessionHasErrors(['url' => 'O link tem de ser um endereço completo que comece por https://.']);
        $this->assertNull(ReviewRequestAutomation::reviewUrl());
        $this->assertSame([], $this->automations()->settings(ReviewRequestAutomation::KEY));

        $this->actingAs($admin)->put($url, ['url' => ' https://g.page/r/12studio/review '])->assertSessionHasNoErrors();
        $this->assertSame('https://g.page/r/12studio/review', ReviewRequestAutomation::reviewUrl());

        // O link e opcional: vazio apaga-o, e gravar nao liga a automacao.
        $this->actingAs($admin)->put($url, ['url' => ''])->assertSessionHasNoErrors();
        $this->assertNull(ReviewRequestAutomation::reviewUrl());
        $this->assertFalse($this->automations()->enabled(ReviewRequestAutomation::KEY));

        // So o pedido de opiniao tem definicoes.
        $this->actingAs($admin)
            ->put(route('admin.marketing.automations.settings', TestAutomation::KEY), ['url' => 'https://exemplo.pt'])
            ->assertNotFound();
        $this->assertSame([], $this->automations()->settings(TestAutomation::KEY));
    }

    public function test_unknown_key_is_404(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->post(route('admin.marketing.automations.enable', 'nao_existe'), ['expected' => 0])->assertNotFound();
        $this->actingAs($admin)->post(route('admin.marketing.automations.disable', 'nao_existe'))->assertNotFound();
        $this->actingAs($admin)->put(route('admin.marketing.automations.settings', 'nao_existe'), ['url' => ''])->assertNotFound();
        // Fora do formato da chave, nem chega ao controller.
        $this->actingAs($admin)->post('/admin/marketing/automacoes/Nao-Existe/ligar', ['expected' => 0])->assertNotFound();

        $this->assertDatabaseCount('automations', 0);
    }

    public function test_staff_without_admin_cannot(): void
    {
        $this->automation->candidates = [$this->candidate(1, 'ana@exemplo.pt')];

        $requests = [
            ['get', route('admin.marketing.automations.index'), []],
            ['post', route('admin.marketing.automations.enable', TestAutomation::KEY), ['expected' => 1]],
            ['post', route('admin.marketing.automations.disable', TestAutomation::KEY), []],
            ['put', route('admin.marketing.automations.settings', ReviewRequestAutomation::KEY), ['url' => 'https://exemplo.pt']],
        ];

        foreach ($requests as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect('/login');
        }

        $production = User::factory()->production()->create();
        foreach ($requests as [$method, $url, $data]) {
            $this->actingAs($production)->{$method}($url, $data)->assertForbidden();
        }

        $this->assertDatabaseCount('automations', 0);
        $this->assertFalse($this->automations()->enabled(TestAutomation::KEY));
    }
}
