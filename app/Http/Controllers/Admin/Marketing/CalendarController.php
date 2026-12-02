<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminActionRequest;
use App\Http\Requests\Marketing\StoreMarketingDateRequest;
use App\Marketing\SeasonalCalendar;
use App\Models\MarketingDate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\Rule;

/**
 * As datas do calendario de marketing: acrescentar e apagar as do dono e
 * esconder ou mostrar as do catalogo. Nao manda emails nem e critico: serve
 * qualquer admin. O cartao vive no painel (`DashboardController`).
 */
class CalendarController extends Controller
{
    public function __construct(private readonly SeasonalCalendar $calendar) {}

    public function store(StoreMarketingDateRequest $request): RedirectResponse
    {
        $data = $request->validated();

        MarketingDate::query()->create([
            'name' => trim((string) $data['name']),
            'month' => (int) $data['month'],
            'day' => (int) $data['day'],
            'lead_days' => (int) $data['lead_days'],
            'subject' => ($subject = trim((string) ($data['subject'] ?? ''))) === '' ? null : $subject,
        ]);

        $this->toast('Data acrescentada.');

        return to_route('admin.marketing.dashboard');
    }

    public function destroy(AdminActionRequest $request, MarketingDate $date): RedirectResponse
    {
        $date->delete();

        $this->toast('Data apagada.');

        return to_route('admin.marketing.dashboard');
    }

    /** Esconde ou mostra uma data do catalogo (mexer nela nao apaga nada). */
    public function visibility(AdminActionRequest $request): RedirectResponse
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(SeasonalCalendar::keys())],
            'hidden' => ['required', 'boolean'],
        ]);

        $data['hidden'] ? $this->calendar->hide($data['key']) : $this->calendar->show($data['key']);

        $this->toast($data['hidden'] ? 'Data escondida.' : 'Data à vista.');

        return to_route('admin.marketing.dashboard');
    }
}
