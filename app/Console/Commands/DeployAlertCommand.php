<?php

namespace App\Console\Commands;

use App\Alerts\AlertChannel;
use App\Alerts\AlertSender;
use App\Alerts\DiscordMessage;
use Illuminate\Console\Command;

/**
 * Avisa o #sistema de um deploy, a pedido do Jenkins (ver discord() no
 * Jenkinsfile): assim basta o webhook do backoffice, sem credencial la.
 *
 * Sem fila, porque o worker esta parado a meio do deploy. O codigo de saida
 * so e zero se o Discord aceitou: e por ele que o Jenkins sabe se tem de usar
 * a credencial de reserva.
 */
class DeployAlertCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'alerts:deploy
        {file : Ficheiro com a mensagem (php://stdin serve): a primeira linha e o titulo, o resto a descricao}
        {--level=info : info, success, warning ou danger}';

    /**
     * @var string
     */
    protected $description = 'Avisa o #sistema do Discord de um deploy (chamado pelo Jenkins)';

    public function handle(AlertSender $sender): int
    {
        $file = $this->argument('file');
        $level = $this->option('level');

        if (! is_string($file) || ! is_string($level)) {
            return self::INVALID;
        }

        [$title, $description] = array_pad(explode("\n", trim((string) file_get_contents($file)), 2), 2, '');

        if ($title === '') {
            $this->components->error('Mensagem vazia: nada foi enviado.');

            return self::FAILURE;
        }

        if (AlertChannel::webhook(AlertChannel::SYSTEM) === null) {
            $this->components->warn('#sistema sem webhook (Definições → Alertas): a app não avisou.');

            return self::FAILURE;
        }

        if (! $sender->sendNow(AlertChannel::SYSTEM, DiscordMessage::make($title, $level)->description($description))) {
            $this->components->error('O Discord não aceitou o aviso.');

            return self::FAILURE;
        }

        $this->components->info('Aviso enviado para o #sistema.');

        return self::SUCCESS;
    }
}
