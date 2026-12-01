<?php

namespace App\Newsletter;

use App\Email\Suppressions;
use App\Mail\NewsletterConfirmationMail;
use App\Mail\NewsletterInviteMail;
use App\Models\EmailSuppression;
use App\Models\NewsletterSubscription;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\LocalizedUrl;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * As inscricoes na newsletter mensal, com dupla confirmacao.
 *
 * Um email que a pessoa acabou de provar (entrou com um link ou com o Google)
 * inscreve-se logo. Um que so foi escrito num formulario fica `pending` e
 * recebe um link: so o botao dessa pagina confirma. Do segredo so se guarda o
 * sha256. Sair apaga-o, para um link de confirmacao antigo nao voltar a
 * inscrever quem saiu.
 *
 * Os dois caminhos que confirmam (`saveVerified` e `confirm`) levantam um
 * apagamento antigo (a supressao `erasure`): a pessoa voltou a dar o email.
 * Uma queixa, um bounce ou uma supressao manual ficam.
 */
class Subscriptions
{
    private const TOKEN_LENGTH = 64;

    private const VALID_DAYS = 7;

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * O email ja esta provado: fica `confirmed`, mesmo que tivesse saido,
     * porque e uma acao explicita. Quem ja estava confirmado mantem a data e
     * a fonte de origem.
     */
    public function subscribeVerified(string $email, string $source, ?User $user = null): NewsletterSubscription
    {
        return $this->despiteARace(fn (): NewsletterSubscription => $this->saveVerified($email, $source, $user));
    }

    private function saveVerified(string $email, string $source, ?User $user): NewsletterSubscription
    {
        $subscription = $this->find($email) ?? new NewsletterSubscription(['email' => $this->normalize($email)]);

        if ($subscription->status !== NewsletterSubscription::STATUS_CONFIRMED) {
            $subscription->fill([
                'status' => NewsletterSubscription::STATUS_CONFIRMED,
                'source' => $source,
                'consent_version' => NewsletterSubscription::CONSENT_VERSION,
                'confirmation_token_hash' => null,
                'confirmed_at' => now(),
                'unsubscribed_at' => null,
            ]);
        }

        if ($user !== null && $subscription->user_id === null) {
            $subscription->user_id = $user->getKey();
        }

        $subscription->save();

        $this->suppressions->lift($subscription->email, EmailSuppression::REASON_ERASURE);

        return $subscription;
    }

    /**
     * O email nao esta provado: fica `pending`, com um segredo novo, e sai o
     * email de confirmacao. Quem ja esta confirmado nao recebe nada.
     */
    public function request(string $email, string $source, ?User $user = null): void
    {
        $pending = $this->despiteARace(fn (): ?array => $this->savePending($email, $source, $user));

        if ($pending === null) {
            return;
        }

        [$subscription, $token] = $pending;

        // Do APP_URL e nao do pedido: com um Host forjado, o link do email
        // levava o segredo a outro dominio. A fonte `waitlist` recebe o
        // convite proprio (NewsletterInviteMail), com o mesmo link.
        $url = rtrim((string) config('app.url'), '/').LocalizedUrl::path('/newsletter/confirmar/'.$token);

        Mail::to($subscription->email)->queue(
            $source === NewsletterSubscription::SOURCE_WAITLIST
                ? new NewsletterInviteMail($url)
                : new NewsletterConfirmationMail($url)
        );
    }

    /**
     * Null quando ja esta confirmada: nao sai nada.
     *
     * @return array{0: NewsletterSubscription, 1: string}|null a inscricao e o segredo em claro
     */
    private function savePending(string $email, string $source, ?User $user): ?array
    {
        $subscription = $this->find($email) ?? new NewsletterSubscription(['email' => $this->normalize($email)]);

        if ($subscription->status === NewsletterSubscription::STATUS_CONFIRMED) {
            return null;
        }

        $token = Str::random(self::TOKEN_LENGTH);

        $subscription->fill([
            'status' => NewsletterSubscription::STATUS_PENDING,
            'source' => $source,
            'consent_version' => NewsletterSubscription::CONSENT_VERSION,
            'confirmation_token_hash' => hash('sha256', $token),
            'confirmation_sent_at' => now(),
            'confirmed_at' => null,
            'unsubscribed_at' => null,
        ]);

        if ($user !== null && $subscription->user_id === null) {
            $subscription->user_id = $user->getKey();
        }

        $subscription->save();

        return [$subscription, $token];
    }

