<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Campaigns\CampaignLanguage;
use App\Email\Locale\LocalizedEmails;
use App\Email\Locale\MailLocale;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplateDefinition;
use App\Email\Templates\TemplatePreview;
use App\Email\Templates\TemplateProposals;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveEmailTemplateRequest;
use App\Http\Requests\AdminActionRequest;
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
 * A pagina da proposta (`proposal`) e o `preview_url` do template_save (MCP):
 * o email com o que o MCP propoe, por gravar, enquanto a confirmacao valer.
 *
 * A pre-visualizacao e o teste usam o que esta gravado, com os links de sair,
 * confirmar e gerir trocados pelo endereco da loja (`TemplatePreview`). O
 * contacto do "ver como" chega pela `ContactKey`, nunca pelo email.
 *
 * @phpstan-import-type PreviewResult from TemplatePreview
 */
class EmailTemplateController extends Controller
{
    /** Quantos contactos devolve a pesquisa do "ver como". */
    public const CONTACTS_LIMIT = 10;

    /** A pagina de uma proposta que ja expirou, foi usada ou nunca existiu. */
    public const PROPOSAL_GONE = 'Esta proposta já não está disponível. Pede ao Claude uma nova pré-visualização.';

    public function __construct(
        private readonly EmailTemplates $templates,
        private readonly TemplatePreview $previews,
    ) {}

    public function index(Request $request, LocalizedEmails $localized): Response
    {
        $this->authorizeAdmin($request);

        // Uma linha por `(key, locale)`: cada lingua tem o seu texto gravado.
        $saved = EmailTemplate::query()
            ->where('type', EmailTemplate::TYPE_LAYERED)
            ->with('updatedBy:id,name')
            ->orderBy('id')
            ->get()
            ->groupBy('key');
        $order = array_keys((array) config('locales.available'));

        $templates = [];

        foreach (TemplateCatalog::all() as $definition) {
            $names = array_flip($definition->fieldNames());
            $rows = $saved->get($definition->key, collect());
            // So as linguas com campos ou layout gravados (gravado e depois
            // reposto e o original).
            $changed = $rows
                ->filter(fn (EmailTemplate $row): bool => array_intersect_key($row->content ?? [], $names) !== [] || self::hasLayout($row))
                ->sortBy(fn (EmailTemplate $row): int => (int) array_search($row->locale, $order, true))
                ->values();
            $latest = $changed->sortByDesc(fn (EmailTemplate $row): int => (int) $row->updated_at?->getTimestamp())->first();

            $templates[] = [
                'key' => $definition->key,
                'label' => $definition->label,
                'family' => $definition->family,
                'changedAt' => $latest?->updated_at?->format('Y-m-d H:i'),
                'changedBy' => $latest?->updatedBy?->name,
                'changed' => $latest !== null,
                // Que linguas tem texto ou layout gravado (os codigos, como no editor).
                'languages' => $changed->pluck('locale')->all(),
                // Um layout proprio em alguma lingua.
                'hasLayout' => $rows->contains(fn (EmailTemplate $row): bool => self::hasLayout($row)),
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
            // O interruptor dos emails na lingua do cliente: so o dono o muda.
            'localized' => $localized->enabled(),
            'canToggle' => $request->user()?->isOwner() === true,
        ]);
    }

    private static function hasLayout(EmailTemplate $row): bool
    {
        return is_array($row->content['layout'] ?? null);
    }

    /**
     * Liga ou desliga os emails na lingua do cliente (so o dono, com a
     * password confirmada ha pouco: ver a rota). Desligado, tudo sai em
     * portugues; mexer nele nao apaga nada.
     */
    public function languages(AdminActionRequest $request, LocalizedEmails $localized): RedirectResponse
    {
        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];

        if ($enabled) {
            $localized->enable();
            $this->toast('Emails na língua do cliente ligados.');
        } else {
            $localized->disable();
            $this->toast('Emails na língua do cliente desligados: tudo sai em português.');
        }

        return to_route('admin.marketing.templates.index');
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
        $locale = $this->locale($request);
        $state = $this->templates->state($key, $locale);
        $template = $this->templates->find($key, $locale);

