<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplateDefinition;
use App\Email\Templates\TemplatePreview;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveEmailTemplateRequest;
use App\Http\Requests\AdminActionRequest;
use App\Mail\AbandonedCartMail;
use App\Mail\AbandonedPaymentMail;
use App\Mail\BackInStockMail;
use App\Mail\CareTipsMail;
use App\Mail\MultibancoExpiringMail;
use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Mail\OrderCancelledMail;
use App\Mail\OrderConfirmationMail;
use App\Mail\OrderInProductionMail;
use App\Mail\OrderPaymentReceivedMail;
use App\Mail\OrderRefundedMail;
use App\Mail\OrderShippedMail;
use App\Mail\RepeatOfferMail;
use App\Mail\RepeatOfferReminderMail;
use App\Mail\ReviewRequestMail;
use App\Mail\WelcomePromoCodeMail;
use App\Mail\WinBackMail;
use App\Marketing\ContactKey;
use App\Marketing\ContactRow;
use App\Marketing\Contacts;
use App\Models\EmailTemplate;
use App\Models\EmailTemplateRevision;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Os templates dos emails no backoffice: a lista, o editor (com as revisoes,
 * "Repor o original" e "Restaurar"), a pre-visualizacao, o "ver como" um
 * contacto e o envio de teste.
 *
 * A pre-visualizacao e o teste usam o que esta gravado, com os links de sair,
 * confirmar e gerir trocados pelo endereco da loja (`TemplatePreview`). O
 * contacto do "ver como" chega pela `ContactKey`, nunca pelo email.
 */
class EmailTemplateController extends Controller
{
    /** Quantos contactos devolve a pesquisa do "ver como". */
    public const CONTACTS_LIMIT = 10;

    public function __construct(
        private readonly EmailTemplates $templates,
        private readonly TemplatePreview $previews,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorizeAdmin($request);

        $saved = EmailTemplate::query()
            ->where('type', EmailTemplate::TYPE_LAYERED)
            ->with('updatedBy:id,name')
            ->get()
            ->keyBy('key');

        $templates = [];

        foreach (TemplateCatalog::all() as $definition) {
            $template = $saved->get($definition->key);
            // Gravado e depois reposto (sem campos gravados) e o original.
            $changed = $template !== null
                && array_intersect_key($template->content ?? [], array_flip($definition->fieldNames())) !== [];

            $templates[] = [
                'key' => $definition->key,
                'label' => $definition->label,
                'family' => $definition->family,
                'changedAt' => $changed ? $template->updated_at?->format('Y-m-d H:i') : null,
                'changedBy' => $changed ? $template->updatedBy?->name : null,
                'changed' => $changed,
            ];
        }

        return Inertia::render('admin/templates/index', [
            'templates' => $templates,
            'models' => EmailTemplate::query()
                ->where('type', EmailTemplate::TYPE_BLOCKS)
                ->with('updatedBy:id,name')
                ->orderBy('name')
                ->orderBy('id')
                ->get()
                ->map(fn (EmailTemplate $model): array => [
                    'id' => $model->id,
                    'name' => (string) $model->name,
                    'subject' => $model->subject,
                    'updatedAt' => $model->updated_at?->format('Y-m-d H:i'),
                    'updatedBy' => $model->updatedBy?->name,
                ])
                ->all(),
        ]);
    }

    /**
     * A pesquisa do "ver como": ate 10 contactos, cada um com a sua chave. O
     * rotulo leva o email e o nome (e o backoffice); o URL so a chave.
     */
    public function contacts(Request $request, Contacts $contacts): JsonResponse
    {
        $this->authorizeAdmin($request);

        $q = $request->query('q');
        $q = is_string($q) ? trim($q) : '';

        if ($q === '') {
            return response()->json([]);
        }

        $rows = $contacts->list($q, 1, self::CONTACTS_LIMIT)->getCollection();

        return response()->json($rows->map(fn (ContactRow $row): array => [
            'key' => ContactKey::encode($row->email),
            'label' => $row->name === null ? $row->email : "{$row->email} — {$row->name}",
        ])->values()->all());
    }

    public function edit(Request $request, string $key): Response
    {
        $this->authorizeAdmin($request);
        $definition = $this->definition($key);
        $state = $this->templates->state($key);
        $template = EmailTemplate::query()->where('key', $key)->first();

        return Inertia::render('admin/templates/edit', [
            'template' => [
                'key' => $definition->key,
                'label' => $definition->label,
                'family' => $definition->family,
                'fields' => $definition->fields,
                'variables' => array_map(
                    fn (string $name, array $variable): array => [
                        'name' => $name,
                        'label' => $variable['label'],
                        'example' => $variable['example'],
                    ],
                    array_keys($definition->variables),
                    array_values($definition->variables),
                ),
            ],
            'values' => $state['fields'],
            'saved' => $state['saved'],
            'version' => $state['version'],
            'revisions' => $template === null ? [] : $template->revisions()
                ->with('user:id,name')
                ->get()
                ->map(fn (EmailTemplateRevision $revision): array => [
                    'id' => $revision->id,
                    'version' => $revision->version,
                    'createdAt' => $revision->created_at?->format('Y-m-d H:i'),
                    // Null quando a conta saiu, ou quando foi o MCP sem conta.
                    'author' => $revision->user?->name,
                ])
                ->all(),
            'variants' => array_map(
                fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
                array_keys(TemplatePreview::variants($key)),
                array_values(TemplatePreview::variants($key)),
            ),
        ]);
    }

