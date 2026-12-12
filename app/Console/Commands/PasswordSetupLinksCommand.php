<?php

namespace App\Console\Commands;

use App\Customers\CustomerLoginLinks;
use App\Models\CustomerLoginToken;
use App\Models\CustomerRegistration;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/**
 * Uma so vez, depois do deploy das palavras-passe: quem criou conta pelo link
 * de entrada (o email provado desde `--since`) nao tem palavra-passe que saiba,
 * e recebe um link de 7 dias para a escolher. Ficam de fora quem entra pelo
 * Google, quem ja se registou com palavra-passe (o registo novo), quem ja tem
 * um destes links por usar (correr duas vezes nao manda duas), a equipa e as
 * contas desativadas. Sem `--send` so conta; o output nunca leva emails.
 */
class PasswordSetupLinksCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'customers:password-setup-links {--since= : Data (AAAA-MM-DD) a partir da qual o email foi provado} {--send : Envia mesmo; sem isto so conta}';

    /**
     * @var string
     */
    protected $description = 'Manda a quem criou conta pelo link de entrada um link de 7 dias para escolher a palavra-passe';

    public function handle(CustomerLoginLinks $links): int
    {
        $since = $this->since();

        if ($since === null) {
            $this->error('Indica a data com --since=AAAA-MM-DD.');

            return self::FAILURE;
        }

        $send = (bool) $this->option('send');
        $count = 0;

        foreach ($this->eligible($since)->lazyById() as $user) {
            if (! $send) {
                $count++;

                continue;
            }

            if ($links->sendSetup($user)) {
                $count++;
            }
        }

        $this->info($send ? "Enviados: {$count}." : "Simulacao: receberiam {$count}. Corre com --send para enviar.");

        return self::SUCCESS;
    }

    private function since(): ?CarbonImmutable
    {
        $value = $this->option('since');

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));
        } catch (Throwable) {
            return null;
        }

        return $date instanceof CarbonImmutable && $date->format('Y-m-d') === $value ? $date : null;
    }

    /** @return Builder<User> */
    private function eligible(CarbonImmutable $since): Builder
    {
        return User::query()
            ->whereNotNull('email_verified_at')
            ->where('email_verified_at', '>=', $since)
            ->whereNull('google_id')
            ->whereNull('disabled_at')
            ->where('is_admin', false)
            ->whereNull('staff_role')
            ->whereNotIn('email', CustomerRegistration::query()->whereNotNull('used_at')->select('email'))
            ->whereNotIn('email', CustomerLoginToken::query()
                ->whereNull('used_at')
                ->where('expires_at', '>', now()->addDay())
                ->select('email'));
    }
}
