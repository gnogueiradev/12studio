<?php

use App\Alerts\SystemAlerts;
use App\Jobs\ReconcileStripePayments;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\CartReminderConsent;
use App\Models\Checkout;
use App\Models\Conversation;
use App\Models\ConversationAttachment;
use App\Models\CookieConsentLog;
use App\Models\CustomerLoginToken;
use App\Models\CustomerRegistration;
use App\Models\EmailLink;
use App\Models\McpActivity;
use App\Models\NewsletterSubscription;
use App\Models\NotifySubscription;
use App\Models\OrderDraft;
use App\Models\OutboundEmail;
use App\Models\ProductView;
use App\Models\RepeatOffer;
use App\Models\SiteVisitHit;
use App\Models\StockAlert;
use App\Stripe\StripeClient;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Stringable;

// Scheduler corrido em producao pelo supervisor (`php artisan schedule:work`,
// docker/scheduler.conf) — nao por cron do sistema. Tudo withoutOverlapping
// (padrao qrcode).
//
// Cada tarefa que falhe avisa o #sistema do Discord com o output.
$alertOnFailure = fn (Event $event, string $task): Event => $event
    ->storeOutput()
    ->onFailureWithOutput(fn (Stringable $output) => app(SystemAlerts::class)->scheduledTaskFailed($task, (string) $output));

// Backup diario do SQLite as 04:00 — sem replicacao, e a unica rede de
// seguranca da BD (plano, risco 7d). A copia para fora da maquina e feita
// pelo dono a partir de storage/backups (bind-mounted no host).
//
// O aviso e deste agendamento e nao do comando: o db:backup tambem corre em
// cada deploy, e la "ainda nao ha BD" e normal. Aqui, as 04:00, nao e.
Schedule::command('db:backup')
    ->dailyAt('04:00')
    ->withoutOverlapping()
    ->storeOutput()
    ->onSuccess(fn () => app(SystemAlerts::class)->backupFinished())
    ->onFailureWithOutput(fn (Stringable $output) => app(SystemAlerts::class)->backupFailed((string) $output ?: null));

$alertOnFailure(Schedule::command('db:verify-backup')
    ->weeklyOn(1, '04:20')
    ->withoutOverlapping(), 'db:verify-backup');

// Tokens do Passport expirados ou revogados: sem isto a tabela so cresce.
$alertOnFailure(Schedule::command('passport:purge')
    ->dailyAt('04:30')
    ->withoutOverlapping(), 'passport:purge');

// Clientes OAuth que se registaram (registo dinamico, publico) e nunca foram
// autorizados em 24 h.
$alertOnFailure(Schedule::command('mcp:prune-clients')
    ->dailyAt('04:40')
    ->withoutOverlapping(), 'mcp:prune-clients');

// O email do carrinho (passo 1 do checkout) so serve para a confirmacao e para
// um lembrete: sai aos 30 dias. A prova do consentimento fica 3 anos
// (CartReminderConsent, na lista do model:prune abaixo).
$alertOnFailure(Schedule::command('carts:forget-emails')
    ->dailyAt('04:40')
    ->withoutOverlapping(), 'carts:forget-emails');

// Rasto do MCP com mais de 12 meses (McpActivity::prunable); conversas
// fechadas ha mais de 24 meses e os anexos delas ao fim de 6 (RGPD); carrinhos
// parados ha mais dias do que o cookie vive; compras que nao chegaram a
// encomenda ao fim de 30 dias (sao dados pessoais de quem nao comprou);
// ligacoes de entrada usadas ou expiradas ha mais de um dia; emails da caixa
// de saida, os links com token deles e corridas das automacoes com mais de 24
// meses; avisos de "voltou ao stock" 30 dias depois de servidos, ou ao fim de
// 12 meses por servir; visitas a produtos 90 dias depois da ultima. Desde a
// revisao de seguranca de 2026-12-10 tambem: rascunhos de encomenda manual
// parados ha 12 meses, ofertas de voltar a comprar aos 24 meses e a lista da
// pagina "em breve" 30 dias depois do convite (12 meses sem convite). A lista
// e explicita: um modelo Prunable que nao esteja aqui nunca e podado.
$alertOnFailure(Schedule::command('model:prune', ['--model' => [McpActivity::class, ConversationAttachment::class, Conversation::class, Cart::class, Checkout::class, CustomerLoginToken::class, CustomerRegistration::class, NewsletterSubscription::class, OutboundEmail::class, EmailLink::class, AutomationRun::class, StockAlert::class, ProductView::class, CookieConsentLog::class, CartReminderConsent::class, OrderDraft::class, RepeatOffer::class, NotifySubscription::class, SiteVisitHit::class]])
    ->dailyAt('04:45')
    ->withoutOverlapping(), 'model:prune');

// Tarefas falhadas com mais de 30 dias: a coluna `exception` leva o SQL com os
// valores (emails, moradas) e o payload os dados do job; sem isto ficavam para
// sempre, e em todos os backups. Tokens de reposicao de password expirados
// saem tambem (2.a ronda de seguranca de 2026-12-10).
$alertOnFailure(Schedule::command('queue:prune-failed', ['--hours' => 720])
    ->dailyAt('04:47')
    ->withoutOverlapping(), 'queue:prune-failed');
$alertOnFailure(Schedule::command('auth:clear-resets')
    ->dailyAt('04:48')
    ->withoutOverlapping(), 'auth:clear-resets');

