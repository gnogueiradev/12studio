<?php

namespace Tests\Feature\Automations;

use App\Automations\Automation;
use App\Automations\AutomationCandidate;
use App\Models\AutomationRun;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Mail\Mailable;
use Tests\Feature\Email\OutboxTestMail;
use Throwable;

/**
 * Uma automacao de teste: os candidatos, o `scheduled()` e o `stillApplies`
 * sao o que o teste quiser. Regista-se com `Automations::register`.
 */
class TestAutomation extends Automation
{
    public const KEY = 'teste';

    /** @var list<AutomationCandidate> */
    public array $candidates = [];

    /** null: o estado vive na tabela `automations`. */
    public ?bool $external = null;

    /** @var (Closure(AutomationRun): void)|null */
    public ?Closure $onScheduled = null;

    /** @var (Closure(AutomationRun): bool)|null */
    public ?Closure $applies = null;

    /** @var (Closure(AutomationRun): Mailable)|null */
    public ?Closure $makeMail = null;

    /** O que o `due()` lanca, se o teste quiser. */
    public ?Throwable $dueFails = null;

    /** @var list<int> as corridas que passaram pelo `scheduled()` */
    public array $scheduledRuns = [];

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Automação de teste';
    }

    public function description(): string
    {
        return 'Só existe nos testes.';
    }

    public function templateKeys(): array
    {
        return ['outbox_test'];
    }

    public function due(CarbonImmutable $now): iterable
    {
        if ($this->dueFails !== null) {
            throw $this->dueFails;
        }

        return $this->candidates;
    }

    public function scheduled(AutomationRun $run): void
    {
        $this->scheduledRuns[] = $run->id;

        if ($this->onScheduled !== null) {
            ($this->onScheduled)($run);
        }
    }

    public function stillApplies(AutomationRun $run): bool
    {
        return $this->applies === null ? true : ($this->applies)($run);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        if ($this->makeMail !== null) {
            return ($this->makeMail)($run);
        }

        return new OutboxTestMail;
    }

    public function externalEnabled(): ?bool
    {
        return $this->external;
    }

    public function setExternalEnabled(bool $on): void
    {
        if ($this->external === null) {
            parent::setExternalEnabled($on);
        }

        $this->external = $on;
    }
}
