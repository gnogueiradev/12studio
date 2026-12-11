<?php

use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Route;

// Historico encriptado como no resto do backoffice (revisao de seguranca de
// 2026-12-10; ver routes/web.php).
Route::middleware(['auth', 'inertia.encrypt'])->group(function () {
    // O Wayfinder ainda nao tipa o verbo QUERY incluido em Route::redirect().
    Route::any('settings', fn (): RedirectResponse => new RedirectResponse('/settings/profile'));

    // Pede a password ao abrir, e nao so ao guardar: pedida so no PATCH, a
    // volta da confirmacao perdia o que se tinha escrito (reverificacao de
    // 2026-11-28). Como a pagina de Seguranca.
    Route::get('settings/profile', [ProfileController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('profile.edit');
    // Pede a password outra vez: uma sessao roubada mudava o email da conta
    // e, com ele, o destino do proximo email de reset (revisao de seguranca
    // de 2026-11-27).
    Route::patch('settings/profile', [ProfileController::class, 'update'])
        ->middleware(RequirePassword::class)
        ->name('profile.update');
});

Route::middleware(['auth', 'verified', 'inertia.encrypt'])->group(function () {
    // Sem "apagar a minha conta": em /settings so entra a equipa (os clientes
    // tem a guarda `customer`), e uma conta da equipa tem historial
    // (encomendas, notas, auditoria). Sai pelo dono, em Equipa -> desativar.
    // Deixava tambem o dono apagar-se a si proprio e a loja ficava sem quem
    // gerisse a equipa (revisao de seguranca de 2026-12-10).

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');
});

/**
 * Ponto de descoberta que os gestores de passwords consultam para oferecer
 * "passar a passkey". Estava fora de TODO o middleware — anunciava a quem
 * passasse pelo site que existe um /settings/security, e portanto que ha contas
 * para atacar, enquanto a loja ainda esta fechada.
 *
 * Atras do cadeado nao perde utilidade: o EnsureLoginGate deixa passar quem ja
 * esta autenticado, que e exatamente quem tem passkeys para gerir. Quem nao
 * tem sessao nem cookie leva o mesmo 404 de qualquer rota inexistente.
 */
Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->middleware('login-gate')->name('well-known.passkeys');
