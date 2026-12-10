<?php

namespace App\Observers;

use App\Alerts\SecurityAlerts;
use App\Mail\StaffEmailChangedMail;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Support\Facades\Mail;

/**
 * Revoga todas as chaves de API (e ligacoes OAuth) de uma conta quando ela
 * muda de maneira que as torna suspeitas ou indevidas:
 *
 *   - mudou a password (pode ter sido por suspeita de fuga);
 *   - mudou o email (e para la que vai o link de reposicao de password);
 *   - perdeu o admin, ou mudou de papel;
 *   - foi desativada.
 *
 * O EnsureAdmin ja recusaria um ex-admin a cada pedido; revogar e a segunda
 * camada, e a que sobrevive a um erro de configuracao das rotas.
 */
class UserSecurityObserver
{
    private const SENSITIVE = ['password', 'email', 'is_admin', 'staff_role', 'disabled_at'];

    public function __construct(
        private ApiKeyService $keys,
        private SecurityAlerts $alerts,
    ) {}

    public function updated(User $user): void
    {
        if (! $user->wasChanged(self::SENSITIVE)) {
            return;
        }

        // O email so conta na equipa: um cliente que o muda na conta da loja
        // nao tem chaves nem lugar no #seguranca.
        $emailChanged = $user->wasChanged('email') && $user->isStaff();

        if (! $emailChanged && ! $user->wasChanged(array_diff(self::SENSITIVE, ['email']))) {
            return;
        }

        $revoked = $this->keys->revokeAll($user);

        // Email de uma conta da equipa sem rasto nenhum (revisao de seguranca
        // de 2026-12-10): alerta no #seguranca, de onde quer que venha
        // (perfil do dono, /admin/utilizadores), e um aviso ao email ANTIGO —
        // o unico que chega a pessoa certa se a mudanca nao foi dela.
        if ($emailChanged) {
            $previous = (string) $user->getOriginal('email');

            $this->alerts->emailChanged($user, $previous, $user->wasChanged('password') ? 0 : $revoked);
            $this->notifyPreviousEmail($user, $previous);
        }

        // A password tem aviso proprio, venha de onde vier (definicoes, link
        // de reposicao, dono). O resto (papel, desativar) ja e avisado pelo
        // StaffService com o contexto — aqui so as chaves que morreram.
        if ($user->wasChanged('password')) {
            $this->alerts->passwordChanged($user, $revoked);
        } elseif (! $emailChanged) {
            $this->alerts->keysAutoRevoked($user, $revoked, $user->wasChanged('disabled_at') ? 'Conta desativada' : 'O papel mudou');
        }
    }

    private function notifyPreviousEmail(User $user, string $previous): void
    {
        if ($previous === '') {
            return;
        }

        $actor = auth()->user();

        Mail::to($previous)->send(new StaffEmailChangedMail(
            staffName: (string) $user->name,
            previousEmail: $previous,
            newEmail: (string) $user->email,
            by: match (true) {
                ! $actor instanceof User => 'sistema',
                $actor->is($user) => 'tu, nas definições da conta',
                default => "{$actor->name}, em Utilizadores",
            },
            isOwner: (bool) $user->is_owner,
        ));
    }
}
