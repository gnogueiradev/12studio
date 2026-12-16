<?php

use App\Alerts\AlertChannel;
use App\Http\Controllers\Admin;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\InvoiceDownloadController;
use App\Http\Controllers\LoginGateController;
use App\Http\Controllers\NotifyController;
use App\Http\Controllers\PaymentLinkController;
use App\Http\Controllers\Store\OrderQuoteController;
use App\Http\Controllers\Store\SitemapController;
use Illuminate\Support\Facades\Route;

// ── Montra publica: routes/store.php, carregado no fim deste ficheiro. ─────
Route::get('sitemap.xml', SitemapController::class)->name('sitemap');

// Emails deixados na landing "em breve". Throttle porque e o unico POST que um
// visitante sem sessao alcanca — 6/min chega para quem corrige um erro de
// escrita e nao chega para encher a tabela.
Route::post('avisar', NotifyController::class)
    ->middleware('throttle:notify')
    ->name('notify');

// O link de pagamento de uma encomenda do backoffice (ver
// PaymentLinkController). O token e o guest_access_token: 64 caracteres. O
// POST e o que fala com o Stripe — dai o throttle.
// `inertia.encrypt`: o historico do browser guarda as props de cada pagina
// (aqui nome, email e morada); encriptado, ficam ilegiveis sem a chave, que
// vive no sessionStorage do separador e se deita fora ao limpar o historico
// (revisao de seguranca de 2026-12-10).
// Precisa do crypto.subtle, que so existe em contexto seguro (HTTPS ou
// http://localhost): em producao o ForceHttps garante-o.
Route::get('pagar/{token}', [PaymentLinkController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('inertia.encrypt')
    ->name('payment-link.show');
Route::post('pagar/{token}', [PaymentLinkController::class, 'pay'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:payment-link')
    ->name('payment-link.pay');

// O PDF da fatura (ver InvoiceDownloadController): o id e uma assinatura
// HMAC, nunca o token do /pagar. Vai no email "Fatura disponivel" e na conta;
// serve mesmo com a montra fechada.
Route::get('fatura/{order}/{signature}', InvoiceDownloadController::class)
    ->where('order', '[0-9]{1,18}')
    ->where('signature', '[a-f0-9]{64}')
    ->middleware('throttle:30,1')
    ->name('invoice.download');

Route::middleware(['signed:relative', 'throttle:30,1', 'inertia.encrypt'])->group(function (): void {
    Route::get('orcamento/{quote:public_id}', [OrderQuoteController::class, 'show'])->name('order-quotes.show');
    Route::post('orcamento/{quote:public_id}', [OrderQuoteController::class, 'accept'])->name('order-quotes.accept');
    Route::get('orcamento/{quote:public_id}/ficheiros/{attachment}', [OrderQuoteController::class, 'attachment'])
        ->where('attachment', '[0-9]{1,18}')->name('order-quotes.attachment');
});

// ── Cadeado do login: visitar /acesso/<segredo> grava o cookie que torna as
//    rotas do Fortify visiveis neste browser. Sem middleware — tem de ser
//    alcancavel por quem ainda nao tem cookie. ─────────────────────────────────
Route::get('acesso/{secret}', LoginGateController::class)
    ->middleware('throttle:login-gate')
    ->name('login-gate');

// ── Area autenticada (o /dashboard do starter fica para a conta do admin;
//    /conta de clientes chega na Fase 5) ────────────────────────────────────
// O backoffice inteiro com o historico do Inertia encriptado (revisao de
// seguranca de 2026-12-10): encomendas, clientes e conversas nao ficam em
// claro no `history.state` de um computador partilhado.
Route::middleware(['auth', 'verified', 'inertia.encrypt'])->group(function (): void {
    // A equipa de producao aterra no quadro; os outros no dashboard do starter.
    Route::get('dashboard', DashboardController::class)->name('dashboard');

    // ── Quadro de producao: o UNICO pedaco do /admin aberto a equipa de
    //    producao. Mesmo prefixo e nomes do grupo abaixo, outro porteiro. O
    //    ProductionStaffAccessTest garante que nada mais escapa para aqui. ──
    Route::middleware('production')->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('producao', Admin\ProductionBoardController::class)->name('producao');
        Route::get('producao/encomendas/{order}/ficheiros/{attachment}', Admin\ProductionFileController::class)
            ->where('attachment', '[0-9]{1,18}')->name('producao.ficheiro');
        Route::patch('itens/{item}/producao', [Admin\OrderItemController::class, 'updateProduction'])
            ->name('itens.producao');
        Route::get('producao/lotes', [Admin\ProductionBatchController::class, 'index'])->name('producao.lotes.index');
        Route::post('producao/lotes', [Admin\ProductionBatchController::class, 'store'])->name('producao.lotes.store');
        Route::patch('producao/lotes/{batch}', [Admin\ProductionBatchController::class, 'record'])->name('producao.lotes.record');
        Route::delete('producao/lotes/{batch}', [Admin\ProductionBatchController::class, 'destroy'])->name('producao.lotes.destroy');
    });

    // ── Equipa: so o dono, e cada acao pede a password outra vez. ──────────
    Route::middleware(['owner', 'password.confirm'])->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('utilizadores', [Admin\StaffController::class, 'index'])->name('utilizadores.index');
        Route::post('utilizadores', [Admin\StaffController::class, 'store'])->name('utilizadores.store');
        Route::patch('utilizadores/{staff}', [Admin\StaffController::class, 'update'])->name('utilizadores.update');
        Route::put('utilizadores/{staff}/password', [Admin\StaffController::class, 'resetPassword'])
            ->name('utilizadores.password');
        Route::patch('utilizadores/{staff}/desativar', [Admin\StaffController::class, 'disable'])
            ->name('utilizadores.desativar');
        Route::patch('utilizadores/{staff}/reativar', [Admin\StaffController::class, 'enable'])
            ->name('utilizadores.reativar');
    });

    // ── Backoffice: alias 'admin' (EnsureAdmin) por cima de auth+verified.
    //    Form Requests re-verificam isAdmin() — middleware sozinho nao e
    //    seguranca. URIs em PT, controllers em EN (padrao do plano). ─────────
    Route::middleware('admin')->prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/', Admin\DashboardController::class)->name('dashboard');

        // Rascunhos de encomenda manual. ANTES do Route::resource abaixo: o
        // `show` do recurso e `encomendas/{order}`, e um URI literal
        // registado depois dele nunca chegaria a ser alcancado.
        Route::get('encomendas/rascunhos', [Admin\OrderDraftController::class, 'index'])
            ->name('encomendas.rascunhos.index');
        Route::post('encomendas/rascunhos', [Admin\OrderDraftController::class, 'store'])
            ->name('encomendas.rascunhos.store');
        Route::get('encomendas/rascunhos/{draft}', [Admin\OrderDraftController::class, 'edit'])
            ->name('encomendas.rascunhos.edit');
        Route::put('encomendas/rascunhos/{draft}', [Admin\OrderDraftController::class, 'update'])
            ->name('encomendas.rascunhos.update');
        Route::delete('encomendas/rascunhos/{draft}', [Admin\OrderDraftController::class, 'destroy'])
            ->name('encomendas.rascunhos.destroy');
        Route::post('encomendas/rascunhos/{draft}/orcamento', [Admin\OrderDraftController::class, 'issueQuote'])
            ->middleware('throttle:15,1')
            ->name('encomendas.rascunhos.orcamento.emitir');
        Route::delete('encomendas/rascunhos/{draft}/orcamento', [Admin\OrderDraftController::class, 'revokeQuote'])
            ->name('encomendas.rascunhos.orcamento.cancelar');

        // Carrinhos abandonados (App\Shop\AbandonedCarts): so leitura.
        Route::get('carrinhos', [Admin\AbandonedCartController::class, 'index'])->name('carrinhos.index');

        Route::get('encomendas/prazos', [Admin\OrderOperationsController::class, 'deadlines'])->name('encomendas.prazos');
        Route::get('encomendas/expedicao', [Admin\BatchDispatchController::class, 'index'])->name('encomendas.expedicao.index');
        Route::get('encomendas/expedicao/etiquetas', [Admin\BatchDispatchController::class, 'labels'])->name('encomendas.expedicao.etiquetas');
        Route::post('encomendas/expedicao', [Admin\BatchDispatchController::class, 'ship'])->name('encomendas.expedicao.registar');
        Route::patch('encomendas/{order}/operacao', [Admin\OrderOperationsController::class, 'update'])->name('encomendas.operacao');
        Route::patch('encomendas/{order}/faturacao', [Admin\OrderOperationsController::class, 'invoice'])->name('encomendas.faturacao');
        Route::get('encomendas/{order}/faturacao/dados', [Admin\OrderOperationsController::class, 'invoiceData'])->name('encomendas.dados-faturacao');
        Route::get('encomendas/{order}/faturacao/pdf', [Admin\OrderOperationsController::class, 'invoicePdf'])->name('encomendas.fatura-pdf.show');
        Route::delete('encomendas/{order}/faturacao/pdf', [Admin\OrderOperationsController::class, 'destroyInvoicePdf'])->name('encomendas.fatura-pdf.destroy');

        Route::get('encomendas/reconciliacao-stripe', [Admin\StripeReconciliationController::class, 'index'])
            ->name('encomendas.reconciliacao.show');
        Route::post('encomendas/reconciliacao-stripe', [Admin\StripeReconciliationController::class, 'refresh'])
            ->middleware('throttle:3,1')
            ->name('encomendas.reconciliacao.refresh');

        // Encomendas: sem `edit`/`destroy` — uma encomenda nunca se apaga,
        // cancela-se. `show` existe (ao contrario de produtos) porque o
        // detalhe e mesmo uma vista, nao um formulario.
        Route::resource('encomendas', Admin\OrderController::class)
            ->parameters(['encomendas' => 'order'])
            ->only(['index', 'create', 'store', 'show']);

        // URIs proprios por acao: o Wayfinder duplica chaves quando dois
        // verbos partilham o mesmo URI fora de um Route::resource.
        Route::patch('encomendas/{order}/estado', [Admin\OrderController::class, 'updateStatus'])
            ->name('encomendas.estado');
        Route::patch('encomendas/{order}/pagamento', [Admin\OrderController::class, 'updatePayment'])
            ->name('encomendas.pagamento');
        Route::patch('encomendas/{order}/ajuste', [Admin\OrderController::class, 'updateAdjustment'])
            ->name('encomendas.ajuste');
        Route::patch('encomendas/{order}/detalhes', [Admin\OrderController::class, 'updateDetails'])
            ->name('encomendas.detalhes');
        Route::post('encomendas/totais', [Admin\OrderController::class, 'totals'])
            ->name('encomendas.totais');
        Route::post('encomendas/{order}/link-pagamento', [Admin\OrderController::class, 'paymentLink'])
            ->name('encomendas.link-pagamento');
        // A proposta de envio por CTT de uma entrega em mao que nao se combinou.
        Route::post('encomendas/{order}/proposta-ctt', [Admin\ShippingSwitchOfferController::class, 'offer'])
            ->middleware('throttle:15,1')
            ->name('encomendas.proposta-ctt.propor');
        Route::delete('encomendas/{order}/proposta-ctt', [Admin\ShippingSwitchOfferController::class, 'withdraw'])
            ->name('encomendas.proposta-ctt.retirar');

        // Sem `destroy`: um codigo desativa-se, as encomendas continuam a apontar
        // para ele.
        Route::resource('codigos', Admin\PromoCodeController::class)
            ->parameters(['codigos' => 'promoCode'])
            ->except(['show', 'destroy']);

        // As campanhas de brinde por valor de compra. Sem `destroy`: uma
        // campanha desliga-se, as encomendas continuam a apontar para ela.
        Route::resource('brindes', Admin\GiftCampaignController::class)
            ->parameters(['brindes' => 'giftCampaign'])
            ->except(['show', 'destroy']);

        // As campanhas (a newsletter mensal e os outros tipos). `update` e
        // `destroy` so em rascunho ou agendada (o Form
        // Request e o controller recusam o resto); o teste vai so para o
        // proprio admin e tem travao.
        Route::get('newsletter/{newsletter}/previsualizar', [Admin\NewsletterController::class, 'preview'])
            ->name('newsletter.preview');
        Route::post('newsletter/{newsletter}/teste', [Admin\NewsletterController::class, 'test'])
            ->middleware('throttle:10,1')
            ->name('newsletter.test');
        // "Enviar" so congela a lista; os emails saem pelo `newsletter:send`.
        Route::post('newsletter/{newsletter}/enviar', [Admin\NewsletterController::class, 'send'])
            ->name('newsletter.send');
        Route::post('newsletter/{newsletter}/falhados', [Admin\NewsletterController::class, 'retry'])
            ->name('newsletter.retry');
        // As campanhas: agendar (hora de Lisboa), cancelar o agendamento, e
        // quantos recebem (so numeros) para o painel de envio.
        Route::post('newsletter/{newsletter}/agendar', [Admin\NewsletterController::class, 'schedule'])
            ->name('newsletter.schedule');
        Route::post('newsletter/{newsletter}/cancelar', [Admin\NewsletterController::class, 'cancel'])
            ->name('newsletter.cancel');
        Route::get('newsletter/{newsletter}/destinatarios', [Admin\NewsletterController::class, 'audience'])
            ->name('newsletter.audience');
        // "Guardar como modelo": um EmailTemplate `blocks` para comecar outras.
        Route::post('newsletter/{newsletter}/modelo', [Admin\NewsletterController::class, 'saveAsTemplate'])
            ->name('newsletter.save-template');
        Route::resource('newsletter', Admin\NewsletterController::class)
            ->except(['show']);

        // O painel de Marketing: qualquer admin o ve; a medicao de cliques
        // so o dono a liga ou desliga, e so ele muda as horas e o limite de
        // envio, com a password confirmada ha pouco.
        Route::get('marketing', [Admin\Marketing\DashboardController::class, 'index'])
            ->name('marketing.dashboard');
        Route::post('marketing/medicao', [Admin\Marketing\DashboardController::class, 'tracking'])
            ->middleware(['owner', 'password.confirm', 'throttle:10,1'])
            ->name('marketing.tracking');
        // O registo das visitas a produtos (o "Viu e nao comprou"): igual.
        Route::post('marketing/visitas', [Admin\Marketing\DashboardController::class, 'viewTracking'])
            ->middleware(['owner', 'password.confirm', 'throttle:10,1'])
            ->name('marketing.view-tracking');
        // As visitas da loja (App\Stats\VisitReport): qualquer admin ve a
        // pagina; so o dono liga ou desliga a contagem e o percurso.
        Route::get('marketing/estatisticas', [Admin\Marketing\VisitsController::class, 'index'])
            ->name('marketing.stats');
        Route::post('marketing/estatisticas/contagem', [Admin\Marketing\VisitsController::class, 'counting'])
            ->middleware(['owner', 'password.confirm', 'throttle:10,1'])
            ->name('marketing.stats.counting');
        Route::post('marketing/estatisticas/percurso', [Admin\Marketing\VisitsController::class, 'journeys'])
            ->middleware(['owner', 'password.confirm', 'throttle:10,1'])
            ->name('marketing.stats.journeys');
        Route::post('marketing/regras-de-envio', [Admin\Marketing\DashboardController::class, 'rules'])
            ->middleware(['owner', 'password.confirm', 'throttle:10,1'])
            ->name('marketing.rules');

        // O calendario de datas sazonais (App\Marketing\SeasonalCalendar):
        // qualquer admin acrescenta e apaga as suas e esconde as do catalogo.
        Route::post('marketing/datas', [Admin\Marketing\CalendarController::class, 'store'])
            ->name('marketing.dates.store');
        Route::post('marketing/datas/catalogo', [Admin\Marketing\CalendarController::class, 'visibility'])
            ->name('marketing.dates.visibility');
        Route::delete('marketing/datas/{date}', [Admin\Marketing\CalendarController::class, 'destroy'])
            ->where('date', '[0-9]{1,18}')
            ->name('marketing.dates.destroy');

        // Os emails enviados (App\Email\SentEmails): so leitura, para qualquer
        // admin. A pessoa filtra-se por uma `ContactKey` (`pessoa`), nunca
        // pelo email no URL.
        Route::get('marketing/emails', [Admin\Marketing\SentEmailController::class, 'index'])
            ->name('marketing.emails.index');

        // Os enderecos antigos dos Contactos: a lista e a ficha seguem (301)
        // para os Clientes. Exportar, apagar e as notas ficam aqui, pela chave
        // cifrada (App\Marketing\ContactKey): o email nunca vai no URL.
        Route::get('marketing/contactos', [Admin\Marketing\ContactController::class, 'index'])
            ->name('marketing.contacts.index');
        Route::get('marketing/contactos/{key}', [Admin\Marketing\ContactController::class, 'show'])
            ->where('key', '[A-Za-z0-9_-]+')
            ->name('marketing.contacts.show');
        // RGPD: qualquer admin exporta; apagar e so do dono, com a password
        // confirmada ha pouco (como a equipa e as chaves de API).
        Route::get('marketing/contactos/{key}/exportar', [Admin\Marketing\ContactController::class, 'export'])
            ->where('key', '[A-Za-z0-9_-]+')
            ->name('marketing.contacts.export');
        Route::middleware(['owner', 'password.confirm'])->group(function (): void {
            Route::delete('marketing/contactos/{key}', [Admin\Marketing\ContactController::class, 'destroy'])
                ->where('key', '[A-Za-z0-9_-]+')
                ->name('marketing.contacts.destroy');
            // Apagar a conta a pedido do cliente, mesmo com encomendas.
            Route::delete('clientes/{customer}/rgpd', [Admin\CustomerController::class, 'erase'])
                ->name('clientes.erase');
            // O pedido RGPD por email, para quem nao e um Contacto (so um
            // carrinho com email, a lista "em breve"): o email vai no corpo,
            // nunca no URL.
            Route::post('clientes/rgpd/exportar', [Admin\PrivacyRequestController::class, 'export'])
                ->name('clientes.privacy.export');
            Route::post('clientes/rgpd/apagar', [Admin\PrivacyRequestController::class, 'erase'])
                ->name('clientes.privacy.erase');
        });
        Route::post('marketing/contactos/{key}/notas', [Admin\Marketing\ContactNoteController::class, 'store'])
            ->where('key', '[A-Za-z0-9_-]+')
            ->name('marketing.contacts.notes.store');
        Route::delete('marketing/contactos/{key}/notas/{note}', [Admin\Marketing\ContactNoteController::class, 'destroy'])
            ->where('key', '[A-Za-z0-9_-]+')
            ->where('note', '[0-9]{1,18}')
            ->name('marketing.contacts.notes.destroy');

        // As automacoes (App\Automations\Automations). Uma chave fora da
        // lista da 404 no controller. Ligar leva o numero que o dialogo
        // mostrou; as definicoes sao so o link do pedido de opiniao.
        Route::get('marketing/automacoes', [Admin\Marketing\AutomationController::class, 'index'])
            ->name('marketing.automations.index');
        Route::post('marketing/automacoes/{key}/ligar', [Admin\Marketing\AutomationController::class, 'enable'])
            ->where('key', '[a-z_]+')
            ->middleware('throttle:10,1')
            ->name('marketing.automations.enable');
        Route::post('marketing/automacoes/{key}/desligar', [Admin\Marketing\AutomationController::class, 'disable'])
            ->where('key', '[a-z_]+')
            ->middleware('throttle:10,1')
            ->name('marketing.automations.disable');
        Route::put('marketing/automacoes/{key}/definicoes', [Admin\Marketing\AutomationController::class, 'settings'])
            ->where('key', '[a-z_]+')
            ->middleware('throttle:10,1')
            ->name('marketing.automations.settings');

        // Os templates dos emails (App\Email\Templates). `contactos` (a
        // pesquisa do "ver como", em JSON) antes de `{key}`; uma chave fora
        // do catalogo da 404 no controller. O teste vai so para quem pede.
        // A chave pode ter digitos: os passos de uma serie (`newsletter_welcome_1`).
        Route::get('marketing/templates', [Admin\Marketing\EmailTemplateController::class, 'index'])
            ->name('marketing.templates.index');
        Route::get('marketing/templates/contactos', [Admin\Marketing\EmailTemplateController::class, 'contacts'])
            ->name('marketing.templates.contacts');
        // O `preview_url` do template_save (MCP): a proposta por gravar, so
        // de leitura. Antes de `{key}`; o token e o da confirmacao.
        Route::get('marketing/templates/proposta/{token}', [Admin\Marketing\EmailTemplateController::class, 'proposal'])
            ->where('token', '[A-Za-z0-9]{1,100}')
            ->name('marketing.templates.proposal');
        // O aspeto dos emails (App\Services\EmailAppearance): cores, letra,
        // cantos, topo e rodape de todos. Antes de `{key}` (o `aspeto` cabia
        // no padrao da chave). A proposta e o `preview_url` do
        // email_appearance_save (MCP), so de leitura.
        Route::get('marketing/templates/aspeto', [Admin\Marketing\EmailAppearanceController::class, 'edit'])
            ->name('marketing.templates.appearance.edit');
        Route::put('marketing/templates/aspeto', [Admin\Marketing\EmailAppearanceController::class, 'update'])
            ->middleware('throttle:10,1')
            ->name('marketing.templates.appearance.update');
        Route::post('marketing/templates/aspeto/previsualizar', [Admin\Marketing\EmailAppearanceController::class, 'preview'])
            ->middleware('throttle:60,1')
            ->name('marketing.templates.appearance.preview');
        Route::get('marketing/templates/aspeto/proposta/{token}', [Admin\Marketing\EmailAppearanceController::class, 'proposal'])
            ->where('token', '[A-Za-z0-9]{1,100}')
            ->name('marketing.templates.appearance.proposal');
        // O interruptor "Emails na língua do cliente": só o dono o liga ou
        // desliga, com a password confirmada há pouco (como a medição de cliques).
        Route::post('marketing/templates/linguas', [Admin\Marketing\EmailTemplateController::class, 'languages'])
            ->middleware(['owner', 'password.confirm', 'throttle:10,1'])
            ->name('marketing.templates.languages');
        Route::get('marketing/templates/{key}', [Admin\Marketing\EmailTemplateController::class, 'edit'])
            ->where('key', '[a-z0-9_]+')
            ->name('marketing.templates.edit');
        Route::put('marketing/templates/{key}', [Admin\Marketing\EmailTemplateController::class, 'update'])
            ->where('key', '[a-z0-9_]+')
            ->name('marketing.templates.update');
        Route::post('marketing/templates/{key}/repor', [Admin\Marketing\EmailTemplateController::class, 'reset'])
            ->where('key', '[a-z0-9_]+')
            ->name('marketing.templates.reset');
        // So o layout (feito pelo Claude, via MCP): os textos ficam.
        Route::post('marketing/templates/{key}/layout/repor', [Admin\Marketing\EmailTemplateController::class, 'resetLayout'])
            ->where('key', '[a-z0-9_]+')
            ->name('marketing.templates.layout.reset');
        Route::post('marketing/templates/{key}/revisoes/{revision}', [Admin\Marketing\EmailTemplateController::class, 'restore'])
            ->where('key', '[a-z0-9_]+')
            ->where('revision', '[0-9]{1,18}')
            ->name('marketing.templates.restore');
        Route::get('marketing/templates/{key}/previsualizar', [Admin\Marketing\EmailTemplateController::class, 'preview'])
            ->where('key', '[a-z0-9_]+')
            ->name('marketing.templates.preview');
        Route::post('marketing/templates/{key}/teste', [Admin\Marketing\EmailTemplateController::class, 'test'])
            ->where('key', '[a-z0-9_]+')
            ->middleware('throttle:10,1')
            ->name('marketing.templates.test');

        // A ficha unica de uma pessoa (Admin\PersonController): com ficha pelo
        // id; sem ficha pela chave cifrada (App\Marketing\ContactKey), nunca
        // pelo email. Antes do `resource`, que nao tem `show`.
        Route::get('clientes/{customer}', [Admin\PersonController::class, 'show'])
            ->where('customer', '[0-9]{1,18}')
            ->name('clientes.show');
        Route::get('clientes/contacto/{key}', [Admin\PersonController::class, 'showContact'])
            ->where('key', '[A-Za-z0-9_-]+')
            ->name('clientes.contact');

        // Cliente = User::scopeCustomers(). Sem `create` nem `edit`: os dois
        // acontecem no modal (`CustomerDialog`), na listagem ou na ficha.
        Route::resource('clientes', Admin\CustomerController::class)
            ->parameters(['clientes' => 'customer'])
            ->except(['show', 'create', 'edit']);

        // Sem `create`: a categoria nova nasce no modal da propria listagem,
        // como nos produtos. O `edit` fica para a ordem e para arquivar.
        Route::resource('categorias', Admin\CategoryController::class)
            ->parameters(['categorias' => 'category'])
            ->except(['show', 'create']);

        Route::patch('categorias/{category}/restaurar', [Admin\CategoryController::class, 'restore'])
            ->name('categorias.restaurar');

        // O outro eixo de organizacao, e o unico que serve tambem clientes e
        // encomendas. Sem `restaurar`: uma etiqueta nao arquiva, apaga-se mesmo
        // — a excepcao consciente a regra de eliminacao logica, ja escrita na
        // migracao que criou a tabela.
        //
        // A limpeza vem ANTES do resource: `etiquetas/nao-usadas` colidia com o
        // DELETE `etiquetas/{tag}` e o router resolvia a favor do primeiro que
        // registasse.
        Route::delete('etiquetas/nao-usadas', [Admin\TagController::class, 'prune'])
            ->name('etiquetas.limpar');

        Route::resource('etiquetas', Admin\TagController::class)
            ->parameters(['etiquetas' => 'tag'])
            ->except(['show', 'create', 'edit']);

        // Materiais e cores em recursos irmaos, e irmaos mesmo: sao dois eixos
        // independentes. Uma cor nao pertence a um material — quem os cruza e a
        // variante, que aponta para os dois.
        //
        // Sem `create` nem `edit`: o material nasce e edita-se no mesmo modal da
        // listagem, como as cores.
        Route::get('materiais/bobines', [Admin\FilamentSpoolController::class, 'index'])->name('materiais.bobines.index');
        Route::post('materiais/bobines', [Admin\FilamentSpoolController::class, 'store'])->name('materiais.bobines.store');

        Route::resource('materiais', Admin\MaterialController::class)
            ->parameters(['materiais' => 'material'])
            ->except(['show', 'create', 'edit']);

        Route::patch('materiais/{material}/restaurar', [Admin\MaterialController::class, 'restore'])
            ->name('materiais.restaurar');

        // Sem `create` nem `edit`: uma cor sao dois campos — nome e tom —, e um
        // modal na propria listagem chega para os dois.
        Route::resource('cores', Admin\ColorController::class)
            ->parameters(['cores' => 'color'])
            ->except(['show', 'create', 'edit']);

        Route::patch('cores/{color}/restaurar', [Admin\ColorController::class, 'restore'])
            ->name('cores.restaurar');

        // Perfis de impressora: o custo/hora de cada maquina, que e a parcela
        // de tempo do preco de cada peca. Sem `create` nem `edit`: a impressora
        // nasce e edita-se no mesmo modal da listagem, como os materiais.
        Route::resource('impressoras', Admin\PrinterProfileController::class)
            ->parameters(['impressoras' => 'printer_profile'])
            ->except(['show', 'create', 'edit']);

        Route::patch('impressoras/{printer_profile}/restaurar', [Admin\PrinterProfileController::class, 'restore'])
            ->name('impressoras.restaurar');

        Route::patch('impressoras/{printer_profile}/predefinida', [Admin\PrinterProfileController::class, 'setDefault'])
            ->name('impressoras.predefinida');

        // Calculadora de precos: simulacao livre, sem gravar nada. O mesmo
        // motor alimenta o formulario de variante.
        Route::get('calculadora', Admin\PricingCalculatorController::class)
            ->name('calculadora');

        // Definicoes editaveis em runtime (tabela `settings`). URIs proprios
        // por acao — o Wayfinder duplica chaves quando dois verbos partilham
        // o mesmo URI fora de um Route::resource.
        Route::get('definicoes', [Admin\SettingController::class, 'index'])
            ->name('definicoes.index');
        Route::patch('definicoes/guardar', [Admin\SettingController::class, 'update'])
            ->name('definicoes.update');
        Route::patch('definicoes/precos', [Admin\SettingController::class, 'updatePricing'])
            ->name('definicoes.precos');
        Route::patch('definicoes/marca', [Admin\SettingController::class, 'updateBrand'])
            ->name('definicoes.marca');
        // O logotipo e o do tema da montra: so o dono, como o Tema.
        Route::patch('definicoes/logotipo', [Admin\SettingController::class, 'updateLogo'])
            ->middleware('owner')
            ->name('definicoes.logotipo');
        Route::get('definicoes/producao', [Admin\SettingController::class, 'production'])
            ->name('definicoes.producao');

        // A montra publica, em tres paginas que gravam pelo mesmo PATCH: o
        // estado (aberta, compras), os contactos e redes, e as promocoes.
        Route::get('definicoes/estado', [Admin\StoreSettingsController::class, 'status'])
            ->name('definicoes.estado');
        Route::get('definicoes/montra', [Admin\StoreSettingsController::class, 'index'])
            ->name('montra.index');
        Route::get('definicoes/promocoes', [Admin\StoreSettingsController::class, 'promotions'])
            ->name('definicoes.promocoes');
        Route::patch('definicoes/montra/guardar', [Admin\StoreSettingsController::class, 'update'])
            ->name('montra.update');

        // Traducoes do conteudo da montra (o portugues e o do proprio
        // formulario). So os outros idiomas: um /pt da 404.
        $translatable = array_values(array_diff(array_keys((array) config('locales.available')), [config('locales.default')]));
        Route::put('produtos/{product}/traducoes/{locale}', [Admin\TranslationController::class, 'product'])
            ->whereIn('locale', $translatable)
            ->name('produtos.traducoes');
        Route::put('categorias/{category}/traducoes/{locale}', [Admin\TranslationController::class, 'category'])
            ->whereIn('locale', $translatable)
            ->name('categorias.traducoes');

        // Conversas com clientes da montra (caixa de entrada).
        Route::get('avaliacoes', [Admin\ProductReviewController::class, 'index'])->name('avaliacoes.index');
        Route::patch('avaliacoes/{review}', [Admin\ProductReviewController::class, 'update'])->name('avaliacoes.update');

        Route::get('conversas', [Admin\ConversationController::class, 'index'])
            ->name('conversas.index');
        Route::get('conversas/anexos/{attachment}', [Admin\ConversationController::class, 'attachment'])
            ->name('conversas.anexo');
        Route::get('conversas/{conversation}', [Admin\ConversationController::class, 'show'])
            ->name('conversas.show');
        Route::post('conversas/{conversation}/responder', [Admin\ConversationController::class, 'reply'])
            ->name('conversas.responder');
        Route::post('conversas/{conversation}/fechar', [Admin\ConversationController::class, 'close'])
            ->name('conversas.fechar');
        Route::post('conversas/{conversation}/reabrir', [Admin\ConversationController::class, 'reopen'])
            ->name('conversas.reabrir');
        Route::post('conversas/{conversation}/rascunho', [Admin\ConversationController::class, 'toOrderDraft'])
            ->name('conversas.rascunho');

        // ── Construtor da montra (App\PageBuilder). Paginas e landings, menus,
        //    biblioteca de imagens e, so para o dono, o tema. URIs proprios por
        //    acao, pela mesma razao do Wayfinder acima. ─────────────────────
        Route::get('montra/paginas', [Admin\Store\PageController::class, 'index'])
            ->name('montra.paginas.index');
        Route::post('montra/paginas', [Admin\Store\PageController::class, 'store'])
            ->name('montra.paginas.store');
        Route::get('montra/paginas/{page}', [Admin\Store\PageController::class, 'edit'])
            ->name('montra.paginas.edit');
        Route::put('montra/paginas/{page}/rascunho', [Admin\Store\PageController::class, 'saveDraft'])
            ->name('montra.paginas.rascunho');
        Route::post('montra/paginas/{page}/render', [Admin\Store\PageController::class, 'render'])
            ->name('montra.paginas.render');
        Route::post('montra/paginas/{page}/publicar', [Admin\Store\PageController::class, 'publish'])
            ->name('montra.paginas.publicar');
        Route::post('montra/paginas/{page}/despublicar', [Admin\Store\PageController::class, 'unpublish'])
            ->name('montra.paginas.despublicar');
        Route::post('montra/paginas/{page}/descartar', [Admin\Store\PageController::class, 'discard'])
            ->name('montra.paginas.descartar');
        Route::post('montra/paginas/{page}/duplicar', [Admin\Store\PageController::class, 'duplicate'])
            ->name('montra.paginas.duplicar');
        Route::patch('montra/paginas/{page}/definicoes', [Admin\Store\PageController::class, 'updateSettings'])
            ->name('montra.paginas.definicoes');
        Route::post('montra/paginas/{page}/versoes/{revision}/repor', [Admin\Store\PageController::class, 'restore'])
            ->scopeBindings()
            ->name('montra.paginas.repor');
        Route::delete('montra/paginas/{page}', [Admin\Store\PageController::class, 'destroy'])
            ->name('montra.paginas.destroy');

        // A pagina dentro do iframe do editor: a unica do site que se deixa
        // emoldurar (pelo proprio site) — ver SecurityHeaders.
        Route::get('montra/preview/{page}', Admin\Store\PreviewController::class)
            ->name('montra.preview');

        // O seletor de produtos dos blocos (grelha manual).
        Route::get('montra/opcoes/produtos', [Admin\Store\PageController::class, 'products'])
            ->name('montra.opcoes.produtos');

        Route::get('montra/menus', [Admin\Store\MenuController::class, 'edit'])
            ->name('montra.menus.edit');
        Route::put('montra/menus/{location}', [Admin\Store\MenuController::class, 'update'])
            ->whereIn('location', ['header', 'footer'])
            ->name('montra.menus.update');
        Route::delete('montra/menus/{location}', [Admin\Store\MenuController::class, 'reset'])
            ->whereIn('location', ['header', 'footer'])
            ->name('montra.menus.reset');

        // A pagina antiga da biblioteca passou para a galeria de media
        // (/admin/media); as rotas JSON e de escrita ficam com o mesmo nome,
        // que o seletor de imagem do editor e a galeria usam.
        Route::get('montra/media', [Admin\Store\MediaController::class, 'index'])
            ->name('montra.media.index');
        Route::get('montra/media/lista', [Admin\Store\MediaController::class, 'list'])
            ->name('montra.media.lista');
        Route::post('montra/media', [Admin\Store\MediaController::class, 'store'])
            ->middleware('throttle:30,1')
            ->name('montra.media.store');
        Route::patch('montra/media/{media}', [Admin\Store\MediaController::class, 'update'])
            ->name('montra.media.update');
        Route::delete('montra/media/{media}', [Admin\Store\MediaController::class, 'destroy'])
            ->name('montra.media.destroy');

        // A galeria de media: todas as imagens da loja (biblioteca e
        // fotografias dos produtos) numa pagina. Carregar, o texto alternativo
        // e apagar uma usam as rotas da biblioteca acima.
        Route::get('media', [Admin\MediaGalleryController::class, 'index'])
            ->name('media.index');
        Route::delete('media/apagar', [Admin\MediaGalleryController::class, 'destroyMany'])
            ->name('media.apagar');

        // O tema mexe na marca toda: so o dono.
        Route::middleware('owner')->group(function (): void {
            Route::get('montra/tema', [Admin\Store\ThemeController::class, 'edit'])
                ->name('montra.tema.edit');
            Route::put('montra/tema', [Admin\Store\ThemeController::class, 'update'])
                ->name('montra.tema.update');
            Route::post('montra/tema/preview', [Admin\Store\ThemeController::class, 'preview'])
                ->name('montra.tema.preview');
            Route::delete('montra/tema', [Admin\Store\ThemeController::class, 'reset'])
                ->name('montra.tema.reset');
        });

        // Chaves de API do MCP. Cada visita e acao pede a password outra vez:
        // uma chave de escrita e uma sessao de admin que vive fora do browser.
        Route::middleware('password.confirm')->group(function (): void {
            Route::get('definicoes/chaves-api', [Admin\ApiKeyController::class, 'index'])
                ->name('chaves-api.index');
            Route::post('definicoes/chaves-api', [Admin\ApiKeyController::class, 'store'])
                ->middleware('throttle:10,1')
                ->name('chaves-api.store');
            Route::delete('definicoes/chaves-api/todas', [Admin\ApiKeyController::class, 'destroyAll'])
                ->name('chaves-api.destroy-all');
            Route::delete('definicoes/chaves-api/{key}', [Admin\ApiKeyController::class, 'destroy'])
                ->name('chaves-api.destroy');

            // Webhooks do Discord (alertas). Tambem com password: quem os
            // muda escolhe para onde vao os dados dos clientes.
            Route::get('definicoes/alertas', [Admin\AlertSettingsController::class, 'index'])
                ->name('alertas.index');
            Route::put('definicoes/alertas/{channel}/guardar', [Admin\AlertSettingsController::class, 'update'])
                ->whereIn('channel', AlertChannel::ALL)
                ->middleware('throttle:10,1')
                ->name('alertas.update');
            Route::delete('definicoes/alertas/{channel}/remover', [Admin\AlertSettingsController::class, 'destroy'])
                ->whereIn('channel', AlertChannel::ALL)
                ->name('alertas.destroy');
            Route::post('definicoes/alertas/{channel}/testar', [Admin\AlertSettingsController::class, 'test'])
                ->whereIn('channel', AlertChannel::ALL)
                ->middleware('throttle:10,1')
                ->name('alertas.test');

            // A loja da Etsy. Com password pela mesma razao: quem a liga
            // escolhe para onde vao os produtos e de onde entram encomendas.
            Route::get('definicoes/etsy', [Admin\EtsySettingsController::class, 'index'])
                ->name('etsy.index');
            Route::get('definicoes/etsy/ligar', [Admin\EtsySettingsController::class, 'connect'])
                ->middleware('throttle:10,1')
                ->name('etsy.ligar');
            Route::delete('definicoes/etsy/desligar', [Admin\EtsySettingsController::class, 'disconnect'])
                ->name('etsy.desligar');
            Route::post('definicoes/etsy/testar', [Admin\EtsySettingsController::class, 'test'])
                ->middleware('throttle:10,1')
                ->name('etsy.testar');
        });

        // O regresso do OAuth da Etsy, fora do grupo da password: o dono vem
        // de la, e o que o identifica e o `state` que ficou na sessao.
        Route::get('definicoes/etsy/callback', [Admin\EtsySettingsController::class, 'callback'])
            ->middleware('throttle:10,1')
            ->name('etsy.callback');

        // Os anuncios que a loja tem na Etsy, e a ligacao de cada um a um
        // produto. Sem password: aqui nao ha segredos, e ligar nao escreve
        // nada na Etsy.
        Route::get('etsy/anuncios', [Admin\EtsyListingController::class, 'index'])
            ->name('etsy.anuncios.index');
        Route::post('etsy/anuncios/{product}/ligar', [Admin\EtsyListingController::class, 'link'])
            ->name('etsy.anuncios.ligar');
        // withTrashed: o anuncio de um produto apagado tem de poder ser
        // libertado sem primeiro restaurar o produto.
        Route::delete('etsy/anuncios/{product}/desligar', [Admin\EtsyListingController::class, 'unlink'])
            ->withTrashed()
            ->name('etsy.anuncios.desligar');

        // Envios. Os ids (`profile`, `destination`, ...) sao os da Etsy, nao
        // modelos nossos: nada disto vive na base de dados. Um URI por acao,
        // pela mesma razao das definicoes (o Wayfinder).
        Route::prefix('etsy/envios')->name('etsy.envios.')->group(function (): void {
            Route::get('/', [Admin\EtsyShippingController::class, 'index'])->name('index');
            Route::patch('predefinicoes', [Admin\EtsyShippingController::class, 'saveDefaults'])->name('predefinicoes');

            Route::post('perfis/guardar', [Admin\EtsyShippingController::class, 'saveProfile'])->name('perfis.guardar');
            Route::delete('perfis/{profile}/apagar', [Admin\EtsyShippingController::class, 'deleteProfile'])
                ->where('profile', '[0-9]{1,18}')->name('perfis.apagar');
            Route::post('perfis/{profile}/aplicar', [Admin\EtsyShippingController::class, 'assign'])
                ->where('profile', '[0-9]{1,18}')->name('perfis.aplicar');

            Route::post('perfis/{profile}/destinos/guardar', [Admin\EtsyShippingController::class, 'saveDestination'])
                ->where('profile', '[0-9]{1,18}')->name('destinos.guardar');
            Route::delete('perfis/{profile}/destinos/{destination}/apagar', [Admin\EtsyShippingController::class, 'deleteDestination'])
                ->where(['profile' => '[0-9]{1,18}', 'destination' => '[0-9]{1,18}'])->name('destinos.apagar');

            Route::post('perfis/{profile}/upgrades/guardar', [Admin\EtsyShippingController::class, 'saveUpgrade'])
                ->where('profile', '[0-9]{1,18}')->name('upgrades.guardar');
            Route::delete('perfis/{profile}/upgrades/{upgrade}/apagar', [Admin\EtsyShippingController::class, 'deleteUpgrade'])
                ->where(['profile' => '[0-9]{1,18}', 'upgrade' => '[0-9]{1,18}'])->name('upgrades.apagar');

            Route::post('processamento/guardar', [Admin\EtsyShippingController::class, 'saveProcessing'])->name('processamento.guardar');
            Route::delete('processamento/{definition}/apagar', [Admin\EtsyShippingController::class, 'deleteProcessing'])
                ->where('definition', '[0-9]{1,18}')->name('processamento.apagar');

            Route::post('devolucoes/guardar', [Admin\EtsyShippingController::class, 'saveReturnPolicy'])->name('devolucoes.guardar');
            Route::delete('devolucoes/{policy}/apagar', [Admin\EtsyShippingController::class, 'deleteReturnPolicy'])
                ->where('policy', '[0-9]{1,18}')->name('devolucoes.apagar');
        });

        // A loja em si: textos publicos, seccoes, e a seccao de cada categoria.
        Route::prefix('etsy/loja')->name('etsy.loja.')->group(function (): void {
            Route::get('/', [Admin\EtsyShopController::class, 'index'])->name('index');
            Route::patch('textos', [Admin\EtsyShopController::class, 'updateTexts'])->name('textos');
            Route::patch('categorias', [Admin\EtsyShopController::class, 'saveSectionMap'])->name('categorias');
            Route::post('seccoes/guardar', [Admin\EtsyShopController::class, 'saveSection'])->name('seccoes.guardar');
            Route::delete('seccoes/{section}/apagar', [Admin\EtsyShopController::class, 'deleteSection'])
                ->where('section', '[0-9]{1,18}')->name('seccoes.apagar');
        });

        // As encomendas da Etsy entram sozinhas; isto e o "importar agora".
        Route::post('etsy/encomendas/importar', [Admin\EtsyOrderController::class, 'import'])
            ->name('etsy.encomendas.importar');
        // O envio de uma encomenda da Etsy, dito (outra vez) a Etsy.
        Route::post('encomendas/{order}/etsy/envio', [Admin\EtsyOrderController::class, 'ship'])
            ->name('encomendas.etsy.envio');

        // Precos e margens na Etsy. A pagina e so contas nossas; as
        // definicoes (margem, taxas, predefinicoes de um anuncio novo)
        // gravam-se ca.
        Route::prefix('etsy/precos')->name('etsy.precos.')->group(function (): void {
            Route::get('/', [Admin\EtsyPricingController::class, 'index'])->name('index');
            Route::patch('definicoes', [Admin\EtsyPricingController::class, 'update'])->name('definicoes');
        });

        // O formulario do produto tem pagina, ao contrario do dos materiais e
        // do das impressoras: sao seis seccoes, uma galeria, uma matriz de
        // variantes e uma ficha de variante por dentro — dentro de um modal, a
        // ficha da variante tinha de tomar conta do ecra todo para caber.
        //
        // Escritas a mao e antes do resource por causa do endereco: o
        // `Route::resource` dava `/produtos/create` e `/produtos/{id}/edit` em
        // ingles, e esta casa fala portugues nos URIs (`/restaurar`,
        // `/imagens`, `/variantes`).
        Route::get('produtos/novo', [Admin\ProductController::class, 'create'])
            ->name('produtos.create');
        Route::get('produtos/{product}/editar', [Admin\ProductController::class, 'edit'])
            ->name('produtos.edit');

        Route::resource('produtos', Admin\ProductController::class)
            ->parameters(['produtos' => 'product'])
            ->except(['show', 'create', 'edit']);

        // withTrashed: restaurar serve os arquivados e os apagados, e um
        // apagado nao se resolve pelo binding normal.
        Route::patch('produtos/{product}/restaurar', [Admin\ProductController::class, 'restore'])
            ->withTrashed()
            ->name('produtos.restaurar');

        // Apagar (reciclagem) tem URI proprio: o DELETE do resource acima
        // arquiva, e continua a arquivar.
        Route::delete('produtos/{product}/apagar', [Admin\ProductController::class, 'delete'])
            ->name('produtos.apagar');

        // O anuncio do produto na Etsy. Guardar fica ca; so o `enviar`
        // escreve na Etsy. Um produto apagado nao tem pagina (o binding
        // normal nao o encontra).
        Route::prefix('produtos/{product}/etsy')->name('produtos.etsy.')->group(function (): void {
            Route::get('/', [Admin\EtsyProductController::class, 'show'])->name('show');
            Route::put('guardar', [Admin\EtsyProductController::class, 'save'])->name('guardar');
            Route::post('enviar', [Admin\EtsyProductController::class, 'push'])->name('enviar');
            Route::post('video', [Admin\EtsyProductController::class, 'uploadVideo'])->name('video');
            Route::delete('video/remover', [Admin\EtsyProductController::class, 'removeVideo'])->name('video.remover');
            // Publicar custa a taxa da Etsy; apagar, la, nao se recupera. O
            // ecra pergunta antes das tres.
            Route::post('publicar', [Admin\EtsyProductController::class, 'publish'])->name('publicar');
            Route::post('desativar', [Admin\EtsyProductController::class, 'deactivate'])->name('desativar');
            Route::delete('apagar', [Admin\EtsyProductController::class, 'destroy'])->name('apagar');
        });

        // Fotografias: shallow como as variantes, mas com URIs proprios por
        // acao — o Wayfinder duplica chaves quando dois verbos partilham o
        // mesmo URI fora de um Route::resource.
        Route::post('produtos/{product}/imagens', [Admin\ProductImageController::class, 'store'])
            ->name('produtos.imagens.store');
        Route::patch('produtos/{product}/imagens/ordem', [Admin\ProductImageController::class, 'reorder'])
            ->name('produtos.imagens.ordem');
        Route::patch('imagens/{image}/principal', [Admin\ProductImageController::class, 'setPrimary'])
            ->name('imagens.principal');
        Route::patch('imagens/{image}', [Admin\ProductImageController::class, 'update'])
            ->name('imagens.update');
        Route::delete('imagens/{image}', [Admin\ProductImageController::class, 'destroy'])
            ->name('imagens.destroy');

        // Shallow: criar dentro do produto, editar/arquivar por
        // /admin/variantes/{variant}. Sem `create` nem `edit`: a ficha da
        // variante abre em gaveta na seccao "Variantes" da pagina do produto, e
        // o painel de custo dela vem da prop `pricing` que o
        // ProductController::edit serve.
        Route::resource('produtos.variantes', Admin\VariantController::class)
            ->parameters(['produtos' => 'product', 'variantes' => 'variant'])
            ->except(['show', 'index', 'create', 'edit'])
            ->shallow();

        // A seccao "Impressao": tempos e gramagens de todas as variantes
        // de uma vez, e os precos calculados a partir deles. Antes do resource
        // nao e preciso — `producao` e `precos` nao colidem com `{variant}`,
        // que so existe em /admin/variantes/{variant}.
        Route::patch('produtos/{product}/variantes/producao', [Admin\VariantProductionController::class, 'update'])
            ->name('produtos.variantes.producao');
        Route::post('produtos/{product}/variantes/precos', [Admin\VariantProductionController::class, 'applyPrices'])
            ->name('produtos.variantes.precos');
    });
});

require __DIR__.'/settings.php';

require __DIR__.'/store.php';
