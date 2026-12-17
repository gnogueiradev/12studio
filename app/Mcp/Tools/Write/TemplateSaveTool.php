<?php

namespace App\Mcp\Tools\Write;

use App\Email\Locale\MailLocale;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplateLayouts;
use App\Email\Templates\TemplatePreview;
use App\Email\Templates\TemplateProposals;
use App\Mcp\CurrentToken;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\WriteTool;
use App\Models\User;
use App\Support\LisbonTime;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Grava em dois passos, para um modelo enganado (texto injetado num pedido)
 * nao mudar numa so chamada o que os clientes recebem:
 *
 *   1. sem `confirmacao`: valida, mostra o assunto e o texto com o que se
 *      propoe (dados de exemplo) e nao grava nada; devolve uma confirmacao
 *      de uso unico, valida 10 minutos, e o `preview_url`: a pagina do
 *      backoffice com o email proposto em HTML (`TemplateProposals`, presa
 *      a mesma confirmacao);
 *   2. com `confirmacao`: so grava se for exatamente o mesmo pedido (template,
 *      lingua, campos limpos, layout limpo, versao, conta e token) da
 *      pre-visualizacao. A proposta sai da cache com a confirmacao.
 *
 * Cada lingua tem o seu texto e a sua versao (`locale`, pt por omissao): uma
 * confirmacao pedida para uma lingua nunca grava noutra.
 *
 * O `layout` (so nas automacoes, `TemplateLayouts`): sem ele, o gravado fica
 * como esta; null tira-o (volta o email de hoje); uma lista substitui-o. As
 * respostas dizem-no em `layout_change`, e o primeiro passo avisa quando sai.
 */
#[Name('template_save')]
#[Title('Gravar um template de email')]
#[Description('Muda o texto e, nas automações, o layout dos emails que os clientes recebem, a partir do próximo envio. Funciona em dois passos. 1) Sem "confirmacao": valida como o backoffice (limites, variáveis do template, **negrito**, blocos e secções do layout), devolve a pré-visualização (assunto e texto simples, com dados de exemplo) do que se propõe, um "preview_url" e uma "confirmacao" — e NÃO grava nada. O "preview_url" é uma página do backoffice (só para admins com sessão iniciada) com o email proposto em HTML; dá esse link ao dono e mostra-lhe a pré-visualização. 2) Só depois de o dono ver o "preview_url" e dizer claramente que sim, repete a chamada com os mesmos key, fields, layout e version e com essa "confirmacao": aí grava. A confirmação (e o link) vale uma vez, durante 10 minutos, e só para esse pedido exato; se algo mudar, pede de novo a pré-visualização. "fields" tem só os campos a mudar (nomes de template_get); os outros ficam como estavam. "layout" (só nos templates em que template_get diz "layout_supported": true) muda a estrutura do email: a lista das secções, pela ordem, até 30. Cada entrada é um bloco dinâmico do template, só {"type":"<bloco>"} (os "blocks" de template_get; a loja preenche-o ao enviar; cada um no máximo uma vez, e os obrigatórios têm de estar), ou uma secção dos tipos em "sections" de template_get, com a forma de "section_shapes"; nos textos valem as variáveis do template ({{nome}}). Exemplo para abandoned_cart, com uma imagem de topo e um cupão: [{"type":"image","media_id":12,"alt":"Peças impressas em 3D"},{"type":"title"},{"type":"intro"},{"type":"cart_items"},{"type":"coupon","code":"VOLTA10","text":"10% de desconto para acabares a compra"},{"type":"recover_button"},{"type":"outro"}]. Parte do "default_layout" de template_get (o email de hoje). Sem "layout", o layout gravado fica como está; "layout": null tira o layout próprio e o email volta a sair como hoje. Manda "fields", "layout" ou os dois (gravam-se na mesma versão). "version" é a que template_get devolveu (0 se nada estava gravado): se entretanto alguém gravou, recusa e nada muda. "locale" (pt por omissão) escolhe a língua: cada língua tem o seu texto, o seu layout e a sua versão, e a confirmação só vale para essa língua. Devolve a versão nova.')]
#[IsDestructive(false)]
class TemplateSaveTool extends WriteTool
{
    /** Quanto tempo vale a confirmacao da pre-visualizacao. */
    public const CONFIRMATION_MINUTES = ConfirmationTokens::MINUTES;

    /** A chave na cache continua a de antes do `ConfirmationTokens`: `mcp:template-save:...`. */
    private const CONFIRMATION_PURPOSE = 'template-save';

    /** O `layout_change` quando o layout fica como esta. */
    public const LAYOUT_KEPT = 'mantido';

    /** O `layout_change` quando o pedido tira o layout (`layout: null`). */
    public const LAYOUT_REMOVED = 'removido — o email volta ao de origem';

