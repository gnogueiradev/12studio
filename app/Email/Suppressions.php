<?php

namespace App\Email;

use App\Models\EmailSuppression;
use App\Models\PromoCode;

/**
 * A lista de supressao: quem nao recebe emails e porque. Uma linha por motivo.
 */
class Suppressions
{
    /**
     * Os motivos do mais forte para o mais fraco.
     */
    private const STRENGTH = [
        EmailSuppression::REASON_HARD_BOUNCE,
        EmailSuppression::REASON_COMPLAINT,
        EmailSuppression::REASON_ERASURE,
        EmailSuppression::REASON_MANUAL,
    ];

    /**
     * HMAC-SHA256 do email normalizado, com a APP_KEY. Um sha256 simples
     * revertia-se com um dicionario de emails.
     *
     * ATENCAO: rodar a APP_KEY muda todos os hashes e deixa os apagamentos
     * (que so guardam o hash) sem efeito. Fica nas notas de deploy.
     */
    public static function hash(string $email): string
    {
        return hash_hmac('sha256', (string) PromoCode::normalizeEmail($email), (string) config('app.key'));
    }

    public function suppress(string $email, string $reason, ?string $source = null): void
    {
        $hash = self::hash($email);
        $erasure = $reason === EmailSuppression::REASON_ERASURE;

        EmailSuppression::query()->firstOrCreate(
            ['email_hash' => $hash, 'reason' => $reason],
            [
                'email' => $erasure ? null : PromoCode::normalizeEmail($email),
                'source' => $source,
            ],
        );

        // Apagar e esquecer: nenhuma linha desta pessoa guarda o endereco.
        if ($erasure) {
            EmailSuppression::query()->where('email_hash', $hash)->update(['email' => null]);
        }
    }

    public function blocks(string $email, string $family): bool
    {
        if ($family === EmailFamily::INTERNAL) {
            return false;
        }

        $query = EmailSuppression::query()->where('email_hash', self::hash($email));

        // Nos transacionais so um hard_bounce bloqueia: ninguem fica sem a
        // fatura por se ter queixado de uma newsletter.
        if ($family === EmailFamily::TRANSACTIONAL) {
            $query->where('reason', EmailSuppression::REASON_HARD_BOUNCE);
        }

        return $query->exists();
    }

    public function reasonFor(string $email): ?string
    {
        $reasons = EmailSuppression::query()
            ->where('email_hash', self::hash($email))
            ->pluck('reason')
            ->all();

        foreach (self::STRENGTH as $reason) {
            if (in_array($reason, $reasons, true)) {
                return $reason;
            }
        }

        return null;
    }

    public function lift(string $email, string $reason): void
    {
        EmailSuppression::query()
            ->where('email_hash', self::hash($email))
            ->where('reason', $reason)
            ->delete();
    }
}
