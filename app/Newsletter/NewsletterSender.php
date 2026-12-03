<?php

namespace App\Newsletter;

use App\Alerts\SystemAlerts;
use App\Automations\OptOutLink;
use App\Campaigns\AbTest;
use App\Campaigns\CampaignAudience;
use App\Campaigns\CampaignLanguage;
use App\Campaigns\CampaignSegment;
use App\Campaigns\CampaignType;
use App\Email\EmailFamily;
use App\Email\GateDecision;
use App\Email\OutboxDelivery;
use App\Email\SendingRules;
use App\Mail\NewsletterMail;
use App\Marketing\Purchases;
use App\Models\Newsletter;
use App\Models\NewsletterSubscription;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\LazyCollection;
use Illuminate\Validation\ValidationException;
use LogicException;
use RuntimeException;

/**
 * O envio das campanhas (a newsletter e os outros tipos de `CampaignType`).
 * Antes um email perdido do que um repetido.
 *
 * - `start` congela o conteudo e a lista de destinatarios, com a familia, o
 *   `kind` e o tema do tipo em cada linha. Arranca de um rascunho ou de uma
 *   agendada; `startScheduled` (o `CampaignScheduler`) so de uma agendada
 *   que venceu. O claim do estado e atomico: arranca uma vez.
 * - `schedule`, `cancel` e `touchedWhileScheduled` mexem so no estado.
 * - `sendBatch` corre a cada minuto (o `emails:send` do scheduler, depois dos
 *   emails das automacoes, nunca uma fila: o `--tries=3` do worker nunca pode
 *   repetir um envio) e manda ate
 *   `newsletter.per_minute` emails, um a um, pelo `OutboxDelivery`. Cada email
 *   e reservado de forma atomica antes de ir ao servidor; o que ficar
 *   reservado de um crash passa a `unknown` e nunca se reenvia, como o que
 *   caiu depois de o servidor aceitar o DATA (pode ter sido entregue).
 * - Uma de cada vez, salvo o aviso de servico (`CampaignType::SERVICE`): nao
 *   espera por nenhuma que esteja a sair (`anotherIsSending`), e o
 *   `sendBatch` trata-o primeiro. As outras continuam a esperar por ele.
 * - Depois de reservado, cada email passa pelo `OutboxGate` e pelo que a
 *   familia da linha pede (`skipReason`): salta (com o `skip_reason`) ou
 *   espera ate `next_attempt_at` sem gastar tentativas.
 * - Um teste A/B do assunto (`AbTest`, `subject_b`): o `begin` divide a
 *   audiencia (o grupo do teste sai ja, metade com cada assunto; o resto
 *   espera) e o `sendBatch` decide o vencedor passadas as horas de espera
 *   (so uma vez) e so entao deixa sair o resto, com o assunto vencedor.
 * - `retryFailed` repoe as que falharam de vez, e so essas.
 *
 * Nenhum erro de envio sobe nem vai ao report(); so os erros a montar a
 * mensagem, um aviso por corrida sem enderecos (ver `OutboxDelivery`).
 */
class NewsletterSender
{
    private const ALREADY_STARTED = 'Esta campanha já saiu.';

    private const CANCELLED = 'Esta campanha foi cancelada: já não se envia nem se agenda.';

    private const ANOTHER_SENDING = 'Já há uma campanha a sair. Espera que acabe.';

    /** Ver `OutboxDelivery::mailerSendsOnce`. */
    private const MAILER_UNFIT = 'O serviço de email não está configurado para as campanhas (MAIL_MAILER=%s). Escolhe um servidor de email no .env antes de enviar.';

    private const STOPPED_NO_RETRY = 'Esta campanha foi parada: já não sai, nem os falhados se repetem.';

    private const ONLY_SCHEDULED_CANCELS = 'Só se cancela uma campanha agendada, antes de começar a sair.';

    /** Agendar ou arrancar uma campanha que hoje nao chega a ninguem. */
    public const NO_RECIPIENTS = 'Esta campanha não chega a ninguém (0 pessoas com o tipo, o segmento e a língua escolhidos). Muda o tipo, o segmento ou a língua antes de agendar ou enviar.';

