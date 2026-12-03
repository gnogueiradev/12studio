<?php

namespace App\Http\Controllers\Admin;

use App\Campaigns\AbTest;
use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignLanguage;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignTarget;
use App\Campaigns\CampaignTestSend;
use App\Campaigns\CampaignType;
use App\Campaigns\CustomSegment;
use App\Email\EmailFamily;
use App\Email\SendingRules;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Tracking\ClickTracking;
use App\Http\Controllers\Controller;
use App\Http\Requests\Newsletter\SaveNewsletterRequest;
use App\Marketing\MarketingStats;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\NewsletterSender;
use App\Support\LisbonTime;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * As campanhas (a newsletter mensal e os outros tipos de `CampaignType`):
 * escrever, escolher o tipo e o segmento, pre-visualizar, enviar um teste
 * para o proprio admin, e "Enviar agora" ou "Agendar". Os emails a serio
 * saem pelo NewsletterSender, a cada minuto.
 *
 * As horas de agendar escrevem-se e mostram-se em hora de Lisboa
 * (`email.timezone`); guardam-se no fuso da aplicacao.
 *
 * Uma newsletter guarda-se como modelo (EmailTemplate do tipo `blocks`) e uma
 * nova pode comecar de um modelo (`create?modelo=<id>`).
 */
class NewsletterController extends Controller
{
    public function index(ClickTracking $tracking): Response
    {
        $all = Newsletter::query()->latest('id')->get();

        // Os numeros so das que ja sairam (ou estao a sair), numa consulta.
        $stats = MarketingStats::campaigns(array_values(
            $all->filter(fn (Newsletter $newsletter): bool => $this->hasResults($newsletter))
                ->map(fn (Newsletter $newsletter): int => $newsletter->id)
                ->all(),
        ));

        $newsletters = $all
            ->map(function (Newsletter $newsletter) use ($stats): array {
                // A que esta a sair conta-se ao vivo; as outras guardaram os
                // numeros ao acabar.
                $live = $newsletter->status === Newsletter::STATUS_SENDING ? $newsletter->deliveryCounts() : null;

                return [
                    'id' => $newsletter->id,
                    'subject' => $newsletter->subject,
                    'type' => $newsletter->campaignType(),
                    // Como o editor o diz: o nome da lingua, ou "Todas, em português".
                    'language' => ($language = CampaignLanguage::of($newsletter)) === null ? 'Todas, em português' : CampaignLanguage::name($language),
                    'status' => $newsletter->status,
                    'scheduledAt' => LisbonTime::format($newsletter->scheduled_at),
                    'recipientsCount' => $newsletter->recipients_count,
                    'sentCount' => $live['sent'] ?? $newsletter->sent_count,
                    'failedCount' => $live['failed'] ?? $newsletter->failed_count,
                    'unknownCount' => $live['unknown'] ?? $newsletter->unknown_count,
                    'createdAt' => $newsletter->created_at?->format('Y-m-d H:i'),
                    'startedAt' => $newsletter->started_at?->format('Y-m-d H:i'),
                    'finishedAt' => $newsletter->finished_at?->format('Y-m-d H:i'),
                    'stats' => $stats[$newsletter->id] ?? null,
                ];
            })
            ->all();

        $lastSent = Newsletter::query()
            ->whereNotNull('finished_at')
            ->latest('finished_at')
            ->first();

        return Inertia::render('admin/newsletter/index', [
            'newsletters' => $newsletters,
            'confirmedCount' => $this->confirmedCount(),
            'lastSentAt' => $lastSent?->finished_at?->format('Y-m-d H:i'),
            'clickTracking' => $tracking->enabled(),
        ]);
    }

