<?php

namespace App\Http\Controllers\Admin;

use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Newsletter\SaveNewsletterRequest;
use App\Mail\NewsletterMail;
use App\Models\Category;
use App\Models\EmailTemplate;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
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
    public function index(): Response
    {
        $newsletters = Newsletter::query()
            ->latest('id')
            ->get()
            ->map(function (Newsletter $newsletter): array {
                // A que esta a sair conta-se ao vivo; as outras guardaram os
                // numeros ao acabar.
                $live = $newsletter->status === Newsletter::STATUS_SENDING ? $newsletter->deliveryCounts() : null;

                return [
                    'id' => $newsletter->id,
                    'subject' => $newsletter->subject,
                    'type' => $newsletter->campaignType(),
                    'status' => $newsletter->status,
                    'scheduledAt' => $this->lisbon($newsletter->scheduled_at),
                    'recipientsCount' => $newsletter->recipients_count,
                    'sentCount' => $live['sent'] ?? $newsletter->sent_count,
                    'failedCount' => $live['failed'] ?? $newsletter->failed_count,
                    'unknownCount' => $live['unknown'] ?? $newsletter->unknown_count,
                    'createdAt' => $newsletter->created_at?->format('Y-m-d H:i'),
                    'finishedAt' => $newsletter->finished_at?->format('Y-m-d H:i'),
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
        ]);
    }

    /**
     * Em branco, ou com o assunto, o pre-cabecalho e as seccoes de um modelo
     * (`?modelo=<id>`). Um id que nao e de um modelo ignora-se: comeca em
     * branco, como sem ele.
     */
    public function create(Request $request): Response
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
            ...$this->campaignOptions(),
            ...$this->known($sections),
        ]);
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

    public function edit(Newsletter $newsletter, CampaignAudience $audience): Response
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
                // Uma linha de antes dos segmentos vai a todos (o primeiro).
                'segment' => $newsletter->segment ?? ['key' => CampaignType::segments($newsletter->campaignType())[0]],
                'editable' => $newsletter->isEditable(),
                'scheduledAt' => $this->lisbon($newsletter->scheduled_at),
                'cancelledAt' => $this->lisbon($newsletter->cancelled_at),
                'startedAt' => $newsletter->started_at?->format('Y-m-d H:i'),
                'finishedAt' => $newsletter->finished_at?->format('Y-m-d H:i'),
            ],
            ...$this->campaignOptions(),
            'audience' => $estimate,
            'audienceError' => $audienceError,
            'confirmedCount' => $this->confirmedCount(),
            'delivery' => $newsletter->isEditable() ? null : [
                ...$newsletter->deliveryCounts(),
                // Dos `pending`, os que esperam pelas 09:00 (horas de
                // silencio ou limite diario): nao estao presos.
                'waiting' => $newsletter->deliveries()
                    ->where('status', OutboundEmail::STATUS_QUEUED)
                    ->where('next_attempt_at', '>', now())
                    ->count(),
            ],
            ...$this->known($newsletter->sections),
        ]);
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

    public function destroy(Request $request, Newsletter $newsletter): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() && $newsletter->isEditable(), 403);

        $newsletter->delete();

        $this->toast('Rascunho apagado.');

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
            $renderer->render($newsletter)['html'],
        );

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Frame-Options' => 'SAMEORIGIN',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /**
     * Um teste, so para o admin que o pede, e na hora. Nao toca em
     * destinatarios nem em inscricoes. Sai com a familia e o `kind` do tipo,
     * e com os links que essa familia tem (o aviso de servico, nenhum); como
     * o admin nao tem inscricao, apontam para a loja.
     */
    public function test(Request $request, Newsletter $newsletter, NewsletterRenderer $renderer): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin?->isAdmin() === true, 403);

        $rendered = $renderer->render($newsletter);
        $type = $newsletter->campaignType();
        $family = CampaignType::family($type);
        $shop = rtrim((string) config('app.url'), '/').'/';

        Mail::to($admin->email)->send(new NewsletterMail(
            '[Teste] '.$newsletter->subject,
            (string) $newsletter->preheader,
            $rendered['html'],
            $rendered['text'],
            $family === EmailFamily::TRANSACTIONAL ? null : $shop,
            $family === EmailFamily::MARKETING ? $shop : null,
            $family,
            CampaignType::kind($type),
        ));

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
            ? 'A newsletter vai sair para 1 pessoa.'
            : "A newsletter vai sair para {$count} pessoas.");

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

        // Primeiro o que nao tem volta, como no "Enviar".
        $sender->ensureMailerSendsOnce();

        if (! $newsletter->isEditable()) {
            throw ValidationException::withMessages(['newsletter' => 'Esta campanha já saiu.']);
        }

        $this->ensureRecentConfirmed($request, $newsletter, $sender);

        $sender->schedule($newsletter, $at);

        $this->toast('Agendada. '.$audience->sentence(
            $audience->estimate($newsletter),
            $newsletter->scheduled_at?->toImmutable(),
        ));

        return back();
    }

    /** "Cancelar agendamento": so de uma agendada, antes de arrancar. */
    public function cancel(Request $request, Newsletter $newsletter, NewsletterSender $sender): RedirectResponse
    {
        abort_unless($request->user()?->isAdmin() === true, 403);

        $sender->cancel($newsletter);

        $this->toast('Agendamento cancelado. A campanha já não sai.');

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

        $request->validate([
            'type' => ['sometimes', 'nullable', 'string', Rule::in(CampaignType::ALL)],
            'segment' => ['sometimes', 'nullable', 'array'],
        ]);

        $type = $request->query('type');
        $type = is_string($type) ? $type : $newsletter->campaignType();
        $segment = $request->has('segment')
            ? $request->query('segment')
            : ($newsletter->campaignType() === $type ? $newsletter->segment : null);

        // Uma copia so em memoria (com o estado e a hora): nada se grava.
        $probe = $newsletter->replicate()->forceFill([
            'type' => $type,
            'segment' => CampaignSegment::clean($type, is_array($segment) ? $segment : null),
        ]);

        return response()->json($this->estimate($audience, $probe));
    }

    /**
     * Os produtos e as imagens que as seccoes ja escolheram, para o editor os
     * mostrar sem os ir buscar.
     *
     * @param  array<mixed>  $sections
     * @return array{knownProducts: array<int|string, array<string, mixed>>, knownMedia: array<int|string, array<string, mixed>>}
     */
    private function known(array $sections): array
    {
        $sections = collect($sections)->filter(fn (mixed $section): bool => is_array($section));
        $productIds = $sections
            ->where('type', 'products')
            ->flatMap(fn (array $section): array => (array) ($section['product_ids'] ?? []))
            ->all();
        $mediaIds = $sections->where('type', 'image')->pluck('media_id')->filter()->all();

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

        return [...$estimate, 'sentence' => $audience->sentence($estimate, $at)];
    }

    /**
     * Os tipos (com os segmentos e os blocos de cada um) e as categorias que
     * o segmento `category` pode escolher (as arquivadas nao).
     *
     * @return array{types: list<array{value: string, label: string, segments: list<string>, blocks: list<string>}>, categories: array<int, array{id: int, name: string}>}
     */
    private function campaignOptions(): array
    {
        return [
            'types' => array_map(fn (string $type): array => [
                'value' => $type,
                'label' => CampaignType::label($type),
                'segments' => CampaignType::segments($type),
                'blocks' => CampaignType::blocks($type),
            ], CampaignType::ALL),
            'categories' => Category::query()
                ->whereIn('status', ['visible', 'hidden'])
                ->orderBy('sort_order')
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Category $category): array => ['id' => $category->id, 'name' => (string) $category->name])
                ->all(),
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
                'confirm_recent' => 'A caixa promete 1 email por mês; a última saiu há '.($days === 1 ? '1 dia' : "{$days} dias").'.',
            ]);
        }
    }

    /** Uma data guardada (no fuso da aplicacao), em hora de Lisboa. */
    private function lisbon(?CarbonInterface $at): ?string
    {
        return $at?->toImmutable()->setTimezone((string) config('email.timezone'))->format('Y-m-d H:i');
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
