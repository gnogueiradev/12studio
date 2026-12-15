<?php

namespace App\Email;

use App\Models\EmailSuppression;
use App\Models\PromoCode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
        // Um endereco em branco nao e ninguem: todos colidiam no mesmo hash.
        $normalized = PromoCode::normalizeEmail($email);
        if ($normalized === null) {
            return;
        }

        $hash = self::hash($email);
        $erasure = $reason === EmailSuppression::REASON_ERASURE;

        // Atomico: ou ficam a criada e as outras sem email, ou nada. O
        // createOrFirst tolera dois webhooks em simultaneo (o indice unico
        // decide, o perdedor le a linha do vencedor).
        DB::transaction(function () use ($hash, $reason, $source, $normalized, $erasure): void {
            // Depois de apagada, a pessoa nunca mais volta a ter o endereco
            // guardado: um bounce tardio cria a linha so com o hash.
            $forgotten = $erasure || EmailSuppression::query()
                ->where('email_hash', $hash)
                ->where('reason', EmailSuppression::REASON_ERASURE)
                ->exists();

            $row = EmailSuppression::query()->createOrFirst(
                ['email_hash' => $hash, 'reason' => $reason],
                [
                    'email' => $forgotten ? null : $normalized,
                    'source' => $source,
                ],
            );

            // Uma nova erasure sobre a antiga renova a hora: `erasedAt` le a
            // ultima, e um consentimento anterior a ela ja nao conta.
            if ($erasure && ! $row->wasRecentlyCreated) {
                $row->touch();
            }

            // Apagar e esquecer: nenhuma linha desta pessoa guarda o endereco.
            // Volta-se a ver depois do insert: uma erasure que entrou entre a
            // verificacao de cima e o insert deixava a linha nova com o email.
            $erased = $erasure || EmailSuppression::query()
                ->where('email_hash', $hash)
                ->where('reason', EmailSuppression::REASON_ERASURE)
                ->exists();

            if ($erased) {
                // Sem tocar o `updated_at`: o da erasure e a hora do apagamento.
                EmailSuppression::query()->where('email_hash', $hash)->toBase()->update(['email' => null]);
            }
        });
    }

    public function blocks(string $email, string $family): bool
    {
        $query = self::blocking($family);

        if ($query === null || PromoCode::normalizeEmail($email) === null) {
            return false;
        }

        return $query->where('email_hash', self::hash($email))->exists();
    }

    /**
     * Os hashes que bloqueiam esta familia, lidos de uma vez, para quem conta
     * ou filtra muitos emails sem uma consulta por email (os destinatarios de
     * uma campanha). Diz sempre o mesmo que o `blocks`:
     * `isset(blockedHashes($family)[hash($email)])`.
     *
     * @return array<string, true>
     */
    public function blockedHashes(string $family): array
    {
        $query = self::blocking($family);

        if ($query === null) {
            return [];
        }

        $hashes = [];

        foreach ($query->pluck('email_hash') as $hash) {
            $hashes[(string) $hash] = true;
        }

        return $hashes;
    }

    /**
     * As supressoes que bloqueiam esta familia: a regra unica, que o `blocks`
     * e o `blockedHashes` usam. Null: nenhuma (a equipa e as chaves API nunca
     * se bloqueiam).
     *
     * @return Builder<EmailSuppression>|null
     */
    private static function blocking(string $family): ?Builder
    {
        if ($family === EmailFamily::INTERNAL) {
            return null;
        }

        $query = EmailSuppression::query();

        // Nos transacionais so um hard_bounce bloqueia: ninguem fica sem a
        // fatura por se ter queixado de uma newsletter.
        if ($family === EmailFamily::TRANSACTIONAL) {
            $query->where('reason', EmailSuppression::REASON_HARD_BOUNCE);
        }

        // Nos lembretes a erasure nao bloqueia aqui: depois de apagada, so um
        // consentimento provado e posterior volta a deixar sair, e isso
        // decide-o a ReminderPermission (com `erasedAt`).
        if ($family === EmailFamily::REMINDER) {
            $query->where('reason', '!=', EmailSuppression::REASON_ERASURE);
        }

        return $query;
    }

    public function reasonFor(string $email): ?string
    {
        if (PromoCode::normalizeEmail($email) === null) {
            return null;
        }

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

    /**
     * Se o endereco foi apagado (RGPD). Pergunta-se a parte do `reasonFor`:
     * um hard_bounce e mais forte e esconderia a erasure.
     */
    public function erased(string $email): bool
    {
        if (PromoCode::normalizeEmail($email) === null) {
            return false;
        }

        return EmailSuppression::query()
            ->where('email_hash', self::hash($email))
            ->where('reason', EmailSuppression::REASON_ERASURE)
            ->exists();
    }

    /**
     * Quando o endereco foi apagado (RGPD) pela ultima vez, ou null se nunca
     * o foi. Uma linha por motivo: um novo apagamento renova o `updated_at`
     * da mesma linha (`suppress`), e e esse o momento que conta.
     */
    public function erasedAt(string $email): ?CarbonImmutable
    {
        if (PromoCode::normalizeEmail($email) === null) {
            return null;
        }

        /** @var EmailSuppression|null $row */
        $row = EmailSuppression::query()
            ->where('email_hash', self::hash($email))
            ->where('reason', EmailSuppression::REASON_ERASURE)
            ->orderByDesc('id')
            ->first();

        if ($row === null) {
            return null;
        }

        // As colunas aceitam null: nunca falhar aberto (um apagamento sem hora
        // continua a ser um apagamento).
        $moments = array_filter([$row->updated_at, $row->created_at]);

        return $moments === [] ? CarbonImmutable::now() : max($moments);
    }

    /**
     * Levantar a ERASURE significa que as supressoes seguintes voltam a
     * guardar o endereco: so se usa quando a pessoa o da outra vez, com uma
     * nova subscricao confirmada.
     */
    public function lift(string $email, string $reason): void
    {
        if (PromoCode::normalizeEmail($email) === null) {
            return;
        }

        EmailSuppression::query()
            ->where('email_hash', self::hash($email))
            ->where('reason', $reason)
            ->delete();
    }
}
