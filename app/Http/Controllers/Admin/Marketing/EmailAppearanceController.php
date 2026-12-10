<?php

namespace App\Http\Controllers\Admin\Marketing;

use App\Email\Appearance\AppearancePreview;
use App\Email\Appearance\AppearanceProposals;
use App\Http\Controllers\Controller;
use App\Services\EmailAppearance;
use App\Services\StaleEmailAppearanceException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * O aspeto dos emails no backoffice (Templates → Aspeto dos emails): as cores,
 * a letra, os cantos, o topo e a linha extra do rodape de todos os emails, com
 * a pre-visualizacao ao lado antes de gravar. So admins.
 *
 * A pre-visualizacao (`preview`) e um email em HTML com o aspeto por gravar:
 * o de exemplo ou um template com os dados de exemplo. O `proposal` e o
 * `preview_url` do email_appearance_save (MCP), enquanto a confirmacao valer.
 *
 * Gravar leva a versao lida: outra aba (ou o MCP) gravou entretanto, e um erro
 * de validacao e nada muda.
 */
class EmailAppearanceController extends Controller
{
    /** A pagina de uma proposta que ja expirou, foi usada ou nunca existiu. */
    public const PROPOSAL_GONE = 'Esta proposta já não está disponível. Pede ao Claude uma nova pré-visualização.';

    public function __construct(
        private readonly EmailAppearance $appearance,
        private readonly AppearancePreview $previews,
    ) {}

    public function edit(Request $request): Response
    {
        $this->authorizeAdmin($request);

        $change = $this->appearance->lastChange();

        return Inertia::render('admin/templates/aspeto', [
            'appearance' => $this->appearance->values(),
            'defaults' => EmailAppearance::defaults(),
            'options' => EmailAppearance::options(),
            'version' => $this->appearance->version(),
            'custom' => $this->appearance->isCustom(),
            'changedAt' => $change['at'],
            'changedBy' => $change['by'],
            'emails' => AppearancePreview::choices(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $version = $request->validate(['version' => ['required', 'integer', 'min:0']])['version'];
        $clean = $this->appearance->validate($this->fields($request));

        try {
            $this->appearance->save($clean, (int) $version, $request->user());
        } catch (StaleEmailAppearanceException $e) {
            throw ValidationException::withMessages(['version' => $e->getMessage()]);
        }

        $this->toast('Aspeto dos emails gravado. Vale a partir do próximo email.');

        return to_route('admin.marketing.templates.appearance.edit');
    }

    /**
     * Um email em HTML com o aspeto do formulario, por gravar, para o iframe
     * do editor. Sem a verificacao de contraste: e ao experimentar que se ve
     * que nao se le (gravar confere-o).
     */
    public function preview(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $email = $request->validate(['email' => ['nullable', 'string', 'max:100']])['email'] ?? AppearancePreview::SAMPLE;
        abort_unless(AppearancePreview::isChoice($email), 422, 'Email desconhecido.');

        $clean = $this->appearance->validate($this->fields($request), checkContrast: false);

        return response()->json($this->previews->render($clean, $email))
            ->header('Cache-Control', 'no-store, private');
    }

    /**
     * A proposta do email_appearance_save (MCP), por gravar: o email de
     * exemplo com o aspeto proposto, num iframe `sandbox`, com a faixa que diz
     * o que e (a mesma pagina das propostas dos templates). Sem proposta, um
     * 404 com o aviso.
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
        $proposal = AppearanceProposals::get($token);

        if ($proposal === null) {
            return response()->view('admin.templates.proposal-gone', ['message' => self::PROPOSAL_GONE], 404, $headers);
        }

        $preview = $this->previews->render($proposal);

        return response()->view('admin.templates.proposal', [
            'name' => 'Aspeto dos emails',
            'language' => 'Email de exemplo',
            'subject' => $preview['subject'],
            'html' => $preview['html'],
        ], 200, $headers);
    }

    /**
     * Os campos do aspeto que vieram no pedido (e so esses: o resto, como a
     * versao ou o email da pre-visualizacao, nao e do aspeto).
     *
     * @return array<string, mixed>
     */
    private function fields(Request $request): array
    {
        return Arr::only($request->all(), array_keys(EmailAppearance::defaults()));
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin() === true, 403);
    }
}
