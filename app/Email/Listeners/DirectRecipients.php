<?php

namespace App\Email\Listeners;

use App\Models\PromoCode;
use App\Models\User;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Os destinatarios de um email direto que contam para a supressao e para o
 * registo: os normalizados (`PromoCode::normalizeEmail`), sem repetidos e sem
 * as contas da equipa (`User::isStaff`), que nunca se bloqueiam nem se
 * registam.
 */
final class DirectRecipients
{
    /**
     * @return list<string>
     */
    public static function of(Email $message): array
    {
        $addresses = array_map(
            fn (Address $address): ?string => PromoCode::normalizeEmail($address->getAddress()),
            [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()],
        );

        $addresses = array_values(array_unique(array_filter($addresses, fn (?string $email): bool => $email !== null)));

        if ($addresses === []) {
            return [];
        }

        // A equipa e meia duzia de contas: compara-se em PHP, normalizado
        // como o resto, em vez de confiar na capitalizacao guardada.
        $staff = User::query()
            ->staff()
            ->whereNotNull('email')
            ->pluck('email')
            ->map(fn (string $email): ?string => PromoCode::normalizeEmail($email))
            ->filter()
            ->all();

        return array_values(array_diff($addresses, $staff));
    }
}
