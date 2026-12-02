<?php

namespace App\Mcp\Tools\Write;

use App\Email\Locale\MailLocale;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\StaleTemplateException;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mcp\CurrentToken;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\WriteTool;
use App\Models\User;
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
 *      de uso unico, valida 10 minutos;
 *   2. com `confirmacao`: so grava se for exatamente o mesmo pedido (template,
 *      lingua, campos limpos, versao, conta e token) da pre-visualizacao.
 *
 * Cada lingua tem o seu texto e a sua versao (`locale`, pt por omissao): uma
 * confirmacao pedida para uma lingua nunca grava noutra.
 */
#[Name('template_save')]
#[Title('Gravar um template de email')]
#[Description('Muda o texto dos emails que os clientes recebem, a partir do próximo envio. Funciona em dois passos. 1) Sem "confirmacao": valida como o backoffice (limites, variáveis do template, **negrito**), devolve a pré-visualização (assunto e texto simples, com dados de exemplo) do texto proposto e uma "confirmacao" — e NÃO grava nada. Mostra essa pré-visualização ao dono. 2) Só se o dono disser claramente que sim, repete a chamada com os mesmos key, fields e version e com essa "confirmacao": aí grava. A confirmação vale uma vez, durante 10 minutos, e só para esse texto exato; se algo mudar, pede de novo a pré-visualização. "fields" tem só os campos a mudar (nomes de template_get); os outros ficam como estavam. "version" é a que template_get devolveu (0 se nada estava gravado): se entretanto alguém gravou, recusa e nada muda. "locale" (pt por omissão) escolhe a língua do texto: cada língua tem o seu texto e a sua versão, e a confirmação só vale para essa língua. Devolve a versão nova.')]
#[IsDestructive(false)]
class TemplateSaveTool extends WriteTool
{
    /** Quanto tempo vale a confirmacao da pre-visualizacao. */
    public const CONFIRMATION_MINUTES = ConfirmationTokens::MINUTES;

    /** A chave na cache continua a de antes do `ConfirmationTokens`: `mcp:template-save:...`. */
    private const CONFIRMATION_PURPOSE = 'template-save';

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
            'fields' => $schema->object()->required()->description('Os campos a gravar, nome => texto. Um campo de texto pode ficar vazio; o assunto não.'),
            'version' => $schema->integer()->min(0)->required()->description('A versão lida em template_get (da mesma língua).'),
            'locale' => $schema->string()->description('A língua do texto (pt por omissão; as que a loja tem ligadas, ex. en).'),
            'confirmacao' => $schema->string()->description('Só no segundo passo: a "confirmacao" da primeira resposta, depois de o dono ver a pré-visualização e dizer que sim.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys(TemplateCatalog::all()))],
            'fields' => ['present', 'array'],
            'version' => ['required', 'integer', 'min:0'],
            'confirmacao' => ['nullable', 'string', 'max:100'],
            'locale' => ['nullable', 'string', Rule::in(MailLocale::offered())],
        ], [
            'key.in' => 'Template desconhecido. Usa templates_list para ver as chaves.',
            'locale.in' => 'Língua desconhecida ou desligada na loja. As disponíveis: '.implode(', ', MailLocale::offered()).'.',
        ]);

        $locale = $data['locale'] ?? (string) config('locales.default');
        $definition = TemplateCatalog::get($data['key']);
        /** @var array<string, mixed> $fields */
        $fields = $data['fields'];
        $version = (int) $data['version'];
        $unknown = array_diff(array_keys($fields), $definition->fieldNames());

        if ($unknown !== []) {
            return Response::error('Campos que este template não tem: '.implode(', ', $unknown).'. Os campos são: '.implode(', ', $definition->fieldNames()).'.');
        }

        if ($fields === []) {
            return Response::error('Não há nada para gravar.');
        }

        try {
            $clean = $this->templates->cleanLayered($definition->key, $fields);
        } catch (ValidationException $e) {
            return Response::error('Dados inválidos: '.collect($e->errors())->flatten()->implode(' '));
        }

        $before = $this->templates->state($definition->key, $locale);

        if ($before['version'] !== $version) {
            return Response::error(StaleTemplateException::MESSAGE);
        }

        $fingerprint = $this->fingerprint($definition->key, $locale, $clean, $version, $user);
        $confirmation = $data['confirmacao'] ?? null;

        if (! is_string($confirmation) || $confirmation === '') {
            return $this->ask($definition->key, $locale, $clean, $fingerprint);
        }

        // Uso unico: sai da cache mesmo quando nao bate certo.
        if (! $this->confirmations->consume(self::CONFIRMATION_PURPOSE, $confirmation, $fingerprint)) {
            return Response::error(self::EXPIRED_MESSAGE);
        }

        try {
            $saved = $this->templates->saveLayered($definition->key, $clean, $version, $user, $locale);
        } catch (StaleTemplateException $e) {
            return Response::error($e->getMessage());
        }

        $this->changes = [
            'key' => $definition->key,
            'locale' => $locale,
            'before' => array_intersect_key($before['fields'], $clean),
            'after' => array_intersect_key($this->templates->state($definition->key, $locale)['fields'], $clean),
        ];

        return Response::structured([
            'message' => 'Template gravado. Vale a partir do próximo email.',
            'key' => $definition->key,
            'locale' => $locale,
            'version' => $saved->version,
        ]);
    }

    /**
     * O primeiro passo: a pre-visualizacao do texto proposto, sem gravar.
     *
     * @param  array<string, string>  $clean
     */
    private function ask(string $key, string $locale, array $clean, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();
        $token = $this->confirmations->issue(self::CONFIRMATION_PURPOSE, $fingerprint);

        $previews = [];

        foreach (array_keys(TemplatePreview::variants($key)) as $variant) {
            // Sempre os dados de exemplo, nunca uma pessoa real.
            ['mail' => $mail] = $this->previews->build($key, null, $variant, $clean, $locale);
            $previews[$variant] = [
                'subject' => (string) $mail->envelope()->subject,
                'text' => $mail->textPart(),
            ];
        }

        $preview = $previews[TemplatePreview::VARIANT_DEFAULT];
        unset($previews[TemplatePreview::VARIANT_DEFAULT]);

        return Response::structured([
            'message' => 'Nada foi gravado. Mostra esta pré-visualização ao dono e só repete a chamada, com os mesmos key, fields e version e com esta "confirmacao", se ele disser claramente que sim.',
            'key' => $key,
            'locale' => $locale,
            'preview' => $preview,
            ...($previews === [] ? [] : ['outras_variantes' => $previews]),
            'confirmacao' => $token,
            'expira_em' => $expires->format('Y-m-d H:i:s'),
        ]);
    }

    /**
     * O que a confirmacao autoriza: o template, a lingua, os campos limpos (com os que
     * vieram, mesmo vazios), a versao, a conta e o token.
     *
     * @param  array<string, string>  $clean
     */
    private function fingerprint(string $key, string $locale, array $clean, int $version, User $user): string
    {
        return hash('sha256', json_encode([
            'key' => $key,
            'locale' => $locale,
            'fields' => (object) $clean,
            'version' => $version,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }
}
