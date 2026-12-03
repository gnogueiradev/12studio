<?php

namespace App\Mcp\Tools\Write;

use App\Campaigns\AbTest;
use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignLanguage;
use App\Mcp\CurrentToken;
use App\Mcp\Support\ConfirmationTokens;
use App\Mcp\Tools\Concerns\HandlesCampaigns;
use App\Mcp\Tools\WriteTool;
use App\Models\Newsletter;
use App\Models\User;
use App\Newsletter\NewsletterRenderer;
use App\Newsletter\NewsletterSender;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Agenda uma campanha em dois passos, como o `automation_enable`: um modelo
 * enganado (texto injetado num pedido) nao poe a loja a mandar uma campanha
 * numa so chamada.
 *
 *   1. sem `confirmacao`: as regras do backoffice (`ensureCanSchedule`), o
 *      que a confirmacao prende (o assunto, o pre-cabecalho e o corpo em
 *      texto, do `NewsletterRenderer`), a frase do `CampaignAudience` e o
 *      aviso mensal; nao escreve nada e devolve uma confirmacao de uso
 *      unico, valida 10 minutos;
 *   2. com `confirmacao`: so agenda se nada mudou desde o primeiro passo (a
 *      campanha, quantos recebem, a hora, o conteudo, a conta e o token).
 *
 * "Enviar agora" nao existe no MCP: so se agenda (pelo menos 10 minutos a
 * frente), e uma agendada cancela-se com o `campaign_cancel`.
 *
 * O `scheduled_at` e ISO 8601; sem fuso e a hora de Lisboa (`email.timezone`),
 * a do backoffice. Os segundos nao contam (o backoffice agenda ao minuto).
 */
#[Name('campaign_schedule')]
#[Title('Agendar uma campanha de email')]
#[Description('Agenda uma campanha (rascunho ou já agendada, que muda de hora) para sair sozinha à hora escolhida. Não há "enviar agora" pelo MCP. Funciona em dois passos. 1) Sem "confirmacao": verifica as regras do backoffice (dentro das horas de envio do backoffice (por omissão entre as 9h00 e as 19h59 de Lisboa), pelo menos 10 minutos à frente, até 90 dias, e pelo menos uma pessoa a receber) e devolve a língua ("locale": null é todas, em português), o assunto ("subject"), o pré-cabeçalho ("preheader"), num teste A/B do assunto o segundo assunto, a percentagem e as horas ("ab_test"; o teste precisa de pelo menos 100 pessoas e mudar o assunto B, a percentagem ou as horas invalida a confirmação), o conteúdo em texto ("text", na língua da campanha), a frase com quantas pessoas recebem e quando ("sentence"), a hora em Lisboa, o aviso de "1 email por mês" se a última newsletter saiu há pouco ("monthly_warning") e uma "confirmacao" — e NÃO agenda nada. Mostra ao dono o assunto, o conteúdo, a frase, a hora e o aviso, se houver, antes de lhe pedires o sim. 2) Só se o dono disser claramente que sim, repete a chamada com o mesmo id e scheduled_at e essa "confirmacao": aí agenda. A confirmação vale uma vez, durante 10 minutos; se entretanto o conteúdo, o segmento, o número de pessoas ou a hora mudarem, recusa e nada muda: pede de novo o primeiro passo. "scheduled_at" em ISO 8601 ("2026-12-12T10:00"); sem fuso é a hora de Lisboa. Gravar o rascunho depois (campaign_save_draft) tira-lhe a hora.')]
#[IsDestructive(false)]
class CampaignScheduleTool extends WriteTool
{
    use HandlesCampaigns;

    public const EXPIRED_MESSAGE = 'A confirmação já não vale (expirou, foi usada, ou a campanha, o número de pessoas ou a hora mudaram entretanto). Nada mudou. Pede de novo o primeiro passo e mostra ao dono o que está em jogo.';

    public const BAD_DATE = 'Escreve a data e a hora em ISO 8601, por exemplo 2026-12-12T10:00 (sem fuso é a hora de Lisboa).';

    private const CONFIRMATION_PURPOSE = 'campaign-schedule';

    /** AAAA-MM-DDTHH:MM, com segundos e fuso (Z ou +HH:MM) opcionais. */
    private const ISO_8601 = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?(Z|[+-]\d{2}:?\d{2})?$/';