        return Inertia::render('admin/templates/edit', [
            'locale' => $locale,
            'locales' => $this->localeOptions(),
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
            'hasLayout' => $state['layout'] !== null,
            'revisions' => $this->revisionRows($template),
            'variants' => array_map(
                fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
                array_keys(TemplatePreview::variants($key)),
                array_values(TemplatePreview::variants($key)),
            ),
        ]);
    }

    /**
     * As revisoes, da mais nova para a mais antiga. `layoutChanged`: o layout
     * desta versao difere do da anterior (a seguinte na lista); a mais antiga
     * compara-se com "sem layout".
     *
     * @return list<array{id: int, version: int, createdAt: string|null, author: string|null, layoutChanged: bool}>
     */
    private function revisionRows(?EmailTemplate $template): array
    {
        if ($template === null) {
            return [];
        }

        $revisions = $template->revisions()->with('user:id,name')->get()->values();
        $rows = [];

        foreach ($revisions as $position => $revision) {
            $before = $revisions->get($position + 1)?->content['layout'] ?? null;

            $rows[] = [
                'id' => $revision->id,
                'version' => $revision->version,
                'createdAt' => $revision->created_at?->format('Y-m-d H:i'),
                // Null quando a conta saiu, ou quando foi o MCP sem conta.
                'author' => $revision->user?->name,
                'layoutChanged' => ($revision->content['layout'] ?? null) !== $before,
            ];
        }

        return $rows;
    }

    public function update(SaveEmailTemplateRequest $request, string $key): RedirectResponse
    {
        $this->definition($key);
        $locale = $this->locale($request);

        $this->guardStale(fn () => $this->templates->saveLayered(
            $key,
            $request->fields($key),
            $request->expectedVersion(),
            $request->user(),
            $locale,
        ));

        $this->toast('Template gravado.');

        return back();
    }

    /** "Repor o original": os campos voltam ao texto do catalogo. */
    public function reset(SaveEmailTemplateRequest $request, string $key): RedirectResponse
    {
        $this->definition($key);
        $locale = $this->locale($request);

        $this->guardStale(fn () => $this->templates->reset($key, $request->expectedVersion(), $request->user(), $locale));

        $this->toast('Template reposto no original.');

        return back();
    }

    /** "Repor o layout original": sai o layout desta lingua e os textos ficam. */
    public function resetLayout(SaveEmailTemplateRequest $request, string $key): RedirectResponse
    {
        $this->definition($key);
        $locale = $this->locale($request);

        $this->guardStale(fn () => $this->templates->resetLayout($key, $request->expectedVersion(), $request->user(), $locale));

        $this->toast('Layout reposto.');

        return back();
    }

    public function restore(SaveEmailTemplateRequest $request, string $key, int $revision): RedirectResponse
    {
        $this->definition($key);
        $locale = $this->locale($request);

        $template = $this->templates->find($key, $locale) ?? abort(404);
        // Uma revisao de outro template chega ao `restore`, que a recusa. Uma
        // que ja saiu das 20 (ou nunca existiu) e um erro no editor, nao um 404.
        $chosen = EmailTemplateRevision::query()->find($revision)
            ?? throw ValidationException::withMessages(['revision' => 'Esta versão já não existe.']);

        try {
            $this->guardStale(fn () => $this->templates->restore($template, $chosen, $request->expectedVersion(), $request->user(), $locale));
        } catch (ValidationException $e) {
            // O layout da revisao ja nao passa nas regras (um cupao que
            // saiu, uma imagem apagada, um bloco obrigatorio em falta): uma
            // mensagem so, no sitio que o editor ja mostra. Os outros erros
            // seguem como vieram.
            $errors = $e->errors();
            $layout = array_filter(
                $errors,
                fn (string $field): bool => $field === 'layout' || str_starts_with($field, 'layout.'),
                ARRAY_FILTER_USE_KEY,
            );

            if ($layout === []) {
                throw $e;
            }

            throw ValidationException::withMessages([
                ...array_diff_key($errors, $layout),
                'revision' => 'Esta versão tem um layout que já não é válido: '.reset($layout)[0],
            ]);
        }

        $this->toast('Versão restaurada.');

        return back();
    }

    /**
     * O email como sai, com o que esta gravado: o HTML para o iframe ou, com
     * `?formato=texto`, a parte de texto. `?locale=en` e a lingua (o texto
     * gravado dessa lingua); `?variante=multibanco` so no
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
     * A proposta do template_save (MCP), por gravar: o email em HTML com os
     * campos e o layout propostos e os dados de exemplo, enquanto a
     * confirmacao valer. Sem `layout` na proposta, o layout gravado; com
     * `layout: null`, o email de hoje (sem layout). Sem proposta, um 404 com
     * o aviso (nunca outra coisa).
     *
     * O email vai dentro de um iframe `sandbox` (como no editor), com uma
     * faixa que diz o que e: nunca solto na origem do backoffice. Sem
     * referer: o link e privado.
     */
    public function proposal(Request $request, string $token): HttpResponse
    {
        $this->authorizeAdmin($request);

        $headers = [
            'Content-Type' => 'text/html; charset=UTF-8',
            'X-Robots-Tag' => 'noindex, nofollow',
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ];
        $proposal = TemplateProposals::get($token);
        $definition = $proposal === null ? null : (TemplateCatalog::all()[$proposal['key']] ?? null);

        if ($proposal === null || $definition === null) {
            return response()->view('admin.templates.proposal-gone', ['message' => self::PROPOSAL_GONE], 404, $headers);
        }

        ['mail' => $mail] = $this->previews->build(
            $proposal['key'],
            null,
            TemplatePreview::VARIANT_DEFAULT,
            $proposal['fields'],
            $proposal['locale'],
            $proposal['replace_layout'] ? $proposal['layout'] : null,
            $proposal['replace_layout'] && $proposal['layout'] === null,
        );

        // O assunto so fica no Mailable depois de o montar.
        $html = $mail->render();

        return response()->view('admin.templates.proposal', [
            'name' => $definition->label,
            'language' => CampaignLanguage::name($proposal['locale']),
            'subject' => (string) $mail->subject,
            'html' => $html,
        ], 200, [
            ...$headers,
            'X-Template-Sample' => '1',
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
     * @return PreviewResult
     */
    private function build(Request $request, string $key): array
    {
        $this->definition($key);

        $variant = $request->input('variante');
        $variant = is_string($variant) && $variant !== '' ? $variant : TemplatePreview::VARIANT_DEFAULT;
        abort_unless(array_key_exists($variant, TemplatePreview::variants($key)), 404);

        $contact = $request->input('contacto');
        $email = is_string($contact) && $contact !== '' ? ContactKey::decode($contact) : null;

        return $this->previews->build($key, $email, $variant, [], $this->locale($request));
    }

    /**
     * A lingua pedida (`locale`, na query ou no corpo): portugues sem ela.
     * Uma que o config nao conhece, ou que a loja nao tem ligada, e um 422:
     * nao ha texto para uma lingua que nenhum cliente recebe. Nos pedidos que
     * gravam ou enviam (tudo menos GET) e um erro de validacao em `locale`, que
     * o editor mostra; nos GET (editor, pre-visualizacao) e o 422.
     */
    private function locale(Request $request): string
    {
        $locale = $request->input('locale');

        if ($locale === null || $locale === '') {
            return (string) config('locales.default');
        }

        if (! is_string($locale) || ! MailLocale::isOffered($locale)) {
            if ($request->isMethod('GET')) {
                abort(422, 'Língua desconhecida ou desligada na loja.');
            }

            throw ValidationException::withMessages(['locale' => 'Essa língua não está ligada na loja.']);
        }

        return $locale;
    }

    /**
     * As linguas do seletor do editor: o portugues e as que a loja tem
     * ligadas, com o nome em portugues que o resto do backoffice usa.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function localeOptions(): array
    {
        return array_map(
            fn (string $locale): array => ['value' => $locale, 'label' => CampaignLanguage::name($locale)],
            MailLocale::offered(),
        );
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