    private const SCHEDULE_MIN_MINUTES = 10;

    private const SCHEDULE_MAX_DAYS = 90;

    private const SCHEDULE_TOO_SOON = 'Agenda com pelo menos 10 minutos de antecedência.';

    private const SCHEDULE_TOO_LATE = 'Só se agenda até 90 dias a partir de hoje.';

    public function __construct(
        private NewsletterRenderer $renderer,
        private Subscriptions $subscriptions,
        private SystemAlerts $alerts,
        private OutboxDelivery $delivery,
        private CampaignAudience $audience,
        private SendingRules $rules,
        private AbTest $abTest,
    ) {}

    /** A mensagem da janela de agendar, com as horas em vigor. */
    public static function hoursMessage(int $first, int $last): string
    {
        return "Escolhe uma hora entre as {$first}h00 e as {$last}h59 (hora de Lisboa).";
    }

    /**
     * Antes de perguntar seja o que for a quem carrega em "Enviar". O `start`
     * volta a verificar tudo dentro da transacao.
     *
     * @throws ValidationException
     */
    public function ensureCanStart(Newsletter $newsletter): void
    {
        $this->ensureMailerSendsOnce();
        $this->ensureEditable($newsletter);

        if ($this->anotherIsSending($newsletter)) {
            throw ValidationException::withMessages(['newsletter' => self::ANOTHER_SENDING]);
        }

        $this->ensureAbTestFits($newsletter);
    }

    /**
     * Antes de perguntar seja o que for a quem carrega em "Agendar" (e de
     * novo no `schedule`): o servico de email, o estado, e a hora dentro das
     * horas de envio (`SendingRules`, por omissao 9h00 a 19h59 de Lisboa), entre `SCHEDULE_MIN_MINUTES` minutos e
     * `SCHEDULE_MAX_DAYS` dias a partir de agora, e pelo menos uma pessoa a
     * receber (`NO_RECIPIENTS`). Sem o "outra a sair": quando chegar a hora,
     * espera.
     *
     * @throws ValidationException
     */
    public function ensureCanSchedule(Newsletter $newsletter, CarbonImmutable $at): void
    {
        $this->ensureMailerSendsOnce();
        $this->ensureEditable($newsletter);

        $now = CarbonImmutable::now();
        $local = $at->setTimezone($this->rules->timezone());
        $first = $this->rules->opens();
        $last = $this->rules->closes() - 1;

        if ($local->hour < $first || $local->hour > $last) {
            throw ValidationException::withMessages(['scheduled_at' => self::hoursMessage($first, $last)]);
        }

        if ($at->lessThan($now->addMinutes(self::SCHEDULE_MIN_MINUTES))) {
            throw ValidationException::withMessages(['scheduled_at' => self::SCHEDULE_TOO_SOON]);
        }

        if ($at->greaterThan($now->addDays(self::SCHEDULE_MAX_DAYS))) {
            throw ValidationException::withMessages(['scheduled_at' => self::SCHEDULE_TOO_LATE]);
        }

        // Um segmento que deixou de servir da aqui o seu proprio erro.
        if ($this->audience->estimate($newsletter)['recipients'] === 0) {
            throw ValidationException::withMessages(['newsletter' => self::NO_RECIPIENTS]);
        }

        $this->ensureAbTestFits($newsletter);
    }

    /**
     * Um teste A/B (segundo assunto) pede a medicao de cliques ligada e
     * `AbTest::MIN_RECIPIENTS` pessoas pelo menos, estimadas agora. Uma
     * campanha sem segundo assunto nem pergunta (nem estima).
     *
     * @throws ValidationException
     */
    private function ensureAbTestFits(Newsletter $newsletter): void
    {
        if (! $newsletter->hasAbTest()) {
            return;
        }

        $this->abTest->ensureReady($newsletter, $this->audience->estimate($newsletter)['recipients']);
    }

