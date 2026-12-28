<?php

use App\Http\Controllers\ShippingSwitchPaymentController;
use App\Http\Controllers\Store\CartController;
use App\Http\Controllers\Store\CartRecoveryController;
use App\Http\Controllers\Store\CatalogController;
use App\Http\Controllers\Store\CheckoutController;
use App\Http\Controllers\Store\ConversationController;
use App\Http\Controllers\Store\CookieConsentController;
use App\Http\Controllers\Store\CustomerAccountController;
use App\Http\Controllers\Store\CustomerLoginController;
use App\Http\Controllers\Store\CustomerRegistrationController;
use App\Http\Controllers\Store\EmailLinkController;
use App\Http\Controllers\Store\GoogleLoginController;
use App\Http\Controllers\Store\LandingPageController;
use App\Http\Controllers\Store\NewsletterPreferencesController;
use App\Http\Controllers\Store\NewsletterSignupController;
use App\Http\Controllers\Store\NewsletterSubscriptionController;
use App\Http\Controllers\Store\PageController;
use App\Http\Controllers\Store\ProductController;
use App\Http\Controllers\Store\ProductReviewController;
use App\Http\Controllers\Store\PurchaseController;
use App\Http\Controllers\Store\ReminderOptOutController;
use App\Http\Controllers\Store\ShippingAbroadController;
use App\Http\Controllers\Store\StockAlertController;
use App\Http\Controllers\Store\UnsubscribeController;
use App\Http\Controllers\Store\VisitBeaconController;
use App\Http\Controllers\Store\WithdrawalController;
use App\Http\Middleware\EnsureAccountUsable;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetStoreLocale;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/*
|--------------------------------------------------------------------------
| Montra publica
|--------------------------------------------------------------------------
|
| As mesmas rotas duas vezes, a partir de um so closure: no idioma por
| omissao, na raiz e com os nomes de sempre ('home', 'store.about'), e nos
| outros com o prefixo do idioma ('/en', nomes 'i18n.*'). Assim cada idioma
| tem o seu endereco sem haver nada calculado no arranque — o route:cache
| continua a funcionar —, e os controladores nao sabem que o idioma existe
| (o SetStoreLocale tira-lhes o parametro).
|
| Carregado no fim do routes/web.php, e as landing pages do construtor (um
| '/{slug}' solto) no fim deste: sao as ultimas a ser tentadas.
|
*/

// `store.campaign`: de onde chegou o visitante (UTMs), para a encomenda
// (App\Marketing\CampaignOrigin).
$middleware = ['store.locale', 'store.shared', 'store.open', 'store.campaign'];

