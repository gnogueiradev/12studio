<?php

namespace Tests\Feature\Marketing;

use App\Marketing\SeasonalCalendar;
use App\Models\MarketingDate;
use App\Models\User;
use App\Services\SettingService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * O calendario de datas sazonais: o catalogo fixo, as datas do dono, as que
 * ele esconde e o cartao "Proximas datas" do painel de Marketing.
 */
class SeasonalCalendarTest extends TestCase
{
    use RefreshDatabase;

    private function calendar(): SeasonalCalendar
    {
        return app(SeasonalCalendar::class);
    }

    private function day(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC')->startOfDay();
    }

    /** @return list<string> as chaves, pela ordem das datas */
    private function keys(string $from, int $days = 90): array
    {
        return array_column($this->calendar()->upcoming($this->day($from), $days), 'key');
    }

    public function test_easter_is_computed_for_2026_2027_and_2028(): void
    {
        $this->assertSame('2026-04-05', SeasonalCalendar::easter(2026)->toDateString());
        $this->assertSame('2027-03-28', SeasonalCalendar::easter(2027)->toDateString());
        $this->assertSame('2028-04-16', SeasonalCalendar::easter(2028)->toDateString());
    }

    public function test_mothers_day_is_the_first_sunday_of_may(): void
    {
        $this->assertSame('2027-05-02', SeasonalCalendar::date('mothers_day', 2027)->toDateString());
        $this->assertSame('2026-05-03', SeasonalCalendar::date('mothers_day', 2026)->toDateString());
        // 1 de maio de 2033 e domingo: e esse o dia, nao o seguinte.
        $this->assertSame('2033-05-01', SeasonalCalendar::date('mothers_day', 2033)->toDateString());
    }

    public function test_black_friday_is_the_day_after_the_fourth_thursday_of_november(): void
    {
        $this->assertSame('2026-11-27', SeasonalCalendar::date('black_friday', 2026)->toDateString());
        // 1 de novembro de 2029 e quinta-feira: a quarta e a 22, a Black Friday a 23.
        $this->assertSame('2029-11-23', SeasonalCalendar::date('black_friday', 2029)->toDateString());
        $this->assertSame('2027-11-26', SeasonalCalendar::date('black_friday', 2027)->toDateString());
        $this->assertSame('2026-11-30', SeasonalCalendar::date('cyber_monday', 2026)->toDateString());
    }

    public function test_the_window_of_90_days_from_mid_december_has_christmas_new_year_and_valentines(): void
    {
        $this->travelTo('2026-12-15 12:00:00');
        $keys = $this->keys('2026-12-15');

        $this->assertSame(['christmas', 'new_year', 'valentines'], $keys);

        $rows = $this->calendar()->upcoming($this->day('2026-12-15'), 90);
        $this->assertSame('2026-12-25', $rows[0]['date']);
        $this->assertSame('2027-01-01', $rows[1]['date']);
        $this->assertSame('2027-02-14', $rows[2]['date']);
        // O Natal pede 30 dias: ja passou o prazo de preparar.
        $this->assertSame('2026-11-25', $rows[0]['prepare_by']);
        $this->assertTrue($rows[0]['prepare_expired']);
        $this->assertSame(10, $rows[0]['days_until']);
        // O Dia dos Namorados pede 14 dias.
        $this->assertSame('2027-01-31', $rows[2]['prepare_by']);
        $this->assertFalse($rows[2]['prepare_expired']);
        $this->assertSame('Prendas para o Natal', $rows[0]['subject']);
    }

    public function test_the_deadline_and_the_days_left_count_from_today_not_from_the_window_start(): void
    {
        $this->travelTo('2026-12-02 12:00:00');

        // Uma janela que comeca no futuro: o Dia da Mae continua longe e a preparar a tempo.
        $row = $this->calendar()->upcoming($this->day('2027-05-01'), 40)[0];

        $this->assertSame('mothers_day', $row['key']);
        $this->assertSame('2027-04-18', $row['prepare_by']);
        $this->assertFalse($row['prepare_expired']);
        $this->assertSame(151, $row['days_until']);

        // E a partir de hoje, um prazo que ja passou continua a passado.
        $this->travelTo('2027-04-20 12:00:00');
        $row = $this->calendar()->upcoming($this->day('2027-05-01'), 40)[0];
        $this->assertTrue($row['prepare_expired']);
        $this->assertSame(12, $row['days_until']);
    }