// O IP de quem abriu uma conversa so serve contra abusos: sai aos 30 dias.
$alertOnFailure(Schedule::command('conversations:forget-ips')
    ->dailyAt('04:50')
    ->withoutOverlapping(), 'conversations:forget-ips');

// De onde chegou quem comprou (UTMs) so serve para medir a publicidade: sai
// das encomendas aos 24 meses, como promete a politica de privacidade.
$alertOnFailure(Schedule::command('orders:forget-campaign-origin')
    ->dailyAt('04:52')
    ->withoutOverlapping(), 'orders:forget-campaign-origin');

// Encomendas com mais de 10 anos civis (o prazo fiscal): saem os dados de quem
// comprou, como promete a politica de privacidade. A encomenda fica.
$alertOnFailure(Schedule::command('orders:anonymize')
    ->dailyAt('04:55')
    ->withoutOverlapping(), 'orders:anonymize');

// Referencias Multibanco que ja nao se pagam: a encomenda da loja cancela-se,
// o stock volta e o uso do codigo de desconto fica livre. As 09:05 de Lisboa e
// nao de madrugada: cada cancelamento manda o email "encomenda cancelada"
// (transacional, nao espera pelas horas de silencio), e as 05:05 UTC (06:05
// no verao) chegava ao cliente antes de acordar.
$alertOnFailure(Schedule::command('orders:cancel-expired-multibanco')
    ->dailyAt('09:05')
    ->timezone((string) config('email.timezone'))
    ->withoutOverlapping(), 'orders:cancel-expired-multibanco');

Schedule::job(ReconcileStripePayments::class)
    ->dailyAt('05:15')
    ->when(fn (): bool => app(StripeClient::class)->isEnabled());

// Alertas do Discord: o que NAO esta a acontecer (encomendas paradas, bobines,
// chaves a expirar) e o resumo das leituras do Claude.
$alertOnFailure(Schedule::command('alerts:check')
    ->hourly()
    ->withoutOverlapping(), 'alerts:check');

$alertOnFailure(Schedule::command('alerts:mcp-reads')
    ->everyFifteenMinutes()
    ->withoutOverlapping(), 'alerts:mcp-reads');

// Etsy: os anuncios de acordo com os produtos. O stock avisa sozinho quando
// mexe; isto apanha o que nao avisa (precos, nomes, um produto arquivado). Com
// a integracao desligada o comando sai logo.
$alertOnFailure(Schedule::command('etsy:sync')
    ->everyFifteenMinutes()
    ->withoutOverlapping(), 'etsy:sync');

// De quatro em quatro horas, e nao so de noite: os termos da API da Etsy nao
// deixam mostrar o estado de um anuncio com mais de seis horas. Ao minuto 7,
// fora dos quartos de hora do etsy:sync: os dois tem mutex diferentes, e ao
// :30 corriam ao mesmo tempo, a empurrar os mesmos anuncios duas vezes e a
// gastar o limite de pedidos da Etsy a dobrar.
$alertOnFailure(Schedule::command('etsy:sync --full')
    ->everyFourHours(7)
    ->withoutOverlapping(), 'etsy:sync --full');

// As encomendas da Etsy: entram sozinhas, descem o stock e aparecem no
// quadro de producao. E esta a janela em que uma peca pode ser vendida nos
// dois lados; o envio de stock para a Etsy importa primeiro, por isso mesmo.
$alertOnFailure(Schedule::command('etsy:import-orders')
    ->everyFiveMinutes()
    ->withoutOverlapping(), 'etsy:import-orders');

// As versoes reduzidas das fotografias que ainda nao as tem: as carregadas
// antes de elas existirem, e alguma cujo job tenha falhado. Sem nada em
// falta, nao poe nada na fila.
$alertOnFailure(Schedule::command('images:variants')
    ->dailyAt('04:45')
    ->withoutOverlapping(), 'images:variants');

// As automacoes que dependem do tempo: agenda os emails que ja podem sair
// (cada um uma so vez, pelo indice unico das corridas). Com a loja fechada o
// comando sai logo; quem manda e o emails:send. Cobre as ofertas para voltar
// a comprar (o offers:send fica como comando, mas ja nao se agenda); a hora
// a que saem e a do gate.
$alertOnFailure(Schedule::command('automations:scan')
    ->everyTenMinutes()
    ->withoutOverlapping(), 'automations:scan');

// A caixa de saida: primeiro as automacoes, depois a newsletter que esta a
// sair, com um so orcamento por minuto, ao ritmo do servidor de email
// (config/newsletter.php). E o scheduler, e nao uma fila, que os manda: o
// --tries=3 do worker nunca pode repetir um envio. A trava expira aos 10
// minutos para um crash nao parar o envio um dia inteiro; mesmo que duas
// corridas se cruzem, a reserva de cada email e atomica. Em segundo plano: um
// SMTP lento nao atrasa as tarefas seguintes do minuto, o batimento incluido.
// O newsletter:send fica como comando, mas ja nao se agenda.
$alertOnFailure(Schedule::command('emails:send')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground(), 'emails:send');

// Batimento: o /up (healthcheck do Docker) avisa se isto parar.
Schedule::call(fn () => app(SystemAlerts::class)->heartbeat())
    ->everyMinute()
    ->name('alerts:heartbeat')
    ->withoutOverlapping();

// Fase 3 acrescenta aqui o sweep de reservas de stock expiradas
// (a cada 15 minutos) — rede de seguranca para eventos Stripe perdidos.