$storefront = function (): void {
    Route::get('/', PageController::class)->defaults('page', 'home')->name('home');

    // Catalogo, categorias e produtos (templates do construtor).
    Route::get('produtos', [CatalogController::class, 'index'])->name('store.catalog');
    Route::get('categoria/{slug}', [CatalogController::class, 'category'])->name('store.category');
    Route::get('produtos/{slug}', ProductController::class)->name('store.product');

    // Conversas com a loja (sem conta): abrir pelos formularios da montra, e
    // depois o link privado. Os limites estao no AppServiceProvider.
    Route::post('conversas', [ConversationController::class, 'store'])
        ->middleware('throttle:conversations')
        ->name('store.conversations.store');

    // O carrinho: so existe com as compras ligadas (`shop.open`, 404 se nao).
    // Uma URI por acao, para o Wayfinder. O limite 'cart' esta no AppServiceProvider.
    Route::middleware('shop.open')->group(function (): void {
        Route::get('carrinho', [CartController::class, 'show'])->name('store.cart');
        Route::post('carrinho/itens', [CartController::class, 'add'])
            ->middleware('throttle:cart')
            ->name('store.cart.add');
        Route::patch('carrinho/itens/{item}/quantidade', [CartController::class, 'update'])
            ->where('item', '[0-9]{1,18}')
            ->middleware('throttle:cart')
            ->name('store.cart.update');
        Route::patch('carrinho/itens/{item}/personalizacao', [CartController::class, 'personalize'])
            ->where('item', '[0-9]{1,18}')
            ->middleware('throttle:cart')
            ->name('store.cart.personalize');
        Route::delete('carrinho/itens/{item}/remover', [CartController::class, 'remove'])
            ->where('item', '[0-9]{1,18}')
            ->middleware('throttle:cart')
            ->name('store.cart.remove');
        Route::post('carrinho/codigo', [CartController::class, 'promo'])
            ->middleware(['throttle:cart', 'throttle:promo'])
            ->name('store.cart.promo');
        Route::delete('carrinho/codigo/remover', [CartController::class, 'removePromo'])
            ->middleware('throttle:cart')
            ->name('store.cart.promo.remove');
        // O brinde da campanha em vigor: so uma opcao do escalao atingido.
        // Com um email e um codigo, a resposta diz se esse email ja usou o
        // codigo: partilha o teto do /carrinho/codigo e do /finalizar/codigo.
        Route::post('carrinho/brinde', [CartController::class, 'gift'])
            ->middleware(['throttle:cart', 'throttle:promo'])
            ->name('store.cart.gift');

        // A compra: abrir nao cria nada; o "Pagar" congela-a e abre o Stripe.
        // `inertia.encrypt`: os dados de quem compra nao ficam em claro no
        // historico do browser (revisao de seguranca de 2026-12-10).
        Route::get('finalizar', [CheckoutController::class, 'show'])
            ->middleware('inertia.encrypt')
            ->name('store.checkout');
        Route::post('finalizar/codigo', [CheckoutController::class, 'promo'])
            ->middleware(['throttle:cart', 'throttle:promo'])
            ->name('store.checkout.promo');
        // O 1.o passo: grava o email no carrinho (e a caixa do lembrete).
        Route::post('finalizar/email', [CheckoutController::class, 'email'])
            ->middleware(['throttle:checkout-email', 'throttle:cart'])
            ->name('store.checkout.email');
        Route::post('finalizar/pagar', [CheckoutController::class, 'pay'])
            ->middleware('throttle:checkout')
            ->name('store.checkout.pay');
        // Moras fora de Portugal? Abre uma conversa com o carrinho e a morada
        // para a loja responder com os portes (ShippingAbroadController).
        Route::post('finalizar/fora-de-portugal', [ShippingAbroadController::class, 'store'])
            ->middleware('throttle:conversations')
            ->name('store.checkout.abroad');

        // Entrar na conta de cliente: email e palavra-passe. O "Esqueci-me"
        // manda um link; abrir o link (GET) so mostra o formulario, quem grava
        // a palavra-passe nova e o POST. Os limites estao no AppServiceProvider.
        Route::get('entrar', [CustomerLoginController::class, 'show'])->name('store.login');
        Route::post('entrar', [CustomerLoginController::class, 'login'])
            ->middleware('throttle:customer-password')
            ->name('store.login.attempt');
        Route::get('entrar/recuperar', [CustomerLoginController::class, 'forgot'])->name('store.login.forgot');
        Route::post('entrar/enviar', [CustomerLoginController::class, 'send'])
            ->middleware('throttle:customer-login')
            ->name('store.login.send');
        Route::get('entrar/{token}', [CustomerLoginController::class, 'confirm'])
            ->where('token', '[A-Za-z0-9]{64}')
            ->name('store.login.confirm');
        Route::post('entrar/{token}/confirmar', [CustomerLoginController::class, 'enter'])
            ->where('token', '[A-Za-z0-9]{64}')
            ->middleware('throttle:login-link-enter')
            ->name('store.login.enter');

        // Criar conta: a resposta e sempre a mesma, e a conta so funciona
        // depois de confirmar o email (CustomerRegistrations). O link do email
        // so mostra a pagina; ativar pede a palavra-passe escolhida.
        Route::get('criar-conta', [CustomerRegistrationController::class, 'show'])->name('store.register');
        Route::post('criar-conta', [CustomerRegistrationController::class, 'store'])
            ->middleware('throttle:customer-login')
            ->name('store.register.store');
        Route::post('criar-conta/reenviar', [CustomerRegistrationController::class, 'resend'])
            ->middleware('throttle:customer-login')
            ->name('store.register.resend');
        Route::get('criar-conta/{token}', [CustomerRegistrationController::class, 'confirm'])
            ->where('token', '[A-Za-z0-9]{64}')
            ->name('store.register.confirm');
        Route::post('criar-conta/{token}/ativar', [CustomerRegistrationController::class, 'activate'])
            ->where('token', '[A-Za-z0-9]{64}')
            ->middleware('throttle:login-link-enter')
            ->name('store.register.activate');

        // Entrar com o Google: o POST leva a caixa da newsletter e manda para
        // o Google. O regresso esta la em baixo, uma so vez e sem idioma.
        Route::post('entrar/google', [GoogleLoginController::class, 'redirect'])
            ->middleware('throttle:google-login')
            ->name('store.login.google');

        // "Avisa-me quando voltar", numa variante esgotada. Responde sempre o
        // mesmo (StockAlertController). O limite 'stock-alert' esta no
        // AppServiceProvider.
        Route::post('avisar-stock/{variant}', StockAlertController::class)
            ->where('variant', '[0-9]{1,18}')
            ->middleware('throttle:stock-alert')
            ->name('store.stock-alert');
    });

    // Sair nunca da 404: fora do `shop.open`, para se poder sair com as
    // compras desligadas (e antes do '/{slug}' das landing pages).
    Route::post('conta/sair', [CustomerLoginController::class, 'logout'])->name('store.logout');

    // A conta do cliente: so com sessao da guarda `customer`. O `customer.usable`
    // tira a sessao a quem foi desativado ou passou a equipa. Uma URI por acao.
    // `inertia.encrypt` (revisao de seguranca de 2026-12-10): o NIF, o
    // telefone e a morada nao ficam em claro no `history.state` do browser.
    Route::middleware(['shop.open', 'auth:customer', 'customer.usable', 'inertia.encrypt'])->group(function (): void {
        Route::get('conta', [CustomerAccountController::class, 'show'])->name('store.account');
        Route::get('conta/encomendas/{number}', [CustomerAccountController::class, 'order'])
            ->name('store.account.order');
        Route::patch('conta/dados', [CustomerAccountController::class, 'updateDetails'])
            ->name('store.account.details');
        Route::patch('conta/ofertas', [CustomerAccountController::class, 'updateOffers'])
            ->name('store.account.offers');
        Route::patch('conta/newsletter', [CustomerAccountController::class, 'updateNewsletter'])
            ->name('store.account.newsletter');
        Route::patch('conta/palavra-passe', [CustomerAccountController::class, 'updatePassword'])
            ->middleware('throttle:customer-password')
            ->name('store.account.password');
        Route::post('conta/encomendas/{number}/comprar-outra-vez', [CustomerAccountController::class, 'reorder'])
            ->middleware('throttle:cart')
            ->name('store.account.reorder');
    });

    // Paginas de sistema montadas por blocos (App\PageBuilder).
    foreach ([
        'about' => 'sobre',
        'custom' => 'personalizado',
        'contact' => 'contacto',
        'faq' => 'faq',
        'terms' => 'termos',
        'privacy' => 'privacidade',
        'shipping' => 'envios-e-devolucoes',
    ] as $key => $path) {
        Route::get($path, PageController::class)->defaults('page', $key)->name("store.$key");
    }
};