    /**
     * Em branco, ou com o assunto, o pre-cabecalho e as seccoes de um modelo
     * (`?modelo=<id>`). Um id que nao e de um modelo ignora-se: comeca em
     * branco, como sem ele.
     */
    public function create(Request $request, ClickTracking $tracking): Response
    {
        $id = filter_var($request->query('modelo'), FILTER_VALIDATE_INT);
        $template = $id === false ? null : EmailTemplate::query()
            ->where('type', EmailTemplate::TYPE_BLOCKS)
            ->find($id);
        $sections = $template === null ? [] : (array) ($template->content['sections'] ?? []);

        return Inertia::render('admin/newsletter/create', [
            'templates' => EmailTemplate::query()
                ->where('type', EmailTemplate::TYPE_BLOCKS)
                ->orderBy('name')
                ->orderBy('id')
                ->get(['id', 'name'])
                ->map(fn (EmailTemplate $model): array => ['id' => $model->id, 'name' => (string) $model->name])
                ->all(),
            'fromTemplate' => $template === null ? null : [
                'id' => $template->id,
                'name' => (string) $template->name,
                'subject' => $template->subject,
                'preheader' => $template->preheader,
                'sections' => $sections,
            ],
            // `?type=promo&subject=...` (o calendario de datas): so pre-preenche.
            'prefill' => $this->prefill($request),
            'clickTracking' => $tracking->enabled(),
            ...$this->campaignOptions(),
            ...$this->known($sections),
        ]);
    }

    /**
     * O tipo e o assunto pedidos no URL. So se aceita um tipo que existe e um
     * assunto de texto com o tamanho que a campanha aceita; o resto ignora-se.
     *
     * @return array{type: string|null, subject: string|null}
     */
    private function prefill(Request $request): array
    {
        $type = $request->query('type');
        $subject = $request->query('subject');
        $subject = is_string($subject) ? trim($subject) : null;

        return [
            'type' => is_string($type) && in_array($type, CampaignType::ALL, true) ? $type : null,
            'subject' => $subject !== null && $subject !== '' && mb_strlen($subject) <= 150 ? $subject : null,
        ];
    }

    public function store(SaveNewsletterRequest $request): RedirectResponse
    {
        $newsletter = Newsletter::query()->create([
            ...$request->attributesForModel(),
            'status' => Newsletter::STATUS_DRAFT,
            'created_by' => $request->user()?->id,
        ]);

        $this->toast('Rascunho criado.');

        return to_route('admin.newsletter.edit', $newsletter);
    }

    public function edit(Newsletter $newsletter, CampaignAudience $audience, ClickTracking $tracking, SendingRules $rules, AbTest $abTest): Response
    {
        $estimate = null;
        $audienceError = null;

        // So enquanto se pode mexer: depois de sair contam as linhas do envio.
        // Um segmento gravado que deixou de servir (uma categoria apagada) nao
        // parte a pagina: diz porque.
        if ($newsletter->isEditable()) {
            try {
                $estimate = $this->estimate($audience, $newsletter);
            } catch (ValidationException $e) {
                $audienceError = (string) collect($e->errors())->flatten()->first();
            }
        }

        return Inertia::render('admin/newsletter/edit', [
            'campaign' => [
                'id' => $newsletter->id,
                'subject' => $newsletter->subject,
                'preheader' => $newsletter->preheader,
                'sections' => $newsletter->sections,
                'status' => $newsletter->status,
                'type' => $newsletter->campaignType(),
                'locale' => CampaignLanguage::of($newsletter),
                // Uma linha de antes dos segmentos vai a todos (o primeiro).
                'segment' => $newsletter->segment ?? ['key' => CampaignType::segments($newsletter->campaignType())[0]],
                // O teste A/B do assunto (null sem segundo assunto).
                'subjectB' => $newsletter->subject_b,
                'abShare' => $newsletter->hasAbTest() ? $abTest->share($newsletter) : null,
                'abWaitHours' => $newsletter->hasAbTest() ? $abTest->waitHours($newsletter) : null,
                'editable' => $newsletter->isEditable(),
                'scheduledAt' => LisbonTime::format($newsletter->scheduled_at),
                'cancelledAt' => LisbonTime::format($newsletter->cancelled_at),
                'startedAt' => $newsletter->started_at?->format('Y-m-d H:i'),
                'finishedAt' => $newsletter->finished_at?->format('Y-m-d H:i'),
                // As horas em que pode sair (SendingRules): agenda-se das `opens`h00 as (`closes`-1)h59 de Lisboa.
                'sendingHours' => ['opens' => $rules->opens(), 'closes' => $rules->closes()],
            ],
            ...$this->campaignOptions($newsletter->locale),
            'audience' => $estimate,
            'audienceError' => $audienceError,
            'delivery' => $newsletter->isEditable() ? null : [
                ...$newsletter->deliveryCounts(),
                // Dos `pending`, os que esperam pela hora de inicio (horas de
                // silencio ou limite diario): nao estao presos.
                'waiting' => $newsletter->deliveries()
                    ->where('status', OutboundEmail::STATUS_QUEUED)
                    ->where('next_attempt_at', '>', now())
                    ->count(),
            ],
            'stats' => $this->hasResults($newsletter) ? MarketingStats::campaign($newsletter) : null,
            // Os dois assuntos, com os enviados, as pessoas que clicaram e a taxa de cada um.
            'abTest' => $newsletter->hasAbTest() && $this->hasResults($newsletter) ? [
                'subjectA' => $newsletter->subject,
                'subjectB' => (string) $newsletter->subject_b,
                'share' => $abTest->share($newsletter),
                'waitHours' => $abTest->waitHours($newsletter),
                ...$this->abResults($abTest, $newsletter),
                'winner' => $newsletter->ab_winner,
                'decidedAt' => LisbonTime::format($newsletter->ab_decided_at),
            ] : null,
            'clickTracking' => $tracking->enabled(),
            ...$this->known($newsletter->sections, $newsletter->segment),
        ]);
    }