    public function __construct(
        private NewsletterSender $sender,
        private CampaignAudience $audience,
        private ConfirmationTokens $confirmations,
        private NewsletterRenderer $renderer,
        private AbTest $abTest,
    ) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('A campanha (de campaigns_list).'),
            'scheduled_at' => $schema->string()->required()->description('Quando sai, em ISO 8601 ("2026-12-12T10:00"). Sem fuso é a hora de Lisboa.'),
            'confirmacao' => $schema->string()->description('Só no segundo passo: a "confirmacao" da primeira resposta, depois de o dono ver a frase e dizer que sim.'),
        ];
    }

    protected function run(Request $request, User $user): Response|ResponseFactory
    {
        $data = $request->validate([
            'id' => ['required', 'integer', 'min:1'],
            'scheduled_at' => ['required', 'string', 'max:40'],
            'confirmacao' => ['nullable', 'string', 'max:100'],
        ]);

        $campaign = $this->findCampaign($data['id']);

        if ($campaign === null) {
            return $this->unknownCampaign();
        }

        $at = $this->parse((string) $data['scheduled_at']);

        // As regras e as mensagens do backoffice (o estado, o servico de
        // email, a janela); depois quem recebe (um segmento que deixou de
        // servir da erro aqui).
        $this->sender->ensureCanSchedule($campaign, $at);
        $estimate = $this->audience->estimate($campaign);
        $sentence = $this->audience->sentence($estimate, $at, CampaignLanguage::of($campaign), $campaign->segment);
        $warning = $this->sender->monthlyWarning($campaign);
        $content = $this->contentHash($campaign);
        $fingerprint = $this->fingerprint($campaign, $estimate['recipients'], $at, $content, $warning !== null, $user);
        $confirmation = $data['confirmacao'] ?? null;

        if (! is_string($confirmation) || $confirmation === '') {
            return $this->ask($campaign, $at, $estimate, $sentence, $warning, $fingerprint);
        }

        // Fora da transacao: a confirmacao gasta-se mesmo quando nao bate.
        if (! $this->confirmations->consume(self::CONFIRMATION_PURPOSE, $confirmation, $fingerprint)) {
            return Response::error(self::EXPIRED_MESSAGE);
        }

        $before = ['status' => $campaign->status, 'scheduled_at' => $campaign->scheduled_at?->format('Y-m-d H:i')];
        $scheduled = $this->scheduleIfUnchanged($campaign, $at, $content);

        if ($scheduled === null) {
            return Response::error(self::EXPIRED_MESSAGE);
        }

        $campaign = $scheduled;

        $this->changes = [
            'id' => $campaign->id,
            'before' => $before,
            'after' => [
                'status' => $campaign->status,
                'scheduled_at' => $campaign->scheduled_at?->format('Y-m-d H:i'),
                'recipients' => $estimate['recipients'],
            ],
        ];

        return Response::structured([
            'message' => 'Agendada. '.$sentence.' Sai sozinha a essa hora; para a parar, campaign_cancel.',
            'id' => $campaign->id,
            'status' => $campaign->status,
            'scheduled_at' => $this->lisbon($campaign->scheduled_at),
            'recipients' => $estimate['recipients'],
        ]);
    }

    /**
     * O primeiro passo: o que esta em jogo, sem escrever.
     *
     * @param  array{recipients: int, skipped: array{suppressed: int, no_base: int}}  $estimate
     */
    private function ask(Newsletter $campaign, CarbonImmutable $at, array $estimate, string $sentence, ?int $days, string $fingerprint): ResponseFactory
    {
        $expires = $this->confirmations->expiresAt();
        $token = $this->confirmations->issue(self::CONFIRMATION_PURPOSE, $fingerprint);

        // Um teste A/B do assunto: o dono tem de o ver (os dois assuntos, a
        // percentagem e as horas). Sem teste, a resposta e a de sempre.
        $test = $campaign->hasAbTest() ? [
            'subject_b' => (string) $campaign->subject_b,
            'share' => $this->abTest->share($campaign),
            'wait_hours' => $this->abTest->waitHours($campaign),
        ] : null;

        return Response::structured([
            'message' => 'Nada mudou. Antes de pedires o sim, mostra ao dono o assunto, o conteúdo ("text"), a frase, a hora e o aviso, se houver; só repete a chamada, com o mesmo id e scheduled_at e esta "confirmacao", se ele disser claramente que sim.'
                .($test === null ? '' : " Esta campanha tem um teste A/B do assunto: {$test['share']} % da audiência recebe o teste (metade com o assunto A, metade com o B, \"ab_test.subject_b\") e, passadas {$test['wait_hours']} horas, o resto recebe o assunto com mais pessoas a clicar. Mostra ao dono os dois assuntos."),
            'id' => $campaign->id,
            'type' => $campaign->campaignType(),
            'locale' => CampaignLanguage::of($campaign),
            'subject' => $campaign->subject,
            'preheader' => $campaign->preheader,
            ...($test === null ? [] : ['ab_test' => $test]),
            'text' => $this->bodyText($campaign),
            'scheduled_at' => $this->lisbon($at),
            'sentence' => $sentence,
            'recipients' => $estimate['recipients'],
            'skipped' => $estimate['skipped'],
            'monthly_warning' => $days === null ? null : [
                'days' => $days,
                'message' => NewsletterSender::monthlyWarningMessage($days),
            ],
            'confirmacao' => $token,
            'expira_em' => $this->lisbon($expires),
        ]);
    }

    /**
     * O corpo do email em texto, como vai sair (o `NewsletterRenderer`, na
     * lingua da campanha), sem o rodape (a morada e o email da loja e as
     * linhas de sair), que e igual em todas.
     */
    private function bodyText(Newsletter $campaign): string
    {
        $text = $this->renderer->render($campaign, CampaignLanguage::renderable($campaign))['text'];

        // O rodape comeca na ultima linha "--" (sem blocos, logo no inicio).
        if ($text === '--' || str_starts_with($text, "--\n")) {
            return '';
        }

        $footer = strrpos($text, "\n--");

        return trim($footer === false ? $text : substr($text, 0, $footer));
    }

    /**
     * Agenda so se o conteudo gravado ainda e o que a confirmacao autorizou.
     * Entre ler a campanha e agendar, uma gravacao (o editor ou o
     * `campaign_save_draft`) podia por la outro conteudo, e o UPDATE do
     * `schedule` so olha para o estado.
     *
     * Por isso: numa transacao, a campanha volta a ler-se (com o cadeado de
     * escrita: no SQLite a transacao e IMMEDIATE e fica com ele logo no
     * inicio, como no `NewsletterSender::begin`; noutras bases o
     * `lockForUpdate`), compara-se o conteudo e so entao se agenda. Quem
     * grava tambem o faz numa transacao, por isso espera. Se o conteudo
     * mudou, nada se escreve e devolve null.
     */
    private function scheduleIfUnchanged(Newsletter $campaign, CarbonImmutable $at, string $content): ?Newsletter
    {
        return DB::transaction(function () use ($campaign, $at, $content): ?Newsletter {
            $fresh = Newsletter::query()->whereKey($campaign->id)->lockForUpdate()->first();

            if ($fresh === null || ! hash_equals($content, $this->contentHash($fresh))) {
                return null;
            }

            $this->sender->schedule($fresh, $at);

            return $fresh;
        });
    }

    /**
     * ISO 8601 ao minuto. Sem fuso, a hora de Lisboa; com ele (Z, +01:00 ou
     * +0100), o dele. Uma data que nao existe (30 de fevereiro) e recusada,
     * nunca empurrada para o mes seguinte.
     *
     * @throws ValidationException
     */
    private function parse(string $value): CarbonImmutable
    {
        if (preg_match(self::ISO_8601, trim($value), $match) !== 1) {
            throw ValidationException::withMessages(['scheduled_at' => self::BAD_DATE]);
        }

        [, $year, $month, $day, $hour, $minute] = $match;
        $second = $match[6] ?? '';
        $offset = $match[7] ?? '';

        if (! checkdate((int) $month, (int) $day, (int) $year) || (int) $hour > 23 || (int) $minute > 59 || ($second !== '' && (int) $second > 59)) {
            throw ValidationException::withMessages(['scheduled_at' => self::BAD_DATE]);
        }

        // Um fuso que existe: ate 14 horas, ate 59 minutos (+99:99 nao).
        if ($offset !== '' && $offset !== 'Z') {
            $digits = str_replace(':', '', substr($offset, 1));

            if ((int) substr($digits, 0, 2) > 14 || (int) substr($digits, 2, 2) > 59) {
                throw ValidationException::withMessages(['scheduled_at' => self::BAD_DATE]);
            }
        }

        $timezone = match (true) {
            $offset === '' => (string) config('email.timezone'),
            $offset === 'Z' => 'UTC',
            default => substr($offset, 0, 3).':'.substr($offset, -2),
        };

        $at = CarbonImmutable::create((int) $year, (int) $month, (int) $day, (int) $hour, (int) $minute, 0, $timezone);

        if (! $at instanceof CarbonImmutable) {
            throw ValidationException::withMessages(['scheduled_at' => self::BAD_DATE]);
        }

        return $at;
    }

    /**
     * O que a confirmacao autoriza: a campanha, quantos recebem, a hora, o
     * conteudo (`contentHash`, que leva a lingua), se havia o aviso mensal, a
     * conta e o token.
     */
    private function fingerprint(Newsletter $campaign, int $recipients, CarbonImmutable $at, string $content, bool $monthlyWarning, User $user): string
    {
        return hash('sha256', json_encode([
            'id' => $campaign->id,
            'recipients' => $recipients,
            'scheduled_at' => $at->getTimestamp(),
            'content' => $content,
            'monthly_warning' => $monthlyWarning,
            'user' => $user->getKey(),
            'token' => CurrentToken::id($user),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * O conteudo como esta gravado: tipo, lingua, assunto, pre-cabecalho,
     * seccoes e segmento, e num teste A/B o segundo assunto, a percentagem e
     * as horas (mudar o B invalida a confirmacao). Sem teste, o mesmo de
     * sempre.
     */
    private function contentHash(Newsletter $campaign): string
    {
        return hash('sha256', json_encode([
            'type' => $campaign->campaignType(),
            'locale' => CampaignLanguage::of($campaign),
            'subject' => $campaign->subject,
            'preheader' => $campaign->preheader,
            'sections' => $campaign->sections,
            'segment' => $campaign->segment,
            ...($campaign->hasAbTest() ? ['ab' => [
                'subject_b' => $campaign->subject_b,
                'share' => $this->abTest->share($campaign),
                'wait_hours' => $this->abTest->waitHours($campaign),
            ]] : []),
        ], JSON_THROW_ON_ERROR));
    }
}
