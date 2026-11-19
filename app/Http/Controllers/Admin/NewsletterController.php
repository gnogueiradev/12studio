<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Newsletter\SaveNewsletterRequest;
use App\Mail\NewsletterMail;
use App\Models\Media;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\Product;
use App\Newsletter\NewsletterRenderer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A newsletter mensal: escrever, pre-visualizar e enviar um teste para o
 * proprio admin. O envio a serio e do NewsletterSender.
 */
class NewsletterController extends Controller
{
    public function index(): Response
    {
        $newsletters = Newsletter::query()
            ->latest('id')
            ->get()
            ->map(fn (Newsletter $newsletter): array => [
                'id' => $newsletter->id,
                'subject' => $newsletter->subject,
                'status' => $newsletter->status,
                'recipientsCount' => $newsletter->recipients_count,
                'sentCount' => $newsletter->sent_count,
                'failedCount' => $newsletter->failed_count,
                'unknownCount' => $newsletter->unknown_count,
                'createdAt' => $newsletter->created_at?->format('Y-m-d H:i'),
                'finishedAt' => $newsletter->finished_at?->format('Y-m-d H:i'),
            ])
            ->all();

        $lastSent = Newsletter::query()
            ->whereNotNull('finished_at')
            ->latest('finished_at')
            ->first();

        return Inertia::render('admin/newsletter/index', [
            'newsletters' => $newsletters,
            'confirmedCount' => NewsletterSubscription::query()
                ->where('status', NewsletterSubscription::STATUS_CONFIRMED)
                ->count(),
            'lastSentAt' => $lastSent?->finished_at?->format('Y-m-d H:i'),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('admin/newsletter/create');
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
        $productIds = collect($newsletter->sections)
            ->where('type', 'products')
            ->flatMap(fn (array $section): array => (array) ($section['product_ids'] ?? []))
            ->all();
        $mediaIds = collect($newsletter->sections)->where('type', 'image')->pluck('media_id')->filter()->all();

        return Inertia::render('admin/newsletter/edit', [
            'newsletter' => [
                'id' => $newsletter->id,
                'subject' => $newsletter->subject,
                'preheader' => $newsletter->preheader,
                'sections' => $newsletter->sections,
                'status' => $newsletter->status,
                'editable' => $newsletter->isEditable(),
            ],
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
        ]);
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

        return response($renderer->render($newsletter)['html'], 200, [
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
}
