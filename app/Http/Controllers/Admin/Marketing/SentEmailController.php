<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Automations\Automations;
use App\Email\SentEmails;
use App\Email\Templates\TemplateCatalog;
use App\Email\Tracking\ClickTracking;
use App\Http\Controllers\Controller;
use App\Marketing\ContactKey;
use App\Marketing\Contacts;
use App\Models\EmailLink;
use App\Models\Newsletter;
use App\Models\OutboundEmail;
use App\Support\LisbonTime;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Os emails enviados no backoffice: tudo o que a loja mandou (menos a familia
 * interna e a equipa), com filtros e, ao abrir um, o detalhe. So leitura.
 * A pessoa filtra-se por uma `ContactKey`, nunca pelo email no URL.
 */
class SentEmailController extends Controller
{
    /** Quantas newsletters oferece o filtro de origem. */
    public const NEWSLETTER_OPTIONS = 50;

    public function __construct(
        private readonly SentEmails $sent,
        private readonly Contacts $contacts,
        private readonly Automations $automations,
    ) {}

    public function index(Request $request, ClickTracking $tracking): Response
    {
        $person = $this->string($request, 'pessoa');
        $email = $person === null ? null : ContactKey::decode($person);

        $filters = SentEmails::sanitize(array_filter([
            'q' => $this->string($request, 'q'),
            'family' => $this->string($request, 'familia'),
            'status' => $this->string($request, 'estado'),
            'kind' => $this->string($request, 'tipo'),
            'source' => $this->string($request, 'origem'),
            'from' => $this->string($request, 'de'),
            'to' => $this->string($request, 'ate'),
            'email' => $email,
        ], fn (?string $value): bool => $value !== null));

        $clicks = $tracking->enabled();
        $emails = $this->sent
            ->list($filters, max(1, $request->integer('page', 1)))
            ->appends($request->except(['ver', 'page']));

        $names = $this->contacts->knownNames(
            array_values(array_map(fn (OutboundEmail $row): string => $row->email, $emails->items())),
        );

        $emails = $emails->through(fn (OutboundEmail $row): array => [
            'id' => $row->id,
            'email' => $row->email,
            'contactKey' => array_key_exists($row->email, $names) ? ContactKey::encode($row->email) : null,
            'name' => $names[$row->email] ?? null,
            'family' => $row->family,
            'kind' => $row->kind,
            'sourceLabel' => $this->sourceLabel($row),
            'status' => $row->status,
            'skipReason' => $row->skip_reason,
            'problem' => $row->problem,
            'nextAttemptAt' => LisbonTime::format($row->next_attempt_at),
            'sentAt' => LisbonTime::format($row->sent_at),
            'createdAt' => LisbonTime::format($row->created_at),
            'clicks' => $clicks ? (int) $row->getAttribute('clicks_total') : null,
        ]);

        return Inertia::render('admin/marketing/emails', [
            'emails' => $emails,
            'filters' => [
                'q' => $filters['q'] ?? '',
                'familia' => $filters['family'] ?? '',
                'estado' => $filters['status'] ?? '',
                'tipo' => $filters['kind'] ?? '',
                'origem' => $filters['source'] ?? '',
                'de' => $filters['from'] ?? '',
                'ate' => $filters['to'] ?? '',
                'pessoa' => $email === null ? '' : (string) $person,
            ],
            'sources' => $this->sources(),
            'clickTracking' => $clicks,
            'detail' => $this->detail($request),
        ]);
    }

    /**
     * O detalhe do email de `?ver={id}`, ou null sem ele (ou com um id que
     * nao serve, ou de um email que a pagina nao mostra).
     *
     * @return array<string, mixed>|null
     */
    private function detail(Request $request): ?array
    {
        $id = $this->string($request, 'ver');

        if ($id === null || preg_match('/^[0-9]{1,18}$/', $id) !== 1) {
            return null;
        }

        $email = $this->sent->find((int) $id);

        if ($email === null) {
            return null;
        }

        return [
            'id' => $email->id,
            'attempts' => $email->attempts,
            'providerMessageId' => $email->provider_message_id,
            'templateVersion' => $email->template_version,
            'locale' => $email->locale,
            'variant' => $email->variant,
            'links' => $email->links->map(fn (EmailLink $link): array => [
                'url' => $link->url,
                'clicks' => $link->clicks,
                'firstClickedAt' => LisbonTime::format($link->first_clicked_at),
            ])->all(),
            'templatePreviewUrl' => array_key_exists($email->kind, TemplateCatalog::all())
                ? route('admin.marketing.templates.preview', $email->kind)
                : null,
        ];
    }

    /**
     * As opcoes do filtro de origem: as automacoes e as ultimas newsletters.
     *
     * @return array{automations: list<array{value: string, label: string}>, newsletters: list<array{value: string, label: string}>}
     */
    private function sources(): array
    {
        $automations = [];

        foreach ($this->automations->all() as $key => $automation) {
            $automations[] = ['value' => 'automation:'.$key, 'label' => $automation->label()];
        }

        $newsletters = [];

        foreach (Newsletter::query()->orderByDesc('id')->limit(self::NEWSLETTER_OPTIONS)->get(['id', 'subject']) as $newsletter) {
            $newsletters[] = ['value' => 'newsletter:'.$newsletter->id, 'label' => $newsletter->subject];
        }

        return ['automations' => $automations, 'newsletters' => $newsletters];
    }

    /** O assunto da newsletter, ou a automacao (com o passo, a partir do segundo). */
    private function sourceLabel(OutboundEmail $row): ?string
    {
        $newsletter = $row->getAttribute('source_newsletter');

        if (is_string($newsletter)) {
            return $newsletter;
        }

        $key = $row->getAttribute('source_automation');

        if (! is_string($key)) {
            return null;
        }

        $label = ($this->automations->all()[$key] ?? null)?->label() ?? $key;
        $step = (int) $row->getAttribute('source_step');

        return $step > 1 ? $label.' · passo '.$step : $label;
    }

    /** Um valor da query string que e texto; um array ou nada ficam de fora. */
    private function string(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