    public function test_the_window_includes_today_and_the_last_day(): void
    {
        $this->assertContains('christmas', $this->keys('2026-12-25', 0));
        $this->assertContains('christmas', $this->keys('2026-11-25', 30));
        $this->assertNotContains('christmas', $this->keys('2026-11-25', 29));
    }

    public function test_hidden_catalogue_dates_are_left_out(): void
    {
        $this->calendar()->hide('christmas');

        $this->assertSame(['new_year', 'valentines'], $this->keys('2026-12-15'));
        $this->assertSame(['christmas'], app(SettingService::class)->get('marketing.calendar.hidden'));

        $this->calendar()->show('christmas');
        $this->assertSame(['christmas', 'new_year', 'valentines'], $this->keys('2026-12-15'));
    }

    public function test_own_dates_repeat_every_year_and_mix_into_the_list(): void
    {
        MarketingDate::query()->create(['name' => 'Aniversário da loja', 'month' => 1, 'day' => 20, 'lead_days' => 7, 'subject' => null]);

        $rows = $this->calendar()->upcoming($this->day('2026-12-15'), 90);

        $this->assertSame(['christmas', 'new_year', 'own:'.MarketingDate::query()->value('id'), 'valentines'], array_column($rows, 'key'));
        $own = $rows[2];
        $this->assertSame('own', $own['source']);
        $this->assertSame('Aniversário da loja', $own['name']);
        $this->assertSame('2027-01-20', $own['date']);
        $this->assertSame('2027-01-13', $own['prepare_by']);
        // Sem assunto proprio, sugere-se o nome.
        $this->assertSame('Aniversário da loja', $own['subject']);

        // E repete-se no ano seguinte.
        $next = $this->calendar()->upcoming($this->day('2027-01-02'), 30);
        $this->assertSame('2027-01-20', $next[0]['date']);
    }

    public function test_the_29th_of_february_falls_on_the_28th_in_a_common_year(): void
    {
        MarketingDate::query()->create(['name' => 'Bissexto', 'month' => 2, 'day' => 29, 'lead_days' => 3, 'subject' => 'Um dia a mais']);

        $own = fn (array $rows): array => array_values(array_filter($rows, fn (array $row): bool => $row['source'] === 'own'));

        $common = $own($this->calendar()->upcoming($this->day('2027-02-01'), 30));
        $this->assertSame('2027-02-28', $common[0]['date']);
        $this->assertSame('Um dia a mais', $common[0]['subject']);

        $leap = $this->calendar()->upcoming($this->day('2028-02-01'), 30);
        $this->assertSame('2028-02-29', $own($leap)[0]['date']);
    }

