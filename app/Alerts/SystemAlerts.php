<?php

namespace App\Alerts;

use App\Jobs\SendDiscordAlert;
use App\Models\AlertState;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * #sistema: o que parte e o que para.
 *
 * Os avisos daqui saem pelo sendNow (sem fila) sempre que a fila ou a BD
 * podem ser a causa do problema, e nenhum metodo lanca excecoes nem chama
 * report(): varios correm DENTRO do report() do Laravel, e reportar aqui era
 * um ciclo.
 */
class SystemAlerts
{
    /** Onde o scheduler bate a cada minuto (storage/ e persistente). */
    private const HEARTBEAT_FILE = 'framework/scheduler-heartbeat';

    public function __construct(
        private AlertSender $sender,
    ) {}

    /**
     * Excecao reportada. A mesma (classe + ficheiro + linha) avisa uma vez
     * por janela; as repeticoes contam, e o aviso seguinte diz quantas houve.
     */
    public function exception(Throwable $exception): void
    {
        try {
            if (AlertChannel::webhook(AlertChannel::SYSTEM) === null) {
                return;
            }

            $fingerprint = sha1($exception::class.'|'.$exception->getFile().'|'.$exception->getLine());
            $window = now()->addMinutes((int) config('alerts.error_window_minutes', 10));

            if (! Cache::add("alerts:error:{$fingerprint}", true, $window)) {
                Cache::increment("alerts:error-count:{$fingerprint}");

                return;
            }

            $repeated = (int) Cache::pull("alerts:error-count:{$fingerprint}", 0);

            $this->sender->sendNow(AlertChannel::SYSTEM, DiscordMessage::make('💥 Erro — '.class_basename($exception), DiscordMessage::DANGER)
                ->description($this->message($exception))
                ->field('Onde', Str::after($exception->getFile(), base_path().DIRECTORY_SEPARATOR).':'.$exception->getLine(), inline: false)
                ->field('Pedido', $this->requestLabel(), inline: false)
                ->field('Conta', $this->staffLabel())
                ->field('Repetições desde o último aviso', $repeated > 0 ? (string) $repeated : null));
        } catch (Throwable) {
            // Nada: estamos dentro do report().
        }
    }