    /**
     * Um rascunho ou uma agendada. Senao, diz porque: cancelada, ou ja saiu
     * (ou esta a sair).
     *
     * @throws ValidationException
     */
    private function ensureEditable(Newsletter $newsletter): void
    {
        if ($newsletter->isEditable()) {
            return;
        }

        throw ValidationException::withMessages([
            'newsletter' => $newsletter->status === Newsletter::STATUS_CANCELLED ? self::CANCELLED : self::ALREADY_STARTED,
        ]);
    }

    /**
     * Carregar em "Enviar" (um rascunho ou uma agendada): o email monta-se
     * uma vez, com os produtos e precos deste instante, e entra uma linha
     * por destinatario do tipo e do segmento (`CampaignAudience`). Sem
     * nenhum, recusa (`NO_RECIPIENTS`) e nada muda.
     *
     * @throws ValidationException
     */
    public function start(Newsletter $newsletter): void
    {
        $this->begin($newsletter, fn ($query) => $query->whereIn('status', [Newsletter::STATUS_DRAFT, Newsletter::STATUS_SCHEDULED]));
    }

    /**
     * O arranque sozinho (`CampaignScheduler`): so uma agendada cuja hora ja
     * chegou. Uma que voltou a rascunho (editada) ou foi cancelada depois de
     * ser lida ja nao arranca.
     *
     * @throws ValidationException
     */
    public function startScheduled(Newsletter $newsletter, CarbonImmutable $now): void
    {
        $this->begin($newsletter, fn ($query) => $query->dueAt($now));
    }

    /**
     * Agendar: as regras do `ensureCanSchedule` (o unico sitio delas e das
     * mensagens) e o segmento. Uma agendada pode mudar de hora.
     *
     * @throws ValidationException
     */
    public function schedule(Newsletter $newsletter, CarbonImmutable $at): void
    {
        $this->ensureCanSchedule($newsletter, $at);

        $now = CarbonImmutable::now();

        // O segmento valida-se ja (uma categoria apagada da erro agora, e
        // nao na hora de sair), lido da BD: o modelo de quem chama pode ser
        // mais velho do que o que esta gravado. Nao se escreve aqui (um
        // modelo velho apagava um segmento mais novo); o `start` grava-o
        // limpo ao arrancar.
        $saved = Newsletter::query()->findOrFail($newsletter->id);
        CampaignSegment::clean($saved->campaignType(), $saved->segment);

        $scheduled = Newsletter::query()
            ->whereKey($newsletter->id)
            ->whereIn('status', [Newsletter::STATUS_DRAFT, Newsletter::STATUS_SCHEDULED])
            ->update([
                'status' => Newsletter::STATUS_SCHEDULED,
                'scheduled_at' => $at->setTimezone((string) config('app.timezone')),
                'cancelled_at' => null,
                'updated_at' => $now,
            ]);

        if ($scheduled !== 1) {
            throw ValidationException::withMessages(['newsletter' => self::ALREADY_STARTED]);
        }

        $newsletter->refresh();
    }

    /**
     * Cancelar uma agendada, antes de arrancar. Outro estado nao se cancela
     * (a que ja esta a sair nao para).
     *
     * @throws ValidationException
     */
    public function cancel(Newsletter $newsletter): void
    {
        $now = CarbonImmutable::now();

        $cancelled = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->update(['status' => Newsletter::STATUS_CANCELLED, 'cancelled_at' => $now, 'updated_at' => $now]);

        if ($cancelled !== 1) {
            // Um teste A/B a sair para-se a qualquer altura; as outras nao.
            if (! $this->stopAbTest($newsletter, $now)) {
                throw ValidationException::withMessages(['newsletter' => self::ONLY_SCHEDULED_CANCELS]);
            }
        }

        $newsletter->refresh();
    }

