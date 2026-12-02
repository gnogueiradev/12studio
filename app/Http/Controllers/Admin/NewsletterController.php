<?php

namespace App\Http\Controllers\Admin;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Newsletter\SaveNewsletterRequest;
use App\Mail\NewsletterMail;
use App\Models\EmailTemplate;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\NewsletterSender;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A newsletter mensal: escrever, pre-visualizar, enviar um teste para o
 * proprio admin e carregar em "Enviar". Os emails a serio saem pelo
 * NewsletterSender, a cada minuto.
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
                    'status' => $newsletter->status,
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

    public function edit(Newsletter $newsletter): Response
    {
        return Inertia::render('admin/newsletter/edit', [
            'newsletter' => [
                'id' => $newsletter->id,
                'subject' => $newsletter->subject,
                'preheader' => $newsletter->preheader,
                'sections' => $newsletter->sections,
                'status' => $newsletter->status,
                'editable' => $newsletter->isEditable(),
                'startedAt' => $newsletter->started_at?->format('Y-m-d H:i'),
                'finishedAt' => $newsletter->finished_at?->format('Y-m-d H:i'),
            ],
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

    public function update(SaveNewsletterRequest $request, Newsletter $newsletter): RedirectResponse
    {
        $newsletter->update($request->attributesForModel());

        $this->toast('Rascunho guardado.');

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
     * destinatarios nem em inscricoes. O link de saida do teste e o da loja:
     * o admin nao tem inscricao.
     */
    public function test(Request $request, Newsletter $newsletter, NewsletterRenderer $renderer): RedirectResponse
    {
        $admin = $request->user();
        abort_unless($admin?->isAdmin() === true, 403);

        $rendered = $renderer->render($newsletter);

        Mail::to($admin->email)->send(new NewsletterMail(
            '[Teste] '.$newsletter->subject,
            (string) $newsletter->preheader,
            $rendered['html'],
            $rendered['text'],
            rtrim((string) config('app.url'), '/').'/',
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

        // So a newsletter promete 1 email por mes.
        $days = $sender->monthlyWarning($newsletter);

        if ($days !== null && ! $request->boolean('confirm_recent')) {
            throw ValidationException::withMessages([
                'confirm_recent' => 'A caixa promete 1 email por mês; a última saiu há '.($days === 1 ? '1 dia' : "{$days} dias").'.',
            ]);
        }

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