    /**
     * Dois primeiros pedidos com o mesmo email ao mesmo tempo: os dois nao
     * encontram a linha, e o segundo a inserir bate no unico. Corre outra
     * vez, e ai encontra a do outro. Sem isto, a QueryException (com o email
     * nos bindings do SQL) ia pelo report() ao Discord.
     *
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function despiteARace(callable $write): mixed
    {
        try {
            return $write();
        } catch (UniqueConstraintViolationException) {
            return $write();
        }
    }

    /** A inscricao de um link que ainda serve, sem a gastar. */
    public function pendingFor(string $token): ?NewsletterSubscription
    {
        return NewsletterSubscription::query()
            ->where('confirmation_token_hash', hash('sha256', $token))
            ->where('status', NewsletterSubscription::STATUS_PENDING)
            ->where('confirmation_sent_at', '>', now()->subDays(self::VALID_DAYS))
            ->first();
    }

    /**
     * Confirma. Atomico: de dois pedidos com o mesmo link, so um muda a linha.
     * Null se o link ja foi usado, expirou, ou a pessoa saiu entretanto.
     */
    public function confirm(string $token): ?NewsletterSubscription
    {
        $subscription = $this->pendingFor($token);

        if ($subscription === null) {
            return null;
        }

        $claimed = NewsletterSubscription::query()
            ->whereKey($subscription->getKey())
            ->where('confirmation_token_hash', hash('sha256', $token))
            ->where('status', NewsletterSubscription::STATUS_PENDING)
            ->update([
                'status' => NewsletterSubscription::STATUS_CONFIRMED,
                'confirmed_at' => now(),
                'confirmation_token_hash' => null,
                'unsubscribed_at' => null,
            ]);

        if ($claimed !== 1) {
            return null;
        }

        $this->suppressions->lift($subscription->email, EmailSuppression::REASON_ERASURE);

        return $subscription->refresh();
    }

    /** Sair: apaga o segredo, para um link de confirmacao antigo nao voltar a inscrever. */
    public function unsubscribe(NewsletterSubscription $subscription): void
    {
        if ($subscription->status === NewsletterSubscription::STATUS_UNSUBSCRIBED) {
            return;
        }

        $subscription->forceFill([
            'status' => NewsletterSubscription::STATUS_UNSUBSCRIBED,
            'unsubscribed_at' => now(),
            'confirmation_token_hash' => null,
        ])->save();
    }

    public function isSubscribed(string $email): bool
    {
        return $this->find($email)?->status === NewsletterSubscription::STATUS_CONFIRMED;
    }

    /**
     * O link de sair de um clique, para o rodape e o `List-Unsubscribe`. Sem
     * prazo, assinado sobre o caminho e sempre na rota sem idioma, como o das
     * ofertas (RepeatOffers::unsubscribeUrl). O host vem do APP_URL.
     */
    public function unsubscribeUrl(NewsletterSubscription $subscription): string
    {
        return rtrim((string) config('app.url'), '/')
            .URL::signedRoute('store.newsletter.unsubscribe', ['subscription' => $subscription->id], absolute: false);
    }

    private function find(string $email): ?NewsletterSubscription
    {
        return NewsletterSubscription::query()->where('email', $this->normalize($email))->first();
    }

    private function normalize(string $email): string
    {
        return PromoCode::normalizeEmail($email)
            ?? throw new InvalidArgumentException('Email vazio.');
    }
}