// O link privado das conversas: fora do `store.open`. Uma conversa ja aberta
// continua a funcionar com a montra fechada (antes do lancamento, ferias) — o
// link nunca expira enquanto a conversa existir.
$privatePages = function (): void {
    Route::middleware(['signed:relative', 'throttle:30,1'])->group(function (): void {
        Route::get('avaliar-compra/{order}', [ProductReviewController::class, 'show'])
            ->where('order', '[0-9]{1,18}')->defaults(SetStoreLocale::FALLS_BACK, true)->name('store.product-reviews.show');
        Route::post('avaliar-compra/{order}', [ProductReviewController::class, 'store'])
            ->where('order', '[0-9]{1,18}')->defaults(SetStoreLocale::FALLS_BACK, true)->name('store.product-reviews.store');
    });
    Route::get('conversa', [ConversationController::class, 'lost'])->name('store.conversations.lost');
    Route::post('conversa/reenviar', [ConversationController::class, 'resend'])
        ->middleware('throttle:conversation-resend')
        ->name('store.conversations.resend');
    Route::get('conversa/{token}', [ConversationController::class, 'show'])
        ->where('token', '[A-Za-z0-9]{1,64}')
        ->name('store.conversation');
    Route::post('conversa/{token}/responder', [ConversationController::class, 'reply'])
        ->where('token', '[A-Za-z0-9]{1,64}')
        ->middleware('throttle:conversation-reply')
        ->name('store.conversation.reply');
    Route::get('conversa/{token}/anexos/{attachment}', [ConversationController::class, 'attachment'])
        ->where('token', '[A-Za-z0-9]{1,64}')
        ->name('store.conversation.attachment');

    // O direito de livre resolucao: fora do `store.open`, porque quem comprou
    // tem 14 dias para desistir mesmo que a montra feche entretanto.
    Route::get('livre-resolucao', [WithdrawalController::class, 'show'])->name('store.withdrawal');
    Route::post('livre-resolucao', [WithdrawalController::class, 'store'])
        ->middleware('throttle:conversations')
        ->name('store.withdrawal.store');

    // Os portes de uma proposta de envio por CTT (entrega em mao que nao se
    // combinou): o link dos emails, com o idioma da encomenda. Fora do
    // `store.open`, como a compra. O POST fala com o Stripe, dai o throttle.
    Route::get('portes/{token}', [ShippingSwitchPaymentController::class, 'show'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->name('store.shipping-switch');
    Route::post('portes/{token}', [ShippingSwitchPaymentController::class, 'pay'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:payment-link')
        ->name('store.shipping-switch.pay');

    // Onde o Stripe devolve o cliente: quem pagou ve a sua compra mesmo que
    // a montra se desligue depois. So le.
    Route::get('compra/{token}', [PurchaseController::class, 'show'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->name('store.purchase');

    // "Guarda os teus dados": manda o link de entrada para o email da compra.
    Route::post('compra/{token}/conta', [PurchaseController::class, 'saveAccount'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:customer-login')
        ->name('store.purchase.account');

    // "Quero a newsletter": o email da compra nao esta provado, por isso fica
    // por confirmar e recebe o link. O limite e o mesmo da entrada por link.
    Route::post('compra/{token}/newsletter', [PurchaseController::class, 'joinNewsletter'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:customer-login')
        ->name('store.purchase.newsletter');

    // Deixar de receber ofertas, pelo link dos emails. O mesmo endereco para
    // o GET (a pagina com o botao) e o POST (a recusa de um clique do RFC
    // 8058, que vai para o endereco do List-Unsubscribe e chega sem token de
    // CSRF). Assinado sobre o caminho (RepeatOffers::unsubscribeUrl).
    //
    // Estas rotas e as da newsletter abaixo levam `SetStoreLocale::FALLS_BACK`:
    // com o prefixo de uma lingua que a loja desligou depois de o email sair,
    // abrem na de omissao em vez de dar 404.
    Route::get('ofertas/sair/{user}', [UnsubscribeController::class, 'show'])
        ->where('user', '[0-9]{1,18}')
        ->middleware(['signed:relative', 'throttle:newsletter-links'])
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.offers.unsubscribe');
    Route::post('ofertas/sair/{user}', [UnsubscribeController::class, 'store'])
        ->where('user', '[0-9]{1,18}')
        ->middleware('signed:relative')
        // O servico de email envia o POST sem token CSRF (RFC 8058).
        ->withoutMiddleware(PreventRequestForgery::class)
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.offers.unsubscribe.store');

    // "Nao quero mais lembretes" (o lembrete unico do carrinho): o mesmo
    // desenho das ofertas, assinado sobre o caminho, com a corrida do email.
    Route::get('lembretes/sair/{run}', [ReminderOptOutController::class, 'show'])
        ->where('run', '[0-9]{1,18}')
        ->middleware(['signed:relative', 'throttle:newsletter-links'])
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.reminders.unsubscribe');
    Route::post('lembretes/sair/{run}', [ReminderOptOutController::class, 'store'])
        ->where('run', '[0-9]{1,18}')
        ->middleware('signed:relative')
        // O servico de email envia o POST sem token CSRF (RFC 8058).
        ->withoutMiddleware(PreventRequestForgery::class)
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.reminders.unsubscribe.store');

    // A inscricao no rodape da montra (`NewsletterSignupController`): tambem
    // fora do `shop.open`; o limite esta no AppServiceProvider.
    Route::post('newsletter', NewsletterSignupController::class)
        ->middleware('throttle:newsletter-signup')
        ->name('store.newsletter.signup');

    // A newsletter: confirmar a inscricao (o segredo no endereco; o GET so
    // mostra o botao) e sair (assinado, o POST e a recusa de um clique).
    // Tambem fora do `shop.open`.
    Route::get('newsletter/confirmar/{token}', [NewsletterSubscriptionController::class, 'confirm'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:newsletter-links')
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.newsletter.confirm');
    Route::post('newsletter/confirmar/{token}', [NewsletterSubscriptionController::class, 'confirmStore'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:newsletter-links')
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.newsletter.confirm.store');
    Route::get('newsletter/sair/{subscription}', [NewsletterSubscriptionController::class, 'unsubscribe'])
        ->where('subscription', '[0-9]{1,18}')
        ->middleware(['signed:relative', 'throttle:newsletter-links'])
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.newsletter.unsubscribe');
    Route::post('newsletter/sair/{subscription}', [NewsletterSubscriptionController::class, 'unsubscribeStore'])
        ->where('subscription', '[0-9]{1,18}')
        // Sem limitador: e a recusa de um clique (RFC 8058), que os fornecedores
        // de email fazem de IPs partilhados; perder uma saida e um incumprimento.
        ->middleware('signed:relative')
        ->withoutMiddleware(PreventRequestForgery::class)
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.newsletter.unsubscribe.store');

    // O centro de preferencias (os temas da newsletter): assinado como o sair,
    // sem sessao nem CSRF; o GET mostra, o POST grava. Fora do `shop.open`.
    Route::get('email/preferencias/{subscription}', [NewsletterPreferencesController::class, 'show'])
        ->where('subscription', '[0-9]{1,18}')
        ->middleware(['signed:relative', 'throttle:newsletter-links'])
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.newsletter.preferences');
    Route::post('email/preferencias/{subscription}', [NewsletterPreferencesController::class, 'store'])
        ->where('subscription', '[0-9]{1,18}')
        ->middleware(['signed:relative', 'throttle:newsletter-links'])
        ->withoutMiddleware(PreventRequestForgery::class)
        ->defaults(SetStoreLocale::FALLS_BACK, true)
        ->name('store.newsletter.preferences.store');
};

// Um endereco de landing: minusculas, numeros e hifens (PageBuilderService).
$slug = '[a-z0-9]+(?:-[a-z0-9]+)*';

$locales = implode('|', array_diff(
    array_keys((array) config('locales.available')),
    [config('locales.default')],
));

// As paginas privadas (conversa, compra, avaliar a compra) levam dados
// pessoais: historico do Inertia encriptado (revisao de seguranca de
// 2026-12-10).
Route::middleware(['store.locale', 'store.shared', 'inertia.encrypt'])->group($privatePages);
Route::prefix('{locale}')
    ->where(['locale' => $locales])
    ->name('i18n.')
    ->middleware(['store.locale', 'store.shared', 'inertia.encrypt'])
    ->group($privatePages);

Route::middleware($middleware)->group($storefront);

// A escolha do aviso de cookies (App\Store\CookieConsent): sem idioma, e
// fora do `store.open`, porque o aviso tambem aparece ao dono na montra
// fechada. Responde JSON; o CSRF vem do X-XSRF-TOKEN (postJson).
Route::post('cookies', CookieConsentController::class)
    ->middleware('throttle:cookie-consent')
    ->name('store.cookies');

// O beacon das visitas (`VisitBeaconController`): sem idioma, fora do
// `store.open`, sem sessao nem CSRF (como `e/{token}`); o EncryptCookies
// fica para ler o cookie do consentimento. Responde sempre 204.
Route::post('v', VisitBeaconController::class)
    ->middleware('throttle:visit-beacon')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        AuthenticateSession::class,
        EnsureAccountUsable::class,
        HandleInertiaRequests::class,
    ])
    ->name('store.visit');

// O link do email do pagamento abandonado: volta a encher o carrinho com o
// que um checkout levava. Sem prefixo de idioma (o do aviso e o do checkout)
// e sem sessao; assinado sobre o caminho, com prazo
// (AbandonedPaymentAutomation::recoveryUrl). Antes das landing pages.
Route::get('carrinho/recuperar/{checkout}', CartRecoveryController::class)
    ->where('checkout', '[0-9]{1,18}')
    ->middleware([...$middleware, 'shop.open', 'signed:relative', 'throttle:cart'])
    ->name('store.cart.recover-checkout');

// O link do email do carrinho abandonado: copia as linhas de um carrinho
// guardado para o do cookie (o token do guardado nunca vai para o browser).
// Como o de cima: sem idioma, sem sessao, assinado sobre o caminho, com
// prazo (AbandonedCartAutomation::recoveryUrl).
Route::get('carrinho/retomar/{cart}', [CartRecoveryController::class, 'cart'])
    ->where('cart', '[0-9]{1,18}')
    ->middleware([...$middleware, 'shop.open', 'signed:relative', 'throttle:cart'])
    ->name('store.cart.recover-cart');

// Os links dos emails para o site: contam o clique e redirecionam. Um so
// endereco, sem idioma, fora do `store.open` e do `shop.open` (um email
// antigo abre com a loja fechada) e antes das landing pages (`e` casa com o
// padrao do endereco). Sem sessao, CSRF nem conta: um clique de um browser
// novo nao pode criar uma sessao nem pôr cookies (so le o do carrinho, por
// isso o EncryptCookies fica). O token aceita um pouco de pontuacao no fim
// (`/e/<token>.`, `/e/<token>)`), que um cliente de email cola a um link em
// texto: o controlador tira-a. O limite `email-links` vive no controlador:
// acima dele, quem clica segue na mesma, so nao conta.
Route::get('e/{token}', EmailLinkController::class)
    ->where('token', '[A-Za-z0-9]+[.,;:!?)\]\'"]{0,4}')
    ->withoutMiddleware([
        StartSession::class,
        ShareErrorsFromSession::class,
        PreventRequestForgery::class,
        AuthenticateSession::class,
        EnsureAccountUsable::class,
        HandleInertiaRequests::class,
    ])
    ->name('store.email-link');

// Onde o Google devolve quem entrou: um so endereco, sem prefixo de idioma,
// para registar na consola do Google. O idioma vem da sessao (o POST de
// `store.login.google` guardou-o). Antes das landing pages.
Route::get('entrar/google/retorno', [GoogleLoginController::class, 'callback'])
    ->middleware([...$middleware, 'shop.open'])
    ->name('store.login.google.callback');

Route::prefix('{locale}')
    ->where(['locale' => $locales])
    ->name('i18n.')
    ->middleware($middleware)
    ->group(function () use ($storefront, $slug): void {
        $storefront();

        Route::get('{slug}', LandingPageController::class)->where('slug', $slug)->name('store.landing');
    });

Route::get('{slug}', LandingPageController::class)
    ->where('slug', $slug)
    ->middleware($middleware)
    ->name('store.landing');