    public const EXPIRED_MESSAGE = 'A confirmação já não vale (expirou, foi usada ou o texto mudou). Pede de novo a pré-visualização.';

    public function __construct(
        private EmailTemplates $templates,
        private TemplatePreview $previews,
        private ConfirmationTokens $confirmations,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->description('A chave do template (de templates_list).'),
            'fields' => $schema->object()->description('Os campos a gravar, nome => texto. Um campo de texto pode ficar vazio; o assunto não. Opcional se vier "layout".'),
            'layout' => $schema->array()->items($schema->object())->nullable()->description('Só nas automações: a lista das secções do email, pela ordem (blocos {"type":"<bloco>"} e secções; ver a descrição da ferramenta e template_get). Não mandes "layout" se não quiseres mexer no layout; null remove-o (o email volta a sair como hoje).'),
            'version' => $schema->integer()->min(0)->required()->description('A versão lida em template_get (da mesma língua).'),
            'locale' => $schema->string()->description('A língua do texto (pt por omissão; as que a loja tem ligadas, ex. en).'),
            'confirmacao' => $schema->string()->description('Só no segundo passo: a "confirmacao" da primeira resposta, depois de o dono ver a pré-visualização e dizer que sim.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        // `layout` ausente (fica o gravado) e `layout: null` (tira-o) sao
        // pedidos diferentes: ve-se nos argumentos tal como vieram.
        $arguments = $request->all();
        $replaceLayout = array_key_exists('layout', $arguments);

        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(TemplateCatalog::all()))],
            'fields' => ['sometimes', 'array'],
            'version' => ['required', 'integer', 'min:0'],
            'confirmacao' => ['nullable', 'string', 'max:100'],
            'locale' => ['nullable', 'string', Rule::in(MailLocale::offered())],
        ], [
            'key.in' => 'Template desconhecido. Usa templates_list para ver as chaves.',
            'locale.in' => 'Língua desconhecida ou desligada na loja. As disponíveis: '.implode(', ', MailLocale::offered()).'.',
        ]);

        $locale = $data['locale'] ?? (string) config('locales.default');
        $definition = TemplateCatalog::get($data['key']);

        if (! array_key_exists('fields', $data) && ! $replaceLayout) {
            return Response::error('Não há nada para gravar: manda "fields", "layout" ou os dois.');
        }

        /** @var array<string, mixed> $fields */
        $fields = $data['fields'] ?? [];
        $version = (int) $data['version'];
        $unknown = array_diff(array_keys($fields), $definition->fieldNames());

        if ($unknown !== []) {
            return Response::error('Campos que este template não tem: '.implode(', ', $unknown).'. Os campos são: '.implode(', ', $definition->fieldNames()).'.');
        }

        if ($fields === [] && ! $replaceLayout) {
            return Response::error('Não há nada para gravar.');
        }

        try {
            $clean = $this->templates->cleanLayered($definition->key, $fields);
        } catch (ValidationException $e) {
            return Response::error('Dados inválidos: '.collect($e->errors())->flatten()->implode(' '));
        }

        $layout = null;

        try {
            // Null num template sem layout tambem e recusado (a mensagem do `clean`).
            if ($replaceLayout && ($arguments['layout'] !== null || ! TemplateLayouts::supports($definition->key))) {
                $layout = TemplateLayouts::clean($definition->key, $arguments['layout']);
            }
        } catch (ValidationException $e) {
            return Response::error('Layout inválido: '.collect($e->errors())
                ->map(fn (array $messages, string $field): string => ($field === 'layout' ? '' : "{$field}: ").implode(' ', $messages))
                ->implode(' '));
        }

        $before = $this->templates->state($definition->key, $locale);

        if ($before['version'] !== $version) {
            return Response::error(StaleTemplateException::MESSAGE);
        }

        $fingerprint = $this->fingerprint($definition->key, $locale, $clean, $layout, $replaceLayout, $version, $user);
        $confirmation = $data['confirmacao'] ?? null;

        if (! is_string($confirmation) || $confirmation === '') {
            return $this->ask($definition->key, $locale, $clean, $layout, $replaceLayout, $before['layout'], $fingerprint);
        }

        // Uso unico: sai da cache mesmo quando nao bate certo, e a proposta
        // (o `preview_url`) vai com ela.
        $valid = $this->confirmations->consume(self::CONFIRMATION_PURPOSE, $confirmation, $fingerprint);
        TemplateProposals::forget($confirmation);

        if (! $valid) {
            return Response::error(self::EXPIRED_MESSAGE);
        }

        try {
            $saved = $this->templates->saveLayered($definition->key, $clean, $version, $user, $locale, $layout, $replaceLayout);
        } catch (StaleTemplateException $e) {
            return Response::error($e->getMessage());
        }

        $after = $this->templates->state($definition->key, $locale);

        $this->changes = [
            'key' => $definition->key,
            'locale' => $locale,
            'before' => array_intersect_key($before['fields'], $clean) + ($replaceLayout ? ['layout' => $before['layout']] : []),
            'after' => array_intersect_key($after['fields'], $clean) + ($replaceLayout ? ['layout' => $after['layout']] : []),
        ];

        return Response::structured([
            'message' => 'Template gravado. Vale a partir do próximo email.',
            'key' => $definition->key,
            'locale' => $locale,
            'version' => $saved->version,
            'layout_change' => self::layoutChange($layout, $replaceLayout, $before['layout']),
        ]);
    }

    /**
     * O primeiro passo: a pre-visualizacao do texto (e do layout) proposto,
     * sem gravar, e a proposta guardada para o `preview_url`.
     *
     * @param  array<string, string>  $clean
     * @param  list<array<string, mixed>>|null  $layout
     * @param  list<array<string, mixed>>|null  $saved  o layout gravado agora
     */
    private function ask(string $key, string $locale, array $clean, ?array $layout, bool $replaceLayout, ?array $saved, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();
        $token = $this->confirmations->issue(self::CONFIRMATION_PURPOSE, $fingerprint);

        TemplateProposals::put($token, [
            'key' => $key,
            'locale' => $locale,
            'fields' => $clean,
            'layout' => $layout,
            'replace_layout' => $replaceLayout,
        ]);

        $previews = [];

        foreach (array_keys(TemplatePreview::variants($key)) as $variant) {
            // Sempre os dados de exemplo, nunca uma pessoa real. Tirar o
            // layout (null) mostra o email de hoje, mesmo com um gravado.
            ['mail' => $mail] = $this->previews->build($key, null, $variant, $clean, $locale, $layout, $replaceLayout && $layout === null);
            $previews[$variant] = [
                'subject' => (string) $mail->envelope()->subject,
                'text' => $mail->textPart(),
            ];
        }

        $preview = $previews[TemplatePreview::VARIANT_DEFAULT];
        unset($previews[TemplatePreview::VARIANT_DEFAULT]);
        $change = self::layoutChange($layout, $replaceLayout, $saved);
        $message = 'Nada foi gravado. Mostra esta pré-visualização ao dono, com o "preview_url" (o email em HTML, no backoffice), e só repete a chamada, com os mesmos key, fields, layout e version e com esta "confirmacao", se ele disser claramente que sim.';

        if ($change === self::LAYOUT_REMOVED) {
            // Um `layout: null` a mais tira o layout sem ninguem dar por isso: diz-se.
            $message .= ' Atenção: este pedido tira o layout próprio deste email, que volta ao de origem. Diz isto ao dono antes de ele confirmar.';
        }

        return Response::structured([
            'message' => $message,
            'key' => $key,
            'locale' => $locale,
            'layout_change' => $change,
            'preview' => $preview,
            ...($previews === [] ? [] : ['outras_variantes' => $previews]),
            'preview_url' => route('admin.marketing.templates.proposal', $token),
            'confirmacao' => $token,
            'expira_em' => LisbonTime::format($expires),
        ]);
    }

    /**
     * O que o pedido faz ao layout, dito as claras: fica como esta (sem
     * `layout`, ou null sem nada gravado), e substituido, ou sai.
     *
     * @param  list<array<string, mixed>>|null  $layout
     * @param  list<array<string, mixed>>|null  $saved
     */
    private static function layoutChange(?array $layout, bool $replaceLayout, ?array $saved): string
    {
        if (! $replaceLayout || ($layout === null && $saved === null)) {
            return self::LAYOUT_KEPT;
        }

        if ($layout === null) {
            return self::LAYOUT_REMOVED;
        }

        return 'substituído ('.count($layout).' '.(count($layout) === 1 ? 'secção' : 'secções').')';
    }

    /**
     * O que a confirmacao autoriza: o template, a lingua, os campos limpos (com os que
     * vieram, mesmo vazios), o layout limpo e se e para o mudar (null tira-o,
     * sem ele fica o gravado), a versao, a conta e o token.
     *
     * @param  array<string, string>  $clean
     * @param  list<array<string, mixed>>|null  $layout
     */
    private function fingerprint(string $key, string $locale, array $clean, ?array $layout, bool $replaceLayout, int $version, User $user): string
    {
        return hash('sha256', json_encode([
            'key' => $key,
            'locale' => $locale,
            'fields' => (object) $clean,
            'layout' => $layout,
            'replace_layout' => $replaceLayout,
            'version' => $version,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }
}
