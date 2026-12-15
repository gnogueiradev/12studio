<?php

namespace App\Automations;

use App\Email\GateDecision;
use App\Email\Locale\MailLocale;
use App\Email\Suppressions;
use App\Models\Automation as AutomationState;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Checkout;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\StockAlert;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * As automacoes: a lista (no codigo), o estado (na tabela `automations`) e o
 * agendamento. Antes um email perdido do que um repetido: cada (automacao,
 * sujeito, passo) da uma so corrida, pelo indice unico de
 * `automation_runs`, corra o varrimento as vezes que correr.
 */
#[Singleton]
class Automations
{
    /**
     * As classes das automacoes, pela ordem do backoffice. Cada tarefa da
     * Fase 3 acrescenta a sua.
     *
     * @var list<class-string<Automation>>
     */
    public const AUTOMATIONS = [
        RepeatOfferAutomation::class,
        MultibancoExpiringAutomation::class,
        AbandonedPaymentAutomation::class,
        AbandonedCartAutomation::class,
        BrowseAbandonmentAutomation::class,
        CareTipsAutomation::class,
        ReviewRequestAutomation::class,
        WinBackAutomation::class,
        FirstOrderAnniversaryAutomation::class,
        OrderInProductionAutomation::class,
        OrderCancelledAutomation::class,
        OrderRefundedAutomation::class,
        BackInStockAutomation::class,
        NewsletterWelcomeAutomation::class,
    ];

    /** @var array<string, Automation>|null */
    private ?array $automations = null;

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * Todas, pela chave.
     *
     * @return array<string, Automation>
     */
    public function all(): array
    {
        if ($this->automations === null) {
            $this->automations = [];

            foreach ($this->classes() as $class) {
                $this->add(app($class));
            }
        }

        return $this->automations;
    }

    /** So para os testes: junta uma automacao a lista do codigo. */
    public function register(Automation $automation): void
    {
        $this->all();
        $this->add($automation);
    }

    /** @throws InvalidArgumentException uma chave fora da lista */
    public function get(string $key): Automation
    {
        return $this->all()[$key] ?? throw new InvalidArgumentException("Automacao desconhecida: {$key}.");
    }

    /** Pelo interruptor proprio, se a automacao o tiver; senao, pela tabela. */
    public function enabled(string $key): bool
    {
        $external = $this->get($key)->externalEnabled();

        if ($external !== null) {
            return $external;
        }

        return AutomationState::query()->where('key', $key)->whereNotNull('enabled_at')->exists();
    }

    /**
     * Liga. Numa automacao ja ligada nao escreve nada (nem quem nem quando
     * mudam). Devolve se mudou.
     */
    public function enable(string $key, ?User $by): bool
    {
        return $this->toggle($key, true, $by);
    }

    /** Desliga. Numa automacao ja desligada nao escreve nada. Devolve se mudou. */
    public function disable(string $key, ?User $by): bool
    {
        return $this->toggle($key, false, $by);
    }

    /**
     * As definicoes gravadas (vazio sem nenhuma). Quem as usa valida-as ao
     * gravar.
     *
     * @return array<string, mixed>
     */
    public function settings(string $key): array
    {
        $this->get($key);

        return AutomationState::query()->where('key', $key)->value('settings') ?? [];
    }

    /** @param  array<string, mixed>  $settings */
    public function saveSettings(string $key, array $settings): void
    {
        $this->get($key);

        $state = AutomationState::query()->firstOrNew(['key' => $key]);
        $state->settings = $settings;
        $state->save();
    }

