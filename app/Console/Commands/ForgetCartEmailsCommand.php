<?php

namespace App\Console\Commands;

use App\Shop\CartEmail;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/**
 * Apaga o email dos carrinhos com mais de 30 dias (CartEmail::EMAIL_DAYS). So
 * serve para o lembrete e para a confirmacao; depois disso e dado pessoal a
 * mais. A prova do consentimento fica (3 anos).
 */
class ForgetCartEmailsCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'carts:forget-emails';

    /**
     * @var string
     */
    protected $description = 'Apaga o email dos carrinhos antigos (RGPD)';

    public function handle(CartEmail $emails): int
    {
        $cleared = $emails->expire(CarbonImmutable::now());

        $this->info("Email apagado em {$cleared} carrinho(s).");

        return self::SUCCESS;
    }
}
