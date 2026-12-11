<?php

namespace App\Observers;

use App\Alerts\SecurityAlerts;
use App\Mail\StaffEmailChangedMail;
use App\Models\User;
use App\Services\ApiKeyService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Revoga todas as chaves de API (e ligacoes OAuth) de uma conta quando ela
 * muda de maneira que as torna suspeitas ou indevidas:
 *
 *   - mudou a password (pode ter sido por suspeita de fuga);
 *   - mudou o email, na equipa (e para la que vai o link de reposicao);
 *   - perdeu o admin, ou mudou de papel;
 *   - foi desativada.
 *
 * O EnsureAdmin ja recusaria um ex-admin a cada pedido; revogar e a segunda
 * camada, e a que sobrevive a um erro de configuracao das rotas.
 */
class UserSecurityObserver
{
    private const SENSITIVE = ['password', 'is_admin', 'staff_role', 'disabled_at'];

    public function __construct(
        private ApiKeyService $keys,
        private SecurityAlerts $alerts,
    ) {}

    public function updated(User $user): void
    {
        // O email de uma conta da equipa e o destino do proximo link de
        // reposicao: muda-lo e o primeiro passo de quem quer ficar com a
        // conta. Ate aqui nao deixava rasto nem matava as chaves (revisao de
        // seguranca de 2026-12-10). O dos clientes muda pelo backoffice e nao
        // tem chaves.
        $staffEmailChanged = $user->wasChanged('email') && $user->isStaff();

        if (! $user->wasChanged(self::SENSITIVE) && ! $staffEmailChanged) {
            return;
        }

        $revoked = $this->keys->revokeAll($user);

        // A password tem aviso proprio, venha de onde vier (definicoes, link
        // de reposicao, dono). O resto (papel, desativar) ja e avisado pelo
        // StaffService com o contexto — aqui so as chaves que morreram.
        if ($user->wasChanged('password')) {
            $this->alerts->passwordChanged($user, $revoked);
        } elseif ($user->wasChanged(self::SENSITIVE)) {
            $this->alerts->keysAutoRevoked($user, $revoked, $user->wasChanged('disabled_at') ? 'Conta desativada' : 'O papel mudou');
        }

        if ($staffEmailChanged) {
            // O "lembrar-me" de outros browsers deixa de valer: quem mudou o
            // email numa sessao roubada nao fica com as outras abertas.
            // O email antigo le-se antes: o saveQuietly() sincroniza o original.
            $previous = (string) $user->getOriginal('email');
            $user->forceFill(['remember_token' => Str::random(60)])->saveQuietly();

            $this->alerts->staffEmailChanged($user, $previous, $revoked);
            // E um aviso ao email ANTIGO: o unico que chega a pessoa certa se
            // a mudanca nao foi dela.
            $this->notifyPreviousEmail($user, $previous);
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