    /**
     * Quantos emails saem se se ligar agora: os candidatos com familia que
     * ainda nao tem corrida, sem os enderecos apagados (o `schedule` salta-os).
     * Nao escreve nada, nem olha para o interruptor.
     */
    public function dueCount(string $key, CarbonImmutable $now): int
    {
        $count = 0;

        foreach ($this->get($key)->due($now) as $candidate) {
            if ($candidate->sends() && ! $this->hasRun($key, $candidate) && ! $this->suppressions->erased($candidate->email)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * O `dueCount` para mostrar: se a contagem rebentar, vai ao relatorio de
     * erros (sem a excecao original, que pode trazer um email) e devolve
     * null, para que uma automacao nao deite abaixo a lista inteira.
     */
    public function tryDueCount(string $key, CarbonImmutable $now): ?int
    {
        $this->get($key);

        try {
            return $this->dueCount($key, $now);
        } catch (Throwable $exception) {
            report(new RuntimeException("Automacao {$key}: a contagem do que sai falhou: ".class_basename($exception)));

            return null;
        }
    }

    /**
     * O varrimento: agenda os candidatos das automacoes ligadas. Devolve,
     * por chave (so as ligadas), quantos emails agendou.
     *
     * Uma automacao que rebente (o `due()`, o interruptor) vai ao relatorio
     * de erros, so com a chave e a classe, conta 0, e as outras seguem.
     *
     * @return array<string, int>
     */
    public function scan(CarbonImmutable $now): array
    {
        $scheduled = [];

        foreach (array_keys($this->all()) as $key) {
            try {
                if ($this->enabled($key)) {
                    $scheduled[$key] = $this->scanOne($key, $now);
                }
            } catch (Throwable $exception) {
                // A excecao original pode trazer um email (a BD).
                report(new RuntimeException("Automacao {$key}: o varrimento falhou: ".class_basename($exception)));

                $scheduled[$key] = 0;
            }
        }

        return $scheduled;
    }

    /**
     * O varrimento de uma so automacao (o `offers:send`): quantos emails
     * agendou, 0 se estiver desligada. Um candidato que falhe vai ao
     * relatorio de erros (sem o email) e os outros seguem.
     */
    public function scanOne(string $key, CarbonImmutable $now): int
    {
        $automation = $this->get($key);

        if (! $this->enabled($key)) {
            return 0;
        }

        $scheduled = 0;

        foreach ($automation->due($now) as $candidate) {
            try {
                $run = $this->schedule($automation, $candidate);
            } catch (Throwable $exception) {
                // A excecao original pode trazer o email (a BD, um
                // Mailable): o relatorio de erros vai para o Discord.
                report(new RuntimeException("Automacao {$key}: o {$candidate->subjectType} #{$candidate->subjectId} (passo {$candidate->step}) nao se agendou: ".class_basename($exception)));

                continue;
            }

            if ($run !== null && $run->skip_reason === null) {
                $scheduled++;
            }
        }

        return $scheduled;
    }

    /**
     * Agenda um candidato, so com a automacao ligada. Numa transacao: a
     * corrida (`insertOrIgnore`: se ja existia, nao faz nada e devolve null)
     * e, com familia, o `scheduled()` da automacao e a linha `queued` da
     * caixa de saida. Sem familia, a corrida fica com o motivo e sem email.
     *
     * Um endereco apagado (RGPD) nao se agenda: nem corrida nem linha, que
     * voltavam a guardar o email que o apagamento so deixou em hash. Sem
     * isto, um sujeito ainda na janela do `due()` voltava no varrimento
     * seguinte, e num transacional (a erasure nao o bloqueia no gate) o
     * email repetia-se.
     */
    public function schedule(Automation $automation, AutomationCandidate $candidate): ?AutomationRun
    {
        $key = $automation->key();

        if (! $this->enabled($key) || $this->suppressions->erased($candidate->email)) {
            return null;
        }

        return DB::transaction(function () use ($automation, $candidate, $key): ?AutomationRun {
            $now = now();
            $identity = [
                'automation' => $key,
                'subject_type' => $candidate->subjectType,
                'subject_id' => $candidate->subjectId,
                'step' => $candidate->step,
            ];

            $inserted = AutomationRun::query()->insertOrIgnore([
                ...$identity,
                'email' => $candidate->email,
                'family' => $candidate->family,
                'skip_reason' => $candidate->sends() ? null : ($candidate->skipReason ?? GateDecision::REASON_NO_BASE),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted !== 1) {
                return null;
            }

            $run = AutomationRun::query()->where($identity)->sole();

            if ($run->skip_reason !== null || $run->family === null) {
                return $run;
            }

            $automation->scheduled($run);

            OutboundEmail::query()->create([
                'email' => $run->email,
                'family' => $run->family,
                'kind' => $automation->templateKey($run->step),
                'topic' => $automation->topicFor($run->family),
                'source_type' => OutboundEmail::SOURCE_AUTOMATION,
                'source_id' => $run->id,
                'automation_run_id' => $run->id,
                'locale' => $this->localeOf($candidate),
                'status' => OutboundEmail::STATUS_QUEUED,
                'attempts' => 0,
                'next_attempt_at' => $candidate->runAt,
            ]);

            return $run;
        });
    }

    /**
     * A lingua guardada do sujeito (a do `MailLocale`, que pode faltar). Grava-se
     * tal e qual, mesmo com o interruptor desligado: quem decide se sai nela e o
     * `AutomationSender`, na hora de sair, com o interruptor e as linguas que a
     * loja tiver entao.
     */
    private function localeOf(AutomationCandidate $candidate): ?string
    {
        $id = $candidate->subjectId;

        return match ($candidate->subjectType) {
            'cart' => $this->cartLocale($id),
            'checkout' => ($checkout = Checkout::query()->find($id)) === null ? null : MailLocale::forCheckout($checkout),
            'order' => ($order = Order::query()->find($id)) === null ? null : MailLocale::forOrder($order),
            'user' => ($user = User::query()->find($id)) === null ? null : MailLocale::forUser($user),
            NewsletterWelcomeAutomation::SUBJECT => ($subscription = NewsletterSubscription::query()->find($id)) === null ? null : MailLocale::forSubscription($subscription),
            BackInStockAutomation::SUBJECT => MailLocale::storable(StockAlert::query()->whereKey($id)->value('locale')),
            default => null,
        };
    }

    /**
     * A lingua de um carrinho: a da conta do cliente; num visitante, a do
     * consentimento (sem ele, a de omissao, que e `null`).
     */
    private function cartLocale(int $id): ?string
    {
        $cart = Cart::query()->with(['user', 'reminderConsent'])->find($id);

        if ($cart === null) {
            return null;
        }

        if ($cart->user !== null) {
            return MailLocale::forUser($cart->user);
        }

        return MailLocale::storable($cart->reminderConsent?->locale);
    }

    /**
     * Os numeros das corridas desde `$since`: os emails agendados, quantos
     * sairam, quantos esperam (na fila ou a sair) e os que nao sairam, por
     * motivo (os da caixa de saida e os das corridas sem email).
     *
     * @return array{scheduled: int, sent: int, waiting: int, skipped: array<string, int>}
     */
    public function stats(string $key, CarbonImmutable $since): array
    {
        $this->get($key);

        $runs = AutomationRun::query()->where('automation', $key)->where('created_at', '>=', $since);

        $statuses = OutboundEmail::query()
            ->whereIn('automation_run_id', (clone $runs)->select('id'))
            ->selectRaw('status, skip_reason, count(*) as total')
            ->groupBy('status', 'skip_reason')
            ->get();

        $skipped = [];
        $scheduled = $sent = $waiting = 0;

        foreach ($statuses as $line) {
            $total = (int) $line->getAttribute('total');
            $scheduled += $total;

            match ($line->status) {
                OutboundEmail::STATUS_SENT => $sent += $total,
                OutboundEmail::STATUS_QUEUED, OutboundEmail::STATUS_SENDING => $waiting += $total,
                OutboundEmail::STATUS_SKIPPED => $skipped[(string) $line->skip_reason] = ($skipped[(string) $line->skip_reason] ?? 0) + $total,
                default => null,
            };
        }

        $withoutEmail = (clone $runs)
            ->whereNotNull('skip_reason')
            ->selectRaw('skip_reason, count(*) as total')
            ->groupBy('skip_reason')
            ->pluck('total', 'skip_reason');

        foreach ($withoutEmail as $reason => $total) {
            $skipped[(string) $reason] = ($skipped[(string) $reason] ?? 0) + (int) $total;
        }

        return ['scheduled' => $scheduled, 'sent' => $sent, 'waiting' => $waiting, 'skipped' => $skipped];
    }

    /**
     * A lista do codigo, pelo tipo declarado da constante (o PHPStan nao
     * estreita a lista ao valor de hoje, que cresce com cada tarefa).
     *
     * @return list<class-string<Automation>>
     */
    private function classes(): array
    {
        return self::AUTOMATIONS;
    }

    private function add(Automation $automation): void
    {
        $this->automations[$automation->key()] = $automation;
    }

    private function hasRun(string $key, AutomationCandidate $candidate): bool
    {
        return AutomationRun::query()
            ->where('automation', $key)
            ->where('subject_type', $candidate->subjectType)
            ->where('subject_id', $candidate->subjectId)
            ->where('step', $candidate->step)
            ->exists();
    }

    private function toggle(string $key, bool $on, ?User $by): bool
    {
        $automation = $this->get($key);

        if ($this->enabled($key) === $on) {
            return false;
        }

        if ($automation->externalEnabled() !== null) {
            $automation->setExternalEnabled($on);
        } else {
            $state = AutomationState::query()->firstOrNew(['key' => $key]);
            $state->enabled_at = $on ? now() : null;
            $state->enabled_by = $by?->id;
            $state->save();
        }

        Log::info($on ? 'Automacao ligada.' : 'Automacao desligada.', [
            'automation' => $key,
            'user_id' => $by?->id,
        ]);

        return true;
    }
}
