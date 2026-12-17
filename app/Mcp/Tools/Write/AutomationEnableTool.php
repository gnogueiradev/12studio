<?php

namespace App\Mcp\Tools\Write;

use App\Automations\Automation;
use App\Automations\Automations;
use App\Email\Templates\EmailTemplates;
use App\Email\Templates\TemplateCatalog;
use App\Email\Templates\TemplatePreview;
use App\Mcp\CurrentToken;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\WriteTool;
use App\Models\User;
use App\Support\LisbonTime;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Liga uma automacao em dois passos, como o `template_save`: um modelo
 * enganado (texto injetado num pedido) nao poe a loja a mandar emails numa
 * so chamada.
 *
 *   1. sem `confirmacao`: mostra o que esta em jogo (quantos emails saem ja,
 *      os templates, com a versao e o assunto de exemplo) e nao liga nada;
 *      devolve uma confirmacao de uso unico, valida 10 minutos;
 *   2. com `confirmacao`: so liga se nada mudou desde o primeiro passo (a
 *      automacao, o `dueCount`, as versoes dos templates, a conta e o token).
 *
 * Como no backoffice, fica registado quem ligou. Nenhum email na resposta.
 */
#[Name('automation_enable')]
#[Title('Ligar uma automação de email')]
#[Description('Liga uma automação: a loja passa a mandar esses emails sozinha, e os que já estão em falta saem logo. Funciona em dois passos. 1) Sem "confirmacao": devolve quantos emails saem já ("due_count"), os templates que vão ser usados (versão e assunto de exemplo) e uma "confirmacao" — e NÃO liga nada. Mostra isso ao dono. 2) Só se o dono disser claramente que sim, repete a chamada com a mesma key e essa "confirmacao": aí liga. A confirmação vale uma vez, durante 10 minutos; se entretanto o número de emails ou os templates mudarem, recusa e nada muda: pede de novo o primeiro passo. Uma automação já ligada fica como está.')]
#[IsDestructive(false)]
class AutomationEnableTool extends WriteTool
{
    public const EXPIRED_MESSAGE = 'A confirmação já não vale (expirou, foi usada, ou o número de emails ou os templates mudaram entretanto). Nada mudou. Pede de novo o primeiro passo e mostra ao dono o que está em jogo.';

    private const CONFIRMATION_PURPOSE = 'automation-enable';

    public function __construct(
        private Automations $automations,
        private EmailTemplates $templates,
        private TemplatePreview $previews,
        private ConfirmationTokens $confirmations,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'key' => $schema->string()->required()->description('A chave da automação (de automations_list).'),
            'confirmacao' => $schema->string()->description('Só no segundo passo: a "confirmacao" da primeira resposta, depois de o dono ver o que está em jogo e dizer que sim.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'key' => ['required', 'string', Rule::in(array_keys($this->automations->all()))],
            'confirmacao' => ['nullable', 'string', 'max:100'],
        ], ['key.in' => 'Automação desconhecida. Usa automations_list para ver as chaves.']);

        $automation = $this->automations->get($data['key']);
        $key = $automation->key();

        if ($this->automations->enabled($key)) {
            return Response::structured([
                'message' => "{$automation->label()}: já está ligada. Nada mudou.",
                'key' => $key,
                'enabled' => true,
            ]);
        }

        $dueCount = $this->automations->dueCount($key, CarbonImmutable::now());
        $versions = $this->versions($automation);
        $fingerprint = $this->fingerprint($key, $dueCount, $versions, $user);
        $confirmation = $data['confirmacao'] ?? null;

        if (! is_string($confirmation) || $confirmation === '') {
            return $this->ask($automation, $dueCount, $versions, $fingerprint);
        }

        if (! $this->confirmations->consume(self::CONFIRMATION_PURPOSE, $confirmation, $fingerprint)) {
            return Response::error(self::EXPIRED_MESSAGE);
        }

        $this->automations->enable($key, $user);

        $this->changes = [
            'key' => $key,
            'before' => ['enabled' => false],
            'after' => ['enabled' => true, 'due_count' => $dueCount, 'templates' => $versions],
        ];

        return Response::structured([
            'message' => "{$automation->label()}: ligada.".($dueCount > 0
                ? " Os {$dueCount} emails em falta agendam-se no próximo varrimento (de 10 em 10 minutos)."
                : ''),
            'key' => $key,
            'enabled' => true,
            'due_count' => $dueCount,
        ]);
    }

    /**
     * O primeiro passo: o que esta em jogo, sem ligar.
     *
     * @param  array<string, int>  $versions
     */
    private function ask(Automation $automation, int $dueCount, array $versions, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();
        $token = $this->confirmations->issue(self::CONFIRMATION_PURPOSE, $fingerprint);
        $templates = [];

        foreach ($versions as $template => $version) {
            // Sempre os dados de exemplo, nunca uma pessoa real.
            ['mail' => $mail] = $this->previews->build($template, null);

            $templates[] = [
                'key' => $template,
                'label' => TemplateCatalog::get($template)->label,
                'version' => $version,
                'subject' => (string) $mail->envelope()->subject,
            ];
        }

        return Response::structured([
            'message' => 'Nada mudou. Mostra isto ao dono (quantos emails saem já e com que templates) e só repete a chamada, com a mesma key e esta "confirmacao", se ele disser claramente que sim.',
            'key' => $automation->key(),
            'label' => $automation->label(),
            'description' => $automation->description(),
            'due_count' => $dueCount,
            'templates' => $templates,
            ...($automation->externalEnabled() !== null
                ? ['note' => 'Esta automação usa o interruptor das ofertas nas definições da montra: ligar aqui liga-o lá também.']
                : []),
            'confirmacao' => $token,
            'expira_em' => LisbonTime::format($expires),
        ]);
    }

    /**
     * As versoes dos templates da automacao que estao no catalogo.
     *
     * @return array<string, int>
     */
    private function versions(Automation $automation): array
    {
        $catalog = TemplateCatalog::all();
        $versions = [];

        foreach ($automation->templateKeys() as $template) {
            if (isset($catalog[$template])) {
                $versions[$template] = $this->templates->state($template)['version'];
            }
        }

        return $versions;
    }

    /**
     * O que a confirmacao autoriza: a automacao, a contagem e as versoes dos
     * templates mostradas, a conta e o token.
     *
     * @param  array<string, int>  $versions
     */
    private function fingerprint(string $key, int $dueCount, array $versions, User $user): string
    {
        return hash('sha256', json_encode([
            'key' => $key,
            'due_count' => $dueCount,
            'templates' => (object) $versions,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }
}