    public function update(SaveEmailTemplateRequest $request, string $key): RedirectResponse
    {
        $this->definition($key);

        $this->guardStale(fn () => $this->templates->saveLayered(
            $key,
            $request->fields($key),
            $request->expectedVersion(),
            $request->user(),
        ));

        $this->toast('Template gravado.');

        return back();
    }

    /** "Repor o original": os campos voltam ao texto do catalogo. */
    public function reset(SaveEmailTemplateRequest $request, string $key): RedirectResponse
    {
        $this->definition($key);

        $this->guardStale(fn () => $this->templates->reset($key, $request->expectedVersion(), $request->user()));

        $this->toast('Template reposto no original.');

        return back();
    }

    public function restore(SaveEmailTemplateRequest $request, string $key, int $revision): RedirectResponse
    {
        $this->definition($key);

        $template = EmailTemplate::query()->where('key', $key)->firstOrFail();
        // Uma revisao de outro template chega ao `restore`, que a recusa. Uma
        // que ja saiu das 20 (ou nunca existiu) e um erro no editor, nao um 404.
        $chosen = EmailTemplateRevision::query()->find($revision)
            ?? throw ValidationException::withMessages(['revision' => 'Esta versão já não existe.']);

        $this->guardStale(fn () => $this->templates->restore($template, $chosen, $request->expectedVersion(), $request->user()));

        $this->toast('Versão restaurada.');

        return back();
    }

    /**
     * O email como sai, com o que esta gravado: o HTML para o iframe ou, com
     * `?formato=texto`, a parte de texto. `?variante=multibanco` so no
     * `order_confirmation`; `?contacto=<chave>` e o "ver como".
     *
     * O cabecalho `X-Template-Sample` diz se usou os dados de exemplo; o
     * `X-Template-Subject`, o assunto (codificado como num URL).
     */
    public function preview(Request $request, string $key): HttpResponse
    {
        $this->authorizeAdmin($request);
        ['mail' => $mail, 'sample' => $sample] = $this->build($request, $key);

        $text = $request->query('formato') === 'texto';
        $body = $text ? $mail->textPart() : $mail->render();

        return response($body, 200, [
            'Content-Type' => $text ? 'text/plain; charset=UTF-8' : 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
            'X-Template-Sample' => $sample ? '1' : '0',
            'X-Template-Subject' => rawurlencode((string) $mail->subject),
        ]);
    }

    /**
     * Um teste, so para quem tem sessao e na hora (`sendNow`: o Mailable e de
     * fila, e um exemplo por gravar nao vai para a fila). A equipa nao fica
     * registada na caixa de saida.
     */
    public function test(AdminActionRequest $request, string $key): RedirectResponse
    {
        $admin = $request->user();
        abort_if($admin === null, 403);

        ['mail' => $mail] = $this->build($request, $key);
        $mail->subjectPrefix = '[Teste] ';

        Mail::to($admin->email)->sendNow($mail);

        $this->toast("Teste enviado para {$admin->email}.");

        return back();
    }

    /**
     * @return array{mail: AbandonedCartMail|AbandonedPaymentMail|BackInStockMail|CareTipsMail|ReviewRequestMail|MultibancoExpiringMail|OrderConfirmationMail|OrderPaymentReceivedMail|OrderShippedMail|OrderInProductionMail|OrderCancelledMail|OrderRefundedMail|RepeatOfferMail|RepeatOfferReminderMail|WelcomePromoCodeMail|NewsletterConfirmationMail|NewsletterInviteMail|WinBackMail, sample: bool}
     */
    private function build(Request $request, string $key): array
    {
        $this->definition($key);

        $variant = $request->input('variante');
        $variant = is_string($variant) && $variant !== '' ? $variant : TemplatePreview::VARIANT_DEFAULT;
        abort_unless(array_key_exists($variant, TemplatePreview::variants($key)), 404);

        $contact = $request->input('contacto');
        $email = is_string($contact) && $contact !== '' ? ContactKey::decode($contact) : null;

        return $this->previews->build($key, $email, $variant);
    }

    /** Uma chave fora do catalogo e um 404. */
    private function definition(string $key): TemplateDefinition
    {
        return TemplateCatalog::all()[$key] ?? abort(404);
    }

    /**
     * Outra aba (ou o MCP) gravou entretanto: o erro de validacao, e nada muda.
     *
     * @param  Closure(): mixed  $write
     */
    private function guardStale(Closure $write): void
    {
        try {
            $write();
        } catch (StaleTemplateException $e) {
            throw ValidationException::withMessages(['version' => $e->getMessage()]);
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin() === true, 403);
    }
}
