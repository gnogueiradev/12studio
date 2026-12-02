<?php

namespace App\Jobs;

use App\Email\EmailFamily;
use App\Email\Locale\MailLocale;
use App\Email\Suppressions;
use App\Mail\WelcomePromoCodeMail;
use App\Mcp\McpFormat;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Gera o codigo de boas-vindas e manda o email.
 *
 * Um por email, para sempre, mesmo com a conta apagada e recriada: quem garante
 * e o indice unico parcial da tabela. O `notified_at` e o que deixa repetir o
 * job depois de um email falhado sem gerar outro codigo nem mandar dois.
 */
class IssueWelcomePromoCode implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 5;

    public function __construct(
        public int $userId,
        public string $email,
    ) {}

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600];
    }

    public function handle(): void
    {
        $email = (string) PromoCode::normalizeEmail($this->email);

        // Dois aliases da mesma caixa ao mesmo tempo (mais de um worker)
        // liam ambos "ainda nao tem": um de cada vez por caixa.
        $lock = Cache::lock('welcome-inbox:'.PromoCode::inboxOf($email), 30);
        $lock->block(15);

        try {
            if ($this->sameInboxHasOne($email)) {
                $this->log('info', 'Boas-vindas: esta caixa de correio ja recebeu o codigo com outro alias.', null);

                return;
            }

            $promoCode = $this->promoCodeFor($email);
        } finally {
            $lock->release();
        }

        if ($promoCode->notified_at !== null) {
            $this->log('info', 'Boas-vindas: este email ja recebeu o codigo.', $promoCode->getKey());

            return;
        }

        try {
            $sent = Mail::to($email)->locale($this->mailLocale($email))->send(new WelcomePromoCodeMail($promoCode));
        } catch (Throwable $exception) {
            // As recusas de SMTP trazem o destinatario, e o que falha num job
            // acaba no log. Sem `previous` de proposito: levava o email com ela.
            throw new RuntimeException('O email de boas-vindas falhou: '.$this->withoutEmails($exception->getMessage()));
        }

        // Sem SentMessage e com o endereco suprimido, foi o GuardDirectMail
        // que o cancelou: nao saiu, e nao fica dado como enviado.
        if ($sent === null && app(Suppressions::class)->blocks($email, EmailFamily::REQUEST)) {
            $this->log('info', 'Boas-vindas: email cancelado (supressao).', $promoCode->getKey());

            return;
        }

        $promoCode->forceFill(['notified_at' => now()])->save();

        $this->log('info', 'Boas-vindas: codigo enviado.', $promoCode->getKey());
    }

    /**
     * A lingua da conta que se registou (o job corre sem pedido), senao a que
     * o email tem guardada; o `MailLocale` decide se sai nela.
     */
    private function mailLocale(string $email): string
    {
        $user = User::query()->find($this->userId);

        return MailLocale::effective(($user === null ? null : MailLocale::forUser($user)) ?? MailLocale::forEmail($email));
    }

    public function failed(?Throwable $exception): void
    {
        $this->log('error', 'Boas-vindas: o codigo nao chegou a sair.', null, [
            'error' => $exception === null ? null : Str::limit($this->withoutEmails($exception->getMessage()), 200),
        ]);
    }

    private function withoutEmails(string $text): string
    {
        return (string) preg_replace('/[^\s<>"\']+@[^\s<>"\']+/', '***', $text);
    }

    private function promoCodeFor(string $email): PromoCode
    {
        $existing = $this->existing($email);

        if ($existing !== null) {
            return $existing;
        }

        try {
            return PromoCode::query()->create([
                'code' => $this->newCode(),
                'type' => PromoCode::TYPE_FIXED,
                'value' => (int) config('shop.welcome_code.value_cents'),
                'min_subtotal_cents' => (int) config('shop.welcome_code.min_subtotal_cents'),
                'expires_at' => now()->addDays((int) config('shop.welcome_code.valid_days')),
                'max_uses' => 1,
                'single_use_per_email' => true,
                'channel' => PromoCode::CHANNEL_WELCOME,
                'email' => $email,
                'is_active' => true,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            // Outro job chegou primeiro. Se nao foi isso, deixa repetir.
            return $this->existing($email) ?? throw $exception;
        }
    }

    /**
     * Outro email da mesma caixa ("ana+1@", "a.n.a@gmail.com") ja tem o seu
     * codigo de boas-vindas. Os do proprio email seguem o caminho de sempre
     * (o reenvio depois de uma falha).
     */
    private function sameInboxHasOne(string $email): bool
    {
        $inbox = PromoCode::inboxOf($email);
        $domain = Str::after((string) $inbox, '@');
        $domains = $domain === 'gmail.com' ? ['gmail.com', 'googlemail.com'] : [$domain];

        return PromoCode::query()
            ->where('channel', PromoCode::CHANNEL_WELCOME)
            ->where('email', '!=', $email)
            ->where(function (Builder $query) use ($domains): void {
                foreach ($domains as $domain) {
                    $query->orWhere('email', 'like', '%@'.$domain);
                }
            })
            ->pluck('email')
            ->contains(fn (?string $other): bool => PromoCode::inboxOf($other) === $inbox);
    }

    private function existing(string $email): ?PromoCode
    {
        return PromoCode::query()
            ->where('channel', PromoCode::CHANNEL_WELCOME)
            ->where('email', $email)
            ->first();
    }

    private function newCode(): string
    {
        return 'BEMVINDO-'.Str::upper(Str::random(8));
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function log(string $level, string $message, ?int $promoCodeId, array $extra = []): void
    {
        Log::channel('queue')->log($level, $message, [
            'user_id' => $this->userId,
            'email' => McpFormat::mask($this->email),
            'promo_code_id' => $promoCodeId,
            'job_id' => $this->job?->getJobId(),
            'attempt' => $this->job?->attempts(),
            ...$extra,
        ]);
    }
}