    /**
     * Os numeros das duas variantes, com a chave em minusculas.
     *
     * @return array{a: array{sent: int, clickers: int, rate: float}, b: array{sent: int, clickers: int, rate: float}}
     */
    private function abResults(AbTest $abTest, Newsletter $newsletter): array
    {
        $results = $abTest->results($newsletter);

        return ['a' => $results[AbTest::VARIANT_A], 'b' => $results[AbTest::VARIANT_B]];
    }

    /** Os numeros (cliques, compras) so fazem sentido depois de arrancar o envio (a parada a meio inclusive). */
    private function hasResults(Newsletter $newsletter): bool
    {
        return $newsletter->hasResults();
    }

    /**
     * "Guardar como modelo": o que esta gravado na newsletter (o editor grava
     * antes), com o nome dado. Pode ser de uma que ja saiu.
     */
    public function saveAsTemplate(Request $request, Newsletter $newsletter, EmailTemplates $templates): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin?->isAdmin() === true, 403);

        $name = $request->input('name');

        try {
            $template = $templates->saveBlocks(
                null,
                is_string($name) ? $name : '',
                $newsletter->subject,
                $newsletter->preheader,
                $newsletter->sections,
                0,
                $admin,
            );
        } catch (StaleTemplateException $e) {
            throw ValidationException::withMessages(['name' => $e->getMessage()]);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages($this->templateErrors($e, $newsletter->sections));
        }

        $this->toast("Modelo \"{$template->name}\" guardado.");

        return back();
    }

    /**
     * Gravar uma mudanca volta a por uma agendada em rascunho (o que se
     * agendou ja nao e o que la esta). A gravacao e o regresso a rascunho
     * vao numa so transacao (IMMEDIATE no SQLite: o agendador espera), e o
     * estado volta-se a ler dentro dela: uma que o agendador arrancou entre
     * abrir a pagina e gravar e recusada como uma que ja saiu, sem escrever
     * nada.
     */
    public function update(SaveNewsletterRequest $request, Newsletter $newsletter, NewsletterSender $sender): RedirectResponse
    {
        $attributes = $request->attributesForModel();

        $reverted = DB::transaction(function () use ($newsletter, $attributes, $sender): bool {
            $fresh = $newsletter->fresh();
            abort_unless($fresh?->isEditable() === true, 403);

            // A pre-visualizacao, o teste e o envio gravam antes: sem nada
            // mudado, o que se agendou ainda e o que la esta.
            $fresh->fill($attributes);

            if (! $fresh->isDirty()) {
                return false;
            }

            $fresh->save();

            return $sender->touchedWhileScheduled($fresh);
        });

        $this->toast($reverted
            ? 'Rascunho guardado. Deixou de estar agendada: agenda outra vez quando estiver pronta.'
            : 'Rascunho guardado.');

        return back();
    }

    /**
     * Apaga-se um rascunho ou uma cancelada que nunca arrancou (sem
     * `started_at`): nao ha linhas de envio. Uma parada a meio (teste A/B)
     * tem emails que sairam a sério, e fica com o historico. Uma agendada
     * cancela-se primeiro. O estado confirma-se no proprio DELETE: uma que o
     * agendador arrancou entretanto fica.
     */
    public function destroy(Request $request, Newsletter $newsletter): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $deleted = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where(fn ($query) => $query
                ->where('status', Newsletter::STATUS_DRAFT)
                ->orWhere(fn ($cancelled) => $cancelled
                    ->where('status', Newsletter::STATUS_CANCELLED)
                    ->whereNull('started_at')))
            ->delete();

        abort_unless($deleted === 1, 403);

        $this->toast($newsletter->status === Newsletter::STATUS_CANCELLED ? 'Campanha cancelada apagada.' : 'Rascunho apagado.');

        return to_route('admin.newsletter.index');
    }

    /**
     * O email como vai sair, para o iframe do editor. O marcador do link de
     * saida fica por trocar.
     */
    public function preview(Request $request, Newsletter $newsletter, NewsletterRenderer $renderer): HttpResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        // Os links de sair e de preferencias so existem para cada destinatario:
        // na pre-visualizacao ficam inertes.
        $html = str_replace(
            [NewsletterRenderer::UNSUBSCRIBE_MARKER, NewsletterRenderer::PREFERENCES_MARKER],
            '#',
            $renderer->render($newsletter, CampaignLanguage::renderable($newsletter))['html'],
        );

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * Um teste, so para o admin que o pede, e na hora (`CampaignTestSend`, o
     * mesmo do MCP). Nao toca em destinatarios nem em inscricoes.
     */
    public function test(Request $request, Newsletter $newsletter, CampaignTestSend $testSend): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin?->isAdmin() === true, 403);

        $testSend->send($newsletter, $admin);

        $this->toast("Teste enviado para {$admin->email}.");

        return back();
    }

    /**
     * "Enviar": congela o conteudo e a lista. Numa newsletter (o tipo), se a
     * ultima newsletter saiu ha menos de `newsletter.warn_days`, pede uma
     * segunda confirmacao (`confirm_recent`).
     */
    public function send(Request $request, Newsletter $newsletter, NewsletterSender $sender): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $request->validate(['confirm_recent' => ['sometimes', 'boolean']]);

        // Primeiro o que nao tem volta (outra a sair, esta ja saiu): nao vale
        // a pena pedir a segunda confirmacao para depois recusar.
        $sender->ensureCanStart($newsletter);
        $this->ensureRecentConfirmed($request, $newsletter, $sender);

        $sender->start($newsletter);

        $count = $newsletter->refresh()->recipients_count;
        $this->toast($count === 1
            ? 'A campanha vai sair para 1 pessoa.'
            : "A campanha vai sair para {$count} pessoas.");

        return back();
    }

    /** "Tentar outra vez os falhados": so as `failed`, nunca as `unknown`. */
    public function retry(Request $request, Newsletter $newsletter, NewsletterSender $sender): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $count = $sender->retryFailed($newsletter);

        $this->toast(match ($count) {
            0 => 'Não há emails falhados para repetir.',
            1 => '1 email volta a sair.',
            default => "{$count} emails voltam a sair.",
        });

        return back();
    }

    /**
     * "Agendar": `scheduled_at` e a hora de Lisboa (`Y-m-d\TH:i`, a de um
     * `<input type="datetime-local">`). O `NewsletterSender::schedule` valida
     * a janela; a segunda confirmacao (`confirm_recent`) e a do "Enviar".
     * Uma agendada pode mudar de hora.
     */
    public function schedule(Request $request, Newsletter $newsletter, NewsletterSender $sender, CampaignAudience $audience): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $request->validate([
            'scheduled_at' => ['required', 'string', 'date_format:Y-m-d\TH:i'],
            'confirm_recent' => ['sometimes', 'boolean'],
        ]);

        $at = CarbonImmutable::createFromFormat('Y-m-d\TH:i', (string) $request->input('scheduled_at'), (string) config('email.timezone'));

        if (! $at instanceof CarbonImmutable) {
            throw ValidationException::withMessages(['scheduled_at' => 'Escolhe o dia e a hora.']);
        }

        // Primeiro o que nao tem volta (o estado, a hora), como no "Enviar":
        // nao vale a pena pedir a segunda confirmacao para depois recusar.
        $sender->ensureCanSchedule($newsletter, $at);
        $this->ensureRecentConfirmed($request, $newsletter, $sender);

        $sender->schedule($newsletter, $at);

        $this->toast('Agendada. '.$audience->sentence(
            $audience->estimate($newsletter),
            $newsletter->scheduled_at?->toImmutable(),
            CampaignLanguage::of($newsletter),
            $newsletter->segment,
        ));

        return back();
    }

    /**
     * "Cancelar agendamento": de uma agendada, antes de arrancar. Um teste A/B
     * a sair tambem se cancela ("Parar o envio do resto"): o que ja saiu
     * fica e o que esta na fila salta. Outras campanhas a sair nao param.
     */
    public function cancel(Request $request, Newsletter $newsletter, NewsletterSender $sender): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $wasSending = $newsletter->status === Newsletter::STATUS_SENDING;

        $sender->cancel($newsletter);

        $this->toast($wasSending
            ? 'Envio parado. O resto da audiência já não recebe a campanha.'
            : 'Agendamento cancelado. A campanha já não sai.');

        return back();
    }

    /**
     * Quantos recebem e quantos saltam, e a frase, para o painel de envio.
     * Pelo tipo e pelo segmento do pedido (`?type=&segment[key]=`), para o
     * painel acompanhar o editor antes de gravar; sem eles, os gravados.
     * So numeros: nunca um email.
     */
    public function audience(Request $request, Newsletter $newsletter, CampaignAudience $audience): JsonResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        // A mesma regra do gravar (`SaveNewsletterRequest`).
        $target = CampaignTarget::resolve($newsletter, $request->query());

        // Uma copia so em memoria (com o estado e a hora): nada se grava.
        $probe = $newsletter->replicate()->forceFill($target);

        return response()->json($this->estimate($audience, $probe));
    }

    /**
     * Os produtos e as imagens que as seccoes ja escolheram (e os produtos
     * das condicoes de um segmento "a medida"), para o editor os mostrar sem
     * os ir buscar.
     *
     * @param  array<mixed>  $sections
     * @param  array<string, mixed>|null  $segment
     * @return array{knownProducts: array<int|string, array<string, mixed>>, knownMedia: array<int|string, array<string, mixed>>}
     */
    private function known(array $sections, ?array $segment = null): array
    {
        $sections = collect($sections)->filter(fn (mixed $section): bool => is_array($section));
        $productIds = $sections
            ->where('type', 'products')
            ->flatMap(fn (array $section): array => (array) ($section['product_ids'] ?? []))
            ->merge(collect((array) ($segment['rules'] ?? []))
                ->filter(fn (mixed $rule): bool => is_array($rule) && in_array($rule['field'] ?? null, [CustomSegment::BOUGHT_PRODUCT, CustomSegment::NOT_BOUGHT_PRODUCT], true))
                ->pluck('value'))
            ->all();
        $columnMediaIds = $sections
            ->where('type', 'columns')
            ->flatMap(fn (array $section): array => collect((array) ($section['columns'] ?? []))
                ->filter(fn (mixed $column): bool => is_array($column))
                ->pluck('media_id')
                ->all());
        $mediaIds = $sections->where('type', 'image')->pluck('media_id')
            ->merge($columnMediaIds)
            ->filter()
            ->unique()
            ->values()
            ->all();

        return [
            'knownProducts' => Product::query()
                ->whereIn('id', $productIds)
                ->with('images')
                ->get()
                ->map(fn (Product $product): array => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'status' => $product->status,
                    'image' => $product->images->first()?->responsive($product->name)['src'],
                    'href' => '/produtos/'.$product->slug,
                ])
                ->keyBy('id')
                ->all(),
            'knownMedia' => Media::query()
                ->whereIn('id', $mediaIds)
                ->get()
                ->map(fn (Media $media): array => [
                    'id' => $media->id,
                    'name' => $media->original_name,
                    'alt' => $media->alt,
                    'width' => $media->width,
                    'height' => $media->height,
                    'size' => $media->size,
                    'image' => $media->responsive($media->alt ?? ''),
                ])
                ->keyBy('id')
                ->all(),
        ];
    }

    /**
     * O `estimate` e a frase. A hora so numa agendada; senao "agora".
     *
     * @return array{recipients: int, skipped: array{suppressed: int, no_base: int}, sentence: string}
     *
     * @throws ValidationException se o segmento deixou de servir
     */
    private function estimate(CampaignAudience $audience, Newsletter $campaign): array
    {
        $estimate = $audience->estimate($campaign);
        $at = $campaign->status === Newsletter::STATUS_SCHEDULED ? $campaign->scheduled_at?->toImmutable() : null;

        return [...$estimate, 'sentence' => $audience->sentence($estimate, $at, CampaignLanguage::of($campaign), $campaign->segment)];
    }

    /**
     * Os tipos (com os segmentos e os blocos de cada um) e as categorias que
     * o segmento `category` pode escolher (as arquivadas nao).
     *
     * E as linguas que se podem escolher (`CampaignLanguage::options`; com a
     * da campanha gravada, mesmo que a loja a tenha desligado).
     *
     * @return array{marketingTypes: list<string>, types: list<array{value: string, label: string, segments: list<string>, blocks: list<string>}>, categories: array<int, array{id: int, name: string}>, locales: list<array{value: string|null, label: string, disabled?: true}>}
     */
    private function campaignOptions(?string $savedLocale = null): array
    {
        return [
            // Os tipos de marketing (o "a medida" tem neles mais duas condicoes).
            // Fora de `types[]`, que tem um formato fixo.
            'marketingTypes' => array_values(array_filter(CampaignType::ALL, fn (string $type): bool => CampaignType::family($type) === EmailFamily::MARKETING)),
            'types' => array_map(fn (string $type): array => [
                'value' => $type,
                'label' => CampaignType::label($type),
                // Mais o "a medida", onde o tipo o aceita (fica fora de `segments()`).
                'segments' => [...CampaignType::segments($type), ...(CampaignType::allowsCustom($type) ? [CampaignSegment::CUSTOM] : [])],
                'blocks' => CampaignType::blocks($type),
            ], CampaignType::ALL),
            'categories' => Category::query()
                ->whereIn('status', ['visible', 'hidden'])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Category $category): array => ['id' => $category->id, 'name' => (string) $category->name])
                ->all(),
            'locales' => CampaignLanguage::options($savedLocale),
        ];
    }

    /**
     * So a newsletter promete 1 email por mes: se a ultima saiu ha menos de
     * `newsletter.warn_days`, pede a segunda confirmacao (`confirm_recent`).
     *
     * @throws ValidationException
     */
    private function ensureRecentConfirmed(Request $request, Newsletter $newsletter, NewsletterSender $sender): void
    {
        $days = $sender->monthlyWarning($newsletter);

        if ($days !== null && ! $request->boolean('confirm_recent')) {
            throw ValidationException::withMessages([
                'confirm_recent' => NewsletterSender::monthlyWarningMessage($days),
            ]);
        }
    }

    private function confirmedCount(): int
    {
        return NewsletterSubscription::query()
            ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
            ->count();
    }

    /**
     * Os erros de "Guardar como modelo". O editor so mostra um, ao lado do
     * nome: um erro de uma seccao diz que e de uma seccao e, no cupao, que
     * o problema e o cupao (o codigo deixou de servir depois de gravado).
     *
     * @param  array<mixed>  $sections
     * @return array<string, string>
     */
    private function templateErrors(ValidationException $e, array $sections): array
    {
        $errors = [];

        foreach ($e->errors() as $key => $messages) {
            $message = (string) ($messages[0] ?? '');

            if (preg_match('/^sections\.(\d+)\.(\w+)$/', $key, $match) !== 1) {
                $errors[$key] = $message;

                continue;
            }

            $section = $sections[(int) $match[1]] ?? null;
            $isCoupon = is_array($section) && ($section['type'] ?? null) === 'coupon' && $match[2] === 'code';

            if ($isCoupon) {
                $code = is_string($section['code'] ?? null) ? trim($section['code']) : '';
                $message = $code === ''
                    ? 'O cupão não tem código.'
                    : "O cupão {$code} já não é válido. {$message}";
            }

            $errors[$key] = 'Há uma secção inválida: '.$message;
        }

        return $errors;
    }
}