    /**
     * "Parar o envio do resto" de um teste A/B a sair, antes ou depois da
     * decisao: numa transacao, a campanha passa a cancelada (primeiro, para
     * nem o `sendBatch` nem a decisao a voltarem a tocar) e todas as linhas
     * ainda na fila saltam, com `REASON_CAMPAIGN_STOPPED`, numa so instrucao.
     * O que ja saiu e os numeros ficam. Devolve false se nao e um teste A/B a
     * sair.
     */
    private function stopAbTest(Newsletter $newsletter, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($newsletter, $now): bool {
            $stopped = Newsletter::query()
                ->whereKey($newsletter->id)
                ->where('status', Newsletter::STATUS_SENDING)
                ->whereNotNull('subject_b')
                ->where('subject_b', '!=', '')
                ->update(['status' => Newsletter::STATUS_CANCELLED, 'cancelled_at' => $now, 'updated_at' => $now]);

            if ($stopped !== 1) {
                return false;
            }

            OutboundEmail::query()
                ->where('source_type', OutboundEmail::SOURCE_NEWSLETTER)
                ->where('source_id', $newsletter->id)
                ->where('status', OutboundEmail::STATUS_QUEUED)
                ->update([
                    'status' => OutboundEmail::STATUS_SKIPPED,
                    'skip_reason' => GateDecision::REASON_CAMPAIGN_STOPPED,
                    'updated_at' => $now,
                ]);

            // Os numeros do que saiu, como no fim de um envio normal.
            $counts = $newsletter->deliveryCounts();

            Newsletter::query()->whereKey($newsletter->id)->update([
                'sent_count' => $counts['sent'],
                'failed_count' => $counts['failed'],
                'unknown_count' => $counts['unknown'],
            ]);

            return true;
        });
    }

    /**
     * Num teste A/B, uma linha reservada que o envio ja nao devia mandar: a
     * campanha foi parada depois de o `sendBatch` a escolher. Sem teste, null
     * (o caminho de sempre, sem consultas a mais).
     */
    private function stoppedReason(Newsletter $newsletter): ?string
    {
        if (! $newsletter->hasAbTest()) {
            return null;
        }

        $sending = Newsletter::query()->whereKey($newsletter->id)->where('status', Newsletter::STATUS_SENDING)->exists();

        return $sending ? null : GateDecision::REASON_CAMPAIGN_STOPPED;
    }

    /**
     * Quem grava o conteudo, o tipo ou o segmento chama isto: uma agendada
     * volta a rascunho e perde a hora (o que se agendou ja nao e o que la
     * esta). Num outro estado nada muda. Devolve true se a passou de
     * agendada a rascunho.
     *
     * Quem chama tem de o fazer dentro do mesmo `DB::transaction` em que
     * grava o conteudo, e de voltar a confirmar `isEditable()` numa leitura
     * fresca dentro dessa transacao: senao o agendador pode arrancar a
     * campanha entre a gravacao e esta chamada, com o conteudo novo.
     */
    public function touchedWhileScheduled(Newsletter $newsletter): bool
    {
        $reverted = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where('status', Newsletter::STATUS_SCHEDULED)
            ->update(['status' => Newsletter::STATUS_DRAFT, 'scheduled_at' => null, 'updated_at' => now()]);

        if ($reverted !== 1) {
            return false;
        }

        $newsletter->forceFill(['status' => Newsletter::STATUS_DRAFT, 'scheduled_at' => null])->syncOriginalAttributes(['status', 'scheduled_at']);

        return true;
    }

    /**
     * O claim atomico e as linhas, numa so transacao. `$claimable` diz de que
     * estado(s) pode arrancar.
     *
     * @param  Closure(Builder<Newsletter>): mixed  $claimable
     *
     * @throws ValidationException
     */
    private function begin(Newsletter $newsletter, Closure $claimable): void
    {
        $this->ensureMailerSendsOnce();

        DB::transaction(function () use ($newsletter, $claimable): void {
            $now = CarbonImmutable::now();

            // Primeiro a escrita: num SQLite, a transacao fica com o lock de
            // escrita, e dois "Enviar" (ou o agendador) ao mesmo tempo passam
            // um de cada vez.
            $query = Newsletter::query()->whereKey($newsletter->id);
            $claimable($query);
            $claimed = $query->update(['status' => Newsletter::STATUS_SENDING, 'started_at' => $now, 'updated_at' => $now]);

            if ($claimed !== 1) {
                throw ValidationException::withMessages(['newsletter' => self::ALREADY_STARTED]);
            }

            // O que esta gravado agora, e nao o que se leu antes do claim.
            // Numa copia: se a transacao se desfizer, o modelo de quem chamou
            // fica como estava.
            $campaign = Newsletter::query()->findOrFail($newsletter->id);

            // Pelo tipo gravado: so o aviso de servico nao espera.
            if ($this->anotherIsSending($campaign)) {
                throw ValidationException::withMessages(['newsletter' => self::ANOTHER_SENDING]);
            }
            $type = $campaign->campaignType();
            $campaign->segment = CampaignSegment::clean($type, $campaign->segment);
            // A lingua da campanha (escolha do dono, sem o interruptor): sem ela,
            // a de omissao e as linhas sem lingua, como sempre. Uma que a loja
            // ja nao tem desenha-se sem o prefixo (os links dariam 404).
            $locale = CampaignLanguage::renderable($campaign);
            $rendered = $this->renderer->render($campaign, $locale);

            $row = [
                'family' => CampaignType::family($type),
                'kind' => CampaignType::kind($type),
                'topic' => CampaignType::topic($type),
                'source_type' => OutboundEmail::SOURCE_NEWSLETTER,
                'source_id' => $campaign->id,
                'locale' => $locale,
                'status' => OutboundEmail::STATUS_QUEUED,
                'attempts' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            $recipients = 0;

            if ($campaign->hasAbTest()) {
                $recipients = $this->insertAbTestRows($campaign, $row, $now);
            } else {
                $this->audience->recipients($campaign)
                    ->chunk(500)
                    ->each(function (LazyCollection $chunk) use ($row, &$recipients): void {
                        OutboundEmail::query()->insert($chunk->map(fn (array $recipient): array => [
                            ...$row,
                            'email' => $recipient['email'],
                            'newsletter_subscription_id' => $recipient['subscription_id'],
                        ])->values()->all());

                        $recipients += $chunk->count();
                    });
            }

            // Ninguem a quem enviar: desfaz-se tudo (o claim incluido).
            if ($recipients === 0) {
                throw ValidationException::withMessages(['newsletter' => self::NO_RECIPIENTS]);
            }

            $campaign->forceFill([
                'status' => Newsletter::STATUS_SENDING,
                'html' => $rendered['html'],
                'text' => $rendered['text'],
                'recipients_count' => $recipients,
                'sent_count' => 0,
                'failed_count' => 0,
                'unknown_count' => 0,
                'started_at' => $now,
                'finished_at' => null,
            ])->save();
        });

        $newsletter->refresh();
    }

    /**
     * As linhas de um teste A/B (`AbTest`): os destinatarios baralham-se pelo
     * id da campanha e o grupo do teste sai ja, metade com cada assunto (a
     * `variant`); as restantes ficam sem variante e so podem sair a partir de
     * arranque + `ab_wait_hours` (`next_attempt_at`), e depois de haver
     * vencedor (`sendBatch`). Os mesmos blocos de 500 insercoes do envio
     * normal: nunca uma consulta por pessoa. Devolve quantas linhas escreveu
     * (0 se ninguem recebe); gente a menos para o teste desfaz tudo.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws ValidationException
     */
    private function insertAbTestRows(Newsletter $campaign, array $row, CarbonImmutable $now): int
    {
        $people = array_values($this->audience->recipients($campaign)->all());

        if ($people === []) {
            return 0;
        }

        // Com a medicao desligada entretanto, ou gente a menos: nada sai.
        $this->abTest->ensureReady($campaign, count($people));

        $restFrom = $now->addHours($this->abTest->waitHours($campaign));

        foreach (array_chunk($this->abTest->assign($campaign, $people), 500) as $chunk) {
            OutboundEmail::query()->insert(array_map(fn (array $item): array => [
                ...$row,
                'email' => $item['recipient']['email'],
                'newsletter_subscription_id' => $item['recipient']['subscription_id'],
                'variant' => $item['variant'],
                'next_attempt_at' => $item['variant'] === null ? $restFrom : null,
            ], $chunk));
        }

        return count($people);
    }

    /**
     * Uma corrida do scheduler. Nunca lanca por causa de um email.
     *
     * Trata uma campanha por corrida: um aviso de servico a sair primeiro
     * (pode ter arrancado com outra a meio), senao a mais antiga. Cada uma
     * acaba e conta so as suas linhas (`finishIfDone`, pelo `source_id`).
     *
     * Manda ate `$limit` emails (null: `newsletter.per_minute`; 0: so marca os
     * `unknown` e fecha a newsletter que ja acabou) e devolve quantas linhas
     * tratou.
     */
    public function sendBatch(?int $limit = null): int
    {
        $this->delivery->markStaleAsUnknown();

        // Os testes A/B cuja espera acabou decidem o vencedor, antes de se
        // escolher o que sai (so decide uma corrida: `AbTest::decide`).
        $this->abTest->decideDue(CarbonImmutable::now());

        $newsletter = Newsletter::query()
            ->where('status', Newsletter::STATUS_SENDING)
            ->orderByRaw('case when type = ? then 0 else 1 end', [CampaignType::SERVICE])
            ->oldest('id')
            ->first();

        if ($newsletter === null) {
            return 0;
        }

        $limit = $limit === null ? max(1, (int) config('newsletter.per_minute')) : max(0, $limit);
        $handled = 0;

        if ($limit > 0) {
            // As que esperam (horas de silencio, limite diario) ficam de fora
            // ate chegar a hora delas.
            $ids = $newsletter->deliveries()
                ->where('status', OutboundEmail::STATUS_QUEUED)
                ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                // Num teste A/B sem vencedor, as linhas do resto (sem variante)
                // adiam-se: nem saltam, nem saem com o assunto A.
                ->when($newsletter->hasAbTest() && $newsletter->ab_decided_at === null, fn ($query) => $query->whereNotNull('variant'))
                ->orderBy('id')
                ->limit($limit)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id);

            // Para numa recusa temporaria (o servidor em baixo ou no limite)
            // ou em erros a montar a mensagem seguidos: os outros esperam
            // pelo proximo minuto.
            $handled = $this->delivery->deliverAll(
                $ids,
                fn (OutboundEmail $row): ?string => $this->stoppedReason($newsletter) ?? $this->skipReason($row),
                fn (OutboundEmail $row): NewsletterMail => $this->mailFor($newsletter, $row),
                'Newsletter',
            );
        }

        $this->finishIfDone($newsletter);

        return $handled;
    }

    /**
     * Repoe as linhas `failed` (e so essas: as `unknown` podem ter saido).
     * Uma newsletter que ja tinha acabado volta a sair.
     *
     * @throws ValidationException
     */
    public function retryFailed(Newsletter $newsletter): int
    {
        // Uma parada a meio (cancelada) nao volta a sair.
        if (! in_array($newsletter->status, [Newsletter::STATUS_SENDING, Newsletter::STATUS_SENT], true)) {
            throw ValidationException::withMessages(['newsletter' => self::STOPPED_NO_RETRY]);
        }

        return DB::transaction(function () use ($newsletter): int {
            if ($this->anotherIsSending($newsletter)) {
                throw ValidationException::withMessages(['newsletter' => self::ANOTHER_SENDING]);
            }

            $requeued = $newsletter->deliveries()
                ->where('status', OutboundEmail::STATUS_FAILED)
                ->update([
                    'status' => OutboundEmail::STATUS_QUEUED,
                    'attempts' => 0,
                    'reserved_at' => null,
                    'updated_at' => now(),
                ]);

            // Pela BD e nao pelo modelo: o envio pode ter acabado depois de
            // o modelo ser lido. Se ainda esta a sair, o fim (finishIfDone)
            // ve as linhas repostas e nao acaba.
            if ($requeued > 0) {
                Newsletter::query()
                    ->whereKey($newsletter->id)
                    ->where('status', Newsletter::STATUS_SENT)
                    ->update([
                        'status' => Newsletter::STATUS_SENDING,
                        'finished_at' => null,
                        'updated_at' => now(),
                    ]);
            }

            $newsletter->refresh();

            return $requeued;
        });
    }

    /**
     * O aviso do "1 email por mes": so a newsletter (o tipo `newsletter`, o
     * resumo mensal) o promete. Dias inteiros desde que arrancou a ultima
     * outra newsletter, se foram menos de `newsletter.warn_days`; senao (ou
     * noutro tipo, ou se nunca saiu nenhuma) null.
     */
    public function monthlyWarning(Newsletter $newsletter): ?int
    {
        if ($newsletter->campaignType() !== CampaignType::NEWSLETTER) {
            return null;
        }

        $last = Newsletter::query()
            ->whereKeyNot($newsletter->id)
            ->where(fn ($query) => $query->whereNull('type')->orWhere('type', CampaignType::NEWSLETTER))
            ->where('status', '!=', Newsletter::STATUS_DRAFT)
            ->whereNotNull('started_at')
            ->latest('started_at')
            ->value('started_at');

        if ($last === null) {
            return null;
        }

        $days = (int) CarbonImmutable::parse($last)->diffInDays(CarbonImmutable::now());

        return $days < (int) config('newsletter.warn_days') ? $days : null;
    }

    /** O aviso do `monthlyWarning`, em palavras (o backoffice e o MCP). */
    public static function monthlyWarningMessage(int $days): string
    {
        return 'A caixa promete 1 email por mês; a última saiu há '.($days === 1 ? '1 dia' : "{$days} dias").'.';
    }

    /**
     * O que so quem manda sabe, depois do gate, pela familia da linha:
     * - marketing: a inscricao da linha (sem ela nao ha link para sair);
     * - cliente: uma conta com este email, que da o link para sair das
     *   ofertas (`OptOutLink`);
     * - transacional (o aviso de servico): ainda uma encomenda aberta com
     *   este email (`CampaignAudience::openOrders`).
     * Outra familia nunca sai daqui.
     */
    private function skipReason(OutboundEmail $row): ?string
    {
        return match ($row->family) {
            EmailFamily::MARKETING => $row->subscription === null ? GateDecision::REASON_NO_CONSENT : null,
            EmailFamily::CUSTOMER => OptOutLink::for(EmailFamily::CUSTOMER, $row->email) === null ? GateDecision::REASON_NO_BASE : null,
            EmailFamily::TRANSACTIONAL => $this->hasOpenOrder($row->email) ? null : GateDecision::REASON_NO_LONGER_APPLIES,
            default => GateDecision::REASON_NO_BASE,
        };
    }

    private function hasOpenOrder(string $email): bool
    {
        $normalized = PromoCode::normalizeEmail($email);

        return $normalized !== null && CampaignAudience::openOrders()
            ->whereRaw(Purchases::emailExpression().' = ?', [$normalized])
            ->exists();
    }

    /**
     * O email desta linha: o html e o texto congelados, na lingua da campanha
     * (a da linha; as de antes desta fase nao a tem e herdam a da campanha).
     * Os links de sair e de preferencias levam o prefixo dessa lingua; o
     * `List-Unsubscribe` nunca (`OptOutLink::headers`).
     */
    private function mailFor(Newsletter $newsletter, OutboundEmail $row): NewsletterMail
    {
        // Uma lingua que a loja entretanto desligou fica sem prefixo nos links.
        $locale = CampaignLanguage::offered(CampaignLanguage::clean($row->locale)) ?? CampaignLanguage::renderable($newsletter);

        $mail = new NewsletterMail(
            // Num teste A/B, o da variante da linha (ou o do vencedor, no resto).
            $this->abTest->subjectFor($newsletter, $row),
            (string) $newsletter->preheader,
            (string) $newsletter->html,
            (string) $newsletter->text,
            // Os links so dizem por onde sair; o email vai para o
            // endereco congelado na linha, o que o gate verificou.
            $this->optOutUrl($row, $locale),
            $row->family === EmailFamily::MARKETING ? $this->subscriptions->preferencesUrl($this->subscriptionOf($row), $locale) : null,
            (string) $row->family,
            (string) $row->kind,
        );

        // A caixa de saida le a lingua do email para a versao do template.
        return $locale === null ? $mail : $mail->locale($locale);
    }

    /**
     * O link para sair: o da inscricao da linha (marketing), o das ofertas
     * (cliente), nenhum (transacional). Quem devia ter e nao tem nao sai
     * (lanca, sem o email na mensagem).
     */
    private function optOutUrl(OutboundEmail $row, ?string $locale = null): ?string
    {
        return match ($row->family) {
            EmailFamily::MARKETING => $this->subscriptions->unsubscribeUrl($this->subscriptionOf($row), $locale),
            EmailFamily::CUSTOMER => OptOutLink::for(EmailFamily::CUSTOMER, $row->email, $locale)
                ?? throw new RuntimeException("A linha #{$row->id} ja nao tem para onde sair."),
            default => null,
        };
    }

    private function subscriptionOf(OutboundEmail $row): NewsletterSubscription
    {
        return $row->subscription ?? throw new LogicException('Linha da newsletter sem inscricao.');
    }

    /**
     * Em producao, so por um servidor de email a serio, e um de cada vez.
     * E global: com ele inapto, nenhuma campanha arranca (o
     * `CampaignScheduler` pergunta antes de tentar).
     *
     * @throws ValidationException
     */
    public function ensureMailerSendsOnce(): void
    {
        if (! $this->delivery->mailerSendsOnce()) {
            throw ValidationException::withMessages(['send' => sprintf(self::MAILER_UNFIT, (string) config('mail.default'))]);
        }
    }

    /**
     * Outra campanha a sair. O aviso de servico nunca espera (um atraso nas
     * encomendas nao fica atras de uma promocao); as outras esperam por
     * qualquer uma, o aviso incluido.
     */
    private function anotherIsSending(Newsletter $newsletter): bool
    {
        if ($newsletter->campaignType() === CampaignType::SERVICE) {
            return false;
        }

        return Newsletter::query()
            ->whereKeyNot($newsletter->id)
            ->where('status', Newsletter::STATUS_SENDING)
            ->exists();
    }

    /**
     * Acaba numa so instrucao, condicionada: so passa a `sent` se ainda esta
     * a sair e nao ha linhas por enviar. Um "Tentar outra vez os falhados"
     * a meio nunca deixa linhas na fila de uma newsletter acabada.
     */
    private function finishIfDone(Newsletter $newsletter): void
    {
        $finished = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where('status', Newsletter::STATUS_SENDING)
            ->whereNotExists(fn ($query) => $query
                ->selectRaw('1')
                ->from('outbound_emails')
                ->where('outbound_emails.source_type', OutboundEmail::SOURCE_NEWSLETTER)
                ->where('outbound_emails.source_id', $newsletter->id)
                ->whereIn('outbound_emails.status', [OutboundEmail::STATUS_QUEUED, OutboundEmail::STATUS_SENDING]))
            ->update([
                'status' => Newsletter::STATUS_SENT,
                'finished_at' => now(),
                'updated_at' => now(),
            ]);

        if ($finished !== 1) {
            return;
        }

        $counts = $newsletter->deliveryCounts();

        // Se entretanto um "Tentar outra vez os falhados" a pos de novo a
        // sair, os numeros e o aviso ficam para quando acabar a serio.
        $counted = Newsletter::query()
            ->whereKey($newsletter->id)
            ->where('status', Newsletter::STATUS_SENT)
            ->update([
                'sent_count' => $counts['sent'],
                'failed_count' => $counts['failed'],
                'unknown_count' => $counts['unknown'],
            ]);

        if ($counted === 1) {
            $this->alerts->newsletterFinished($newsletter->subject, $counts['sent'], $counts['failed'], $counts['unknown']);
        }
    }
}