    public function test_the_dashboard_card_lists_the_next_dates_counted_in_lisbon(): void
    {
        // 23:30 UTC de 14/7 em horario de verao ja e 15/7 em Lisboa.
        $this->travelTo('2026-07-14 23:30:00');
        MarketingDate::query()->create(['name' => 'Dia de hoje', 'month' => 7, 'day' => 15, 'lead_days' => 0, 'subject' => null]);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.marketing.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('calendar.today', '2026-07-15')
                ->where('calendar.upcoming.0.name', 'Dia de hoje')
                ->where('calendar.upcoming.0.date', '2026-07-15')
                ->where('calendar.upcoming.0.days_until', 0)
                ->where('calendar.upcoming.1.key', 'back_to_school')
                ->has('calendar.catalogue', 11)
                ->has('calendar.own', 1));
    }

    public function test_the_dashboard_hides_hidden_dates_but_still_offers_them_in_the_manager(): void
    {
        $this->travelTo('2026-12-15 12:00:00');
        $this->calendar()->hide('christmas');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.marketing.dashboard'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('calendar.upcoming.0.key', 'new_year')
                ->where('calendar.catalogue.10', ['key' => 'christmas', 'name' => 'Natal', 'hidden' => true]));
    }

    public function test_an_admin_adds_and_deletes_own_dates(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.store'), ['name' => 'Feira de Natal', 'month' => 12, 'day' => 8, 'lead_days' => 21, 'subject' => 'Vimos à feira'])
            ->assertRedirect(route('admin.marketing.dashboard'));

        $date = MarketingDate::query()->firstOrFail();
        $this->assertSame([12, 8, 21], [$date->month, $date->day, $date->lead_days]);

        $this->actingAs($admin)
            ->delete(route('admin.marketing.dates.destroy', $date))
            ->assertRedirect(route('admin.marketing.dashboard'));

        $this->assertSame(0, MarketingDate::query()->count());
    }

    public function test_an_admin_hides_and_shows_a_catalogue_date(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.visibility'), ['key' => 'halloween', 'hidden' => true])
            ->assertRedirect(route('admin.marketing.dashboard'));
        $this->assertSame(['halloween'], $this->calendar()->hidden());

        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.visibility'), ['key' => 'halloween', 'hidden' => false])
            ->assertRedirect();
        $this->assertSame([], $this->calendar()->hidden());

        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.visibility'), ['key' => 'nao_existe', 'hidden' => true])
            ->assertSessionHasErrors('key');
    }

    public function test_only_admins_can_touch_the_calendar(): void
    {
        $body = ['name' => 'X', 'month' => 1, 'day' => 1, 'lead_days' => 1];
        $date = MarketingDate::query()->create($body);

        $this->post(route('admin.marketing.dates.store'), $body)->assertRedirect('/login');
        $this->delete(route('admin.marketing.dates.destroy', $date))->assertRedirect('/login');

        $production = User::factory()->production()->create();
        $this->actingAs($production)->post(route('admin.marketing.dates.store'), $body)->assertForbidden();
        $this->actingAs($production)->delete(route('admin.marketing.dates.destroy', $date))->assertForbidden();
        $this->actingAs($production)->post(route('admin.marketing.dates.visibility'), ['key' => 'easter', 'hidden' => true])->assertForbidden();

        $this->assertSame(1, MarketingDate::query()->count());
        $this->assertSame([], $this->calendar()->hidden());
    }

    public function test_own_dates_are_validated(): void
    {
        $admin = User::factory()->admin()->create();
        $valid = ['name' => 'Feira', 'month' => 6, 'day' => 10, 'lead_days' => 14, 'subject' => null];

        // 31 de abril nao existe.
        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.store'), [...$valid, 'month' => 4, 'day' => 31])
            ->assertSessionHasErrors('day');
        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.store'), [...$valid, 'lead_days' => 91])
            ->assertSessionHasErrors('lead_days');
        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.store'), [...$valid, 'month' => 13])
            ->assertSessionHasErrors('month');
        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.store'), [...$valid, 'name' => ''])
            ->assertSessionHasErrors('name');
        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.store'), [...$valid, 'subject' => str_repeat('a', 151)])
            ->assertSessionHasErrors('subject');
        $this->assertSame(0, MarketingDate::query()->count());

        // 29/2 e valido (existe nos anos bissextos); 90 dias tambem.
        $this->actingAs($admin)
            ->post(route('admin.marketing.dates.store'), [...$valid, 'month' => 2, 'day' => 29, 'lead_days' => 90])
            ->assertSessionHasNoErrors();
        $this->assertSame(1, MarketingDate::query()->count());
    }

    public function test_the_new_campaign_is_prefilled_with_type_and_subject(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.newsletter.create', ['type' => 'promo', 'subject' => 'Prendas para o Dia da Mãe']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('prefill', ['type' => 'promo', 'subject' => 'Prendas para o Dia da Mãe']));
    }

    public function test_an_invalid_type_or_subject_in_the_query_is_ignored(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('admin.newsletter.create', ['type' => 'inventado', 'subject' => str_repeat('a', 151)]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('prefill', ['type' => null, 'subject' => null]));

        $this->actingAs($admin)
            ->get(route('admin.newsletter.create', ['type' => ['x'], 'subject' => ['y']]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('prefill', ['type' => null, 'subject' => null]));

        $this->actingAs($admin)
            ->get(route('admin.newsletter.create'))
            ->assertInertia(fn (Assert $page) => $page->where('prefill', ['type' => null, 'subject' => null]));
    }
}