    /**
     * A mensagem do erro, sem dados de clientes: o Discord e um terceiro fora
     * da UE, sem contrato de tratamento de dados. Um erro da base de dados
     * traz a consulta com os valores preenchidos (emails, nomes, moradas):
     * vai so o erro do motor e a consulta com os `?`. Nos outros, um email no
     * texto (um SMTP que recusou um destinatario) passa a [email]. O log do
     * servidor continua com tudo.
     */
    private function message(Throwable $exception): string
    {
        // Um SMTP que recusa ("550 5.1.1 <x@y>: User unknown") traz quase
        // sempre o email do destinatario, e nem sempre no formato que o
        // scrub apanha: dessas vai so a classe e o codigo.
        if ($exception instanceof TransportExceptionInterface) {
            return 'Erro do servidor de email: '.$exception::class.', código '.$exception->getCode().'. A mensagem fica de fora (traz o email do destinatário).';
        }

        // Tambem embrulhado noutro (o erro de uma view copia a mensagem do
        // de dentro, com a consulta e os valores).
        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof QueryException) {
                return $this->scrub(($cause->getPrevious()?->getMessage() ?? 'Erro na base de dados').' · SQL: '.$cause->getSql());
            }
        }

        return $this->scrub($exception->getMessage());
    }

    /**
     * Texto livre a caminho do Discord (a saida de um comando, o que a Etsy
     * disse): o que vier de uma consulta perde os valores, e os emails passam
     * a [email]. Cortado antes, para as expressoes nao correrem sobre
     * megabytes de saida.
     */
    private function scrub(string $text): string
    {
        $text = Str::limit($text, 20000, '');
        // "(Connection: sqlite, SQL: insert ... values (ana@…, Ana Silva))" —
        // o formato da mensagem de um QueryException.
        $text = (string) preg_replace('/(\(Connection: [^\n]*?, SQL: )[^\n]*/', '$1…)', $text);
        $text = (string) preg_replace('/[^\s@<>"\'`(),;:\[\]%]+(?:@|%40)[^\s@<>"\'`(),;:\[\]%]+\.[a-z]{2,}/i', '[email]', $text);

        return Str::limit($text, 1500);
    }

    /**
     * Quem da equipa estava no pedido. So a guarda `web`: numa rota
     * `auth:customer` a guarda por omissao e a do cliente, e o nome dele nao
     * vai para o Discord.
     */
    private function staffLabel(): ?string
    {
        $guard = Auth::guard('web');

        if (! $guard->hasUser()) {
            return null;
        }

        $user = $guard->user();

        return $user?->getAuthIdentifier().' · '.($user->name ?? '');
    }

    /**
     * Job que esgotou as tentativas. Os alertas do proprio Discord ficam de
     * fora — um Discord em baixo nao pode avisar que esta em baixo.
     */
    public function jobFailed(JobFailed $event): void
    {
        try {
            $name = $event->job->resolveName();

            if ($name === SendDiscordAlert::class) {
                return;
            }

            $this->sender->sendNow(AlertChannel::SYSTEM, DiscordMessage::make('📭 Tarefa da fila falhou — '.class_basename($name), DiscordMessage::DANGER)
                ->description($this->message($event->exception))
                ->field('Tarefa', $name, inline: false)
                ->field('Fila', $event->job->getQueue())
                ->field('Tentativas', (string) $event->job->attempts())
                ->field('O que fazer', 'Ver em failed_jobs; `php artisan queue:retry all` volta a tentar.', inline: false));
        } catch (Throwable) {
        }
    }

    /**
     * Depois do backup das 04:00. Sucesso do comando nao chega: confirma que
     * nasceu mesmo um ficheiro (o comando sai com sucesso quando nao ha BD).
     */
    public function backupFinished(): void
    {
        try {
            $files = glob(storage_path('backups').DIRECTORY_SEPARATOR.'backup-*.sqlite') ?: [];
            sort($files);
            $latest = end($files);

            clearstatcache();

            if ($latest === false || filemtime($latest) < now()->subMinutes(30)->getTimestamp()) {
                $this->backupFailed('O comando terminou mas não criou nenhum ficheiro novo.');

                return;
            }

            $this->sender->send(AlertChannel::SYSTEM, DiscordMessage::make('💾 Backup feito', DiscordMessage::SUCCESS)
                ->field('Ficheiro', basename($latest))
                ->field('Tamanho', $this->size((int) filesize($latest)))
                ->field('Backups guardados', (string) count($files)));
        } catch (Throwable) {
        }
    }

    public function backupFailed(?string $reason = null): void
    {
        $this->sender->sendNow(AlertChannel::SYSTEM, DiscordMessage::make('🚨 Backup falhou', DiscordMessage::DANGER)
            ->description($reason === null ? 'O comando db:backup terminou com erro.' : $this->scrub($reason))
            ->field('Consequência', 'Sem backup de hoje: o último bom é o de ontem, se existir.', inline: false));
    }

    /**
     * A newsletter acabou de sair. So o assunto e as contagens: nada de quem
     * recebeu nem do que os servidores de email disseram.
     */
    public function newsletterFinished(string $subject, int $sent, int $failed, int $unknown): void
    {
        try {
            $subject = Str::limit($subject, 150);
            $message = DiscordMessage::make("📬 Newsletter «{$subject}»: {$sent} enviados, {$failed} falhados", $failed + $unknown > 0 ? DiscordMessage::WARNING : DiscordMessage::SUCCESS);

            if ($failed > 0) {
                $message->field('Falhados', 'Backoffice → Newsletter → "Tentar outra vez os falhados".', inline: false);
            }

            if ($unknown > 0) {
                $message->field('Incertos', "{$unknown}: ficaram a meio de um crash e podem ter saído. Não se reenviam.", inline: false);
            }

            $this->sender->sendNow(AlertChannel::SYSTEM, $message);
        } catch (Throwable) {
        }
    }

    public function scheduledTaskFailed(string $task, ?string $output): void
    {
        $this->sender->sendNow(AlertChannel::SYSTEM, DiscordMessage::make("⚠️ Tarefa agendada falhou — {$task}", DiscordMessage::DANGER)
            ->description($output === null || trim($output) === '' ? null : '```'."\n".$this->scrub(trim($output))."\n".'```'));
    }

    /**
     * A Etsy recusou o token de renovacao: a ligacao a loja so volta
     * religando. Sem fila e sem excecoes, como os vizinhos — quem chama esta
     * a meio de uma sincronizacao e nao pode cair por causa do aviso.
     */
    public function etsyConnectionBroken(string $shop, ?string $reason): void
    {
        try {
            $this->sender->sendNow(AlertChannel::SYSTEM, DiscordMessage::make("🔌 Ligação à Etsy partida — {$shop}", DiscordMessage::DANGER)
                ->description('A Etsy deixou de aceitar a ligação. Até ser refeita, nada é enviado nem importado: os anúncios ficam como estão e as encomendas novas não entram.')
                ->field('O que a Etsy disse', $reason === null ? null : $this->scrub($reason), inline: false)
                ->field('O que fazer', 'Backoffice → Definições → Etsy → Voltar a ligar. As encomendas que entraram entretanto são importadas a seguir.', inline: false));
        } catch (Throwable) {
        }
    }

    /**
     * Um anuncio da Etsy que a sincronizacao (ou o apagar) nao conseguiu
     * tratar. O mesmo problema no mesmo anuncio avisa uma vez por dia: a
     * sincronizacao corre de 15 em 15 minutos, e o mesmo erro 96 vezes era
     * ruido.
     */
    public function etsyListingProblem(int $listingId, string $product, string $what, string $reason): void
    {
        try {
            if (! Cache::add("alerts:etsy-listing:{$listingId}:".sha1($what.'|'.$reason), true, now()->addDay())) {
                return;
            }

            $this->sender->send(AlertChannel::SYSTEM, DiscordMessage::make("🛍️ Etsy — {$what}", DiscordMessage::WARNING)
                ->description($this->scrub($reason))
                ->field('Produto', $product)
                ->field('O que fazer', 'Backoffice → o produto → Abrir o anúncio na Etsy: o erro está lá, com o botão para voltar a enviar.', inline: false));
        } catch (Throwable) {
        }
    }

    /**
     * A importacao de encomendas da Etsy nao conseguiu falar com ela. Corre
     * de 5 em 5 minutos: avisa uma vez de seis em seis horas enquanto durar.
     */
    public function etsyImportFailed(string $reason): void
    {
        try {
            if (! Cache::add('alerts:etsy-import-failed', true, now()->addHours(6))) {
                return;
            }

            $this->sender->send(AlertChannel::SYSTEM, DiscordMessage::make('🛍️ Etsy — a importação de encomendas falhou', DiscordMessage::WARNING)
                ->description($this->scrub($reason))
                ->field('O que acontece', 'As vendas feitas na Etsy não entram até isto passar; entram todas a seguir, sozinhas. Enquanto durar, o stock do 12studio não sabe delas.', inline: false));
        } catch (Throwable) {
        }
    }

    /**
     * Um recibo da Etsy que rebentou a importar. Vai o numero do recibo e o
     * tipo de erro — nunca a mensagem, que pode trazer dados do comprador. A
     * importacao volta a tenta-lo sozinha; avisa uma vez por dia por recibo.
     */
    public function etsyReceiptFailed(int $receiptId, string $kind): void
    {
        try {
            if (! Cache::add("alerts:etsy-receipt-failed:{$receiptId}", true, now()->addDay())) {
                return;
            }

            $this->sender->send(AlertChannel::SYSTEM, DiscordMessage::make("🛍️ Etsy — o recibo {$receiptId} não entrou", DiscordMessage::DANGER)
                ->description('A importação rebentou neste recibo. Os outros entraram, e este volta a ser tentado de 5 em 5 minutos. Enquanto não entrar, o stock não sabe desta venda.')
                ->field('Erro', $kind)
                ->field('Onde ver', 'storage/logs, pelo número do recibo', inline: false)
                ->url("https://www.etsy.com/your/orders/sold?order_id={$receiptId}"));
        } catch (Throwable) {
        }
    }

    /**
     * O scheduler bate a cada minuto. Se o ultimo aviso foi "parado", este
     * batimento avisa que voltou.
     */
    public function heartbeat(): void
    {
        try {
            @touch(storage_path(self::HEARTBEAT_FILE));

            if (AlertState::query()->whereKey('scheduler-stale')->exists()) {
                AlertState::release('scheduler-stale');
                Cache::forget('alerts:scheduler-stale');

                $this->sender->send(AlertChannel::SYSTEM, DiscordMessage::make('✅ Scheduler voltou a bater', DiscordMessage::SUCCESS));
            }
        } catch (Throwable) {
        }
    }

    /**
     * Chamado pelo /up (o Docker bate-lhe a cada 30 s). Nunca faz o /up
     * falhar: um scheduler parado nao e razao para o Docker matar o site.
     */
    public function checkHeartbeat(): void
    {
        try {
            if (AlertChannel::webhook(AlertChannel::SYSTEM) === null) {
                return;
            }

            $file = storage_path(self::HEARTBEAT_FILE);
            clearstatcache();

            // Primeira vez (servidor novo): comeca a contar daqui.
            if (! is_file($file)) {
                @touch($file);

                return;
            }

            $minutes = (int) floor((now()->getTimestamp() - (int) filemtime($file)) / 60);

            if ($minutes <= (int) config('alerts.scheduler_stale_minutes', 10)) {
                return;
            }

            // No maximo um aviso por hora enquanto estiver parado.
            if (! Cache::add('alerts:scheduler-stale', true, now()->addHour())) {
                return;
            }

            AlertState::claim('scheduler-stale');

            $this->sender->sendNow(AlertChannel::SYSTEM, DiscordMessage::make("⏱️ Scheduler parado há {$minutes} min", DiscordMessage::DANGER)
                ->description('Sem ele não há backup, limpezas, verificador de encomendas paradas nem resumo do MCP.')
                ->field('O que fazer', 'Ver o processo `scheduler` no supervisor do container (`supervisorctl status`).', inline: false));
        } catch (Throwable) {
        }
    }

    private function requestLabel(): string
    {
        if (app()->runningInConsole()) {
            return 'Consola / fila';
        }

        $request = request();

        // Os links privados (entrar, compra, conversa) levam o segredo no
        // caminho, e a query string pode levar o que for: nada disso vai
        // para o Discord. Um segmento que comeca por 32 ou mais letras e
        // numeros e um token, mesmo com pontuacao colada (`/e/<token>.`).
        $path = (string) preg_replace('#(?<=/)[A-Za-z0-9]{32,}(?![A-Za-z0-9])#', '…', $request->getPathInfo());

        return $request->method().' '.Str::limit($path, 200);
    }

    private function size(int $bytes): string
    {
        return $bytes >= 1_048_576
            ? number_format($bytes / 1_048_576, 1, ',', ' ').' MB'
            : number_format($bytes / 1024, 0, ',', ' ').' KB';
    }
}
