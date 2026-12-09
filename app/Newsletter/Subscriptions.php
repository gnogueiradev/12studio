<?php

namespace App\Newsletter;

use App\Email\Locale\MailLocale;
use App\Email\Locale\SignedMailUrl;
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
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * As inscricoes na newsletter, com dupla confirmacao.
 *
 * Um email que a pessoa acabou de provar (entrou com um link ou com o Google)
 * inscreve-se logo. Um que so foi escrito num formulario fica `pending` e
 * recebe um link: so o botao dessa pagina confirma. Do segredo so se guarda o
 * sha256. Sair apaga-o, para um link de confirmacao antigo nao voltar a
 * inscrever quem saiu.
 *
 * Uma inscricao nova (ou que volta de `pending` ou `unsubscribed`) grava o
 * consentimento v2 e os temas pedidos (por omissao, todos). Uma ja
 * confirmada fica como esta: os temas mudam-se no `updateTopics`.
 *
 * Os dois caminhos que confirmam (`saveVerified` e `confirm`) levantam um
 * apagamento antigo (a supressao `erasure`): a pessoa voltou a dar o email.
 * Uma queixa, um bounce ou uma supressao manual ficam.
 */
class Subscriptions
{
    private const TOKEN_LENGTH = 64;

    private const VALID_DAYS = 7;

    /** Um pedido por confirmar nao volta a enviar o email antes disto. */
    public const RESEND_COOLDOWN_MINUTES = 10;

    public function __construct(private readonly Suppressions $suppressions) {}

    /**
     * O email ja esta provado: fica `confirmed`, mesmo que tivesse saido,
     * porque e uma acao explicita. Quem ja estava confirmado mantem a data e
     * a fonte de origem (e os temas).
     *
     * `$locale` e a lingua do pedido da montra (so os controladores da montra
     * a passam: a linha de comandos e os jobs nao a tem e nao gravam nenhuma).
     * Quem volta noutra lingua fica com a nova.
     *
     * @param  array<array-key, mixed>|null  $topics  null: todos
     */
    public function subscribeVerified(string $email, string $source, ?User $user = null, ?array $topics = null, ?string $locale = null): NewsletterSubscription
    {
        return $this->despiteARace(fn (): NewsletterSubscription => $this->saveVerified($email, $source, $user, $topics, MailLocale::storable($locale)));
    }

    /**
     * @param  array<array-key, mixed>|null  $topics
     */
    private function saveVerified(string $email, string $source, ?User $user, ?array $topics, ?string $locale): NewsletterSubscription
    {
        $subscription = $this->find($email) ?? new NewsletterSubscription(['email' => $this->normalize($email)]);

        if ($subscription->status !== NewsletterSubscription::STATUS_CONFIRMED) {
            $subscription->fill([
                'status' => NewsletterSubscription::STATUS_CONFIRMED,
                'source' => $source,
                'consent_version' => NewsletterSubscription::CONSENT_VERSION,
                'topics' => $this->topicsOrAll($topics),
                'confirmation_token_hash' => null,
                'confirmed_at' => now(),
                'unsubscribed_at' => null,
            ]);
        }

        if ($user !== null && $subscription->user_id === null) {
            $subscription->user_id = $user->getKey();
        }

        if ($locale !== null) {
            $subscription->locale = $locale;
        }

        $subscription->save();

        $this->suppressions->lift($subscription->email, EmailSuppression::REASON_ERASURE);

        return $subscription;
    }

    /**
     * O email nao esta provado: fica `pending`, com um segredo novo, e sai o
     * email de confirmacao. Quem ja esta confirmado nao recebe nada (e
     * mantem os temas), nem quem esta por confirmar e recebeu o email ha menos
     * de `RESEND_COOLDOWN_MINUTES` (esses so mudam os temas, se vierem).
     *
     * `$locale`: como em `subscribeVerified`.
     *
     * @param  array<array-key, mixed>|null  $topics  null: todos
     */
    public function request(string $email, string $source, ?User $user = null, ?array $topics = null, ?string $locale = null): void
    {
        $locale = MailLocale::storable($locale);
        $pending = $this->despiteARace(fn (): ?array => $this->savePending($email, $source, $user, $topics, $locale));

        if ($pending === null) {
            return;
        }

        [$subscription, $token] = $pending;

        // Do APP_URL e nao do pedido: com um Host forjado, o link do email
        // levava o segredo a outro dominio. A fonte `waitlist` recebe o
        // convite proprio (NewsletterInviteMail), com o mesmo link.
        //
        // Na lingua da inscricao (a do pedido, quando o houve, senao a da conta, a mesma do email), e
        // nunca na que estiver em vigor: confirmar grava a lingua da pagina,
        // e um link sem prefixo para quem se inscreveu em ingles gravava o
        // portugues. Uma lingua que a loja desligou fica sem prefixo.
        // De proposito, mesmo com o interruptor dos emails noutras linguas
        // desligado: o link segue a lingua da inscricao, nao a do email.
        $url = rtrim((string) config('app.url'), '/')
            .LocalizedUrl::path('/newsletter/confirmar/'.$token, MailLocale::pick(MailLocale::forSubscription($subscription)));

        // O email sai na lingua da inscricao (a do pedido, quando o houve, ou
        // a que ja la estava, ou a da conta), se o interruptor estiver ligado.
        Mail::to($subscription->email)->locale(MailLocale::effective(MailLocale::forSubscription($subscription)))->queue(
            $source === NewsletterSubscription::SOURCE_WAITLIST
                ? new NewsletterInviteMail($url)
                : new NewsletterConfirmationMail($url)
        );
    }

    /**
     * Null quando ja esta confirmada, ou por confirmar com o email ainda
     * dentro do prazo de espera: nao sai nada.
     *
     * @param  array<array-key, mixed>|null  $topics
     * @return array{0: NewsletterSubscription, 1: string}|null a inscricao e o segredo em claro
     */
    private function savePending(string $email, string $source, ?User $user, ?array $topics, ?string $locale): ?array
    {
        $subscription = $this->find($email) ?? new NewsletterSubscription(['email' => $this->normalize($email)]);

        if ($subscription->status === NewsletterSubscription::STATUS_CONFIRMED) {
            // Nao sai nada, mas a lingua da ultima vez que a pessoa pediu fica.
            $this->rememberLocale($subscription, $locale);

            return null;
        }

        // Ja saiu um email ha pouco: nao muda nada nem manda outro. Sem isto,
        // o formulario publico servia para bombardear a caixa de alguem (e
        // invalidava o link que a pessoa acabou de receber).
        if ($subscription->status === NewsletterSubscription::STATUS_PENDING
            && $subscription->confirmation_sent_at !== null
            && $subscription->confirmation_sent_at->isAfter(now()->subMinutes(self::RESEND_COOLDOWN_MINUTES))) {
            // Temas escolhidos agora (o centro de preferencias): ficam no
            // pedido, sem mexer no segredo, para o link que ja saiu os
            // confirmar. Sem temas (o rodape), nada muda.
            if ($topics !== null) {
                $subscription->forceFill(['topics' => $this->topicsOrAll($topics)])->save();
            }

            $this->rememberLocale($subscription, $locale);

            return null;
        }

        $token = Str::random(self::TOKEN_LENGTH);

        $subscription->fill([
            'status' => NewsletterSubscription::STATUS_PENDING,
            'source' => $source,
            'consent_version' => NewsletterSubscription::CONSENT_VERSION,
            'topics' => $this->topicsOrAll($topics),
            'locale' => $locale ?? $subscription->locale,
            'confirmation_token_hash' => hash('sha256', $token),
            'confirmation_sent_at' => now(),
            'confirmed_at' => null,
            // Fica: o formulario e publico, e um pedido de terceiros nao
            // apaga a prova (e a data) de quem saiu. So a confirmacao (ou uma
            // inscricao ja verificada, saveVerified) a limpa.
        ]);

        if ($user !== null && $subscription->user_id === null) {
            $subscription->user_id = $user->getKey();
        }

        $subscription->save();

        return [$subscription, $token];
    }

    /** Guarda a lingua do pedido numa inscricao que ja existe (se mudou). */
    private function rememberLocale(NewsletterSubscription $subscription, ?string $locale): void
    {
        if ($locale !== null && $subscription->exists && $subscription->locale !== $locale) {
            $subscription->forceFill(['locale' => $locale])->save();
        }
    }

    /**
     * Os temas pedidos, ou todos: sem lista (null), com uma vazia ou so com
     * temas que nao existem, nunca nasce uma inscricao que nao aceita nada.
     *
     * @param  array<array-key, mixed>|null  $topics
     * @return list<string>
     */
    private function topicsOrAll(?array $topics): array
    {
        $topics = NewsletterTopics::normalize($topics ?? []);

        return $topics === [] ? NewsletterTopics::ALL : $topics;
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
     * `$locale`: a lingua da pagina onde se confirmou (a da montra).
     */
    public function confirm(string $token, ?string $locale = null): ?NewsletterSubscription
    {
        $locale = MailLocale::storable($locale);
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
                // Sem lingua do pedido, fica a que o pedido de inscricao deixou.
                ...($locale === null ? [] : ['locale' => $locale]),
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

    /**
     * Os temas que a pessoa escolheu agora (o centro de preferencias). Sem
     * nenhum, sai. Com algum, grava-os com o consentimento v2: o texto que
     * os mostra e o desta versao.
     *
     * So age numa inscricao `confirmed`: o link do centro de preferencias
     * nao expira nem tem CSRF, e por isso nunca cria nem faz renascer um
     * consentimento. Quem esta `pending` ou saiu volta pela dupla confirmacao
     * (`request`), que o controlador pede; aqui nao se mexe em nada.
     *
     * Numa confirmada, os temas mudam nos dois sentidos: tirar e tambem
     * juntar temas que ainda nao tinha (quem tem o link, mesmo um email
     * reencaminhado, pode alargar os temas de uma inscricao que ja existe).
     *
     * @param  array<array-key, mixed>  $topics
     */
    public function updateTopics(NewsletterSubscription $subscription, array $topics): void
    {
        if ($subscription->status !== NewsletterSubscription::STATUS_CONFIRMED) {
            return;
        }

        $topics = NewsletterTopics::normalize($topics);

        if ($topics === []) {
            $this->unsubscribe($subscription);

            return;
        }

        $subscription->forceFill([
            'topics' => $topics,
            'consent_version' => NewsletterSubscription::CONSENT_VERSION,
        ])->save();
    }

    /**
     * Sair de tudo: da newsletter e das ofertas da conta de cliente com esse
     * email (nunca a equipa). A primeira data de recusa mantem-se.
     */
    public function unsubscribeEverything(NewsletterSubscription $subscription): void
    {
        $this->unsubscribe($subscription);

        User::query()
            ->customers()
            ->whereRaw('lower(trim(email)) = ?', [$subscription->email])
            ->whereNull('marketing_opt_out_at')
            ->update(['marketing_opt_out_at' => now()]);
    }

    public function isSubscribed(string $email): bool
    {
        return $this->find($email)?->status === NewsletterSubscription::STATUS_CONFIRMED;
    }

    /**
     * O link de sair de um clique, para o rodape e o `List-Unsubscribe`. Sem
     * prazo, assinado sobre o caminho, como o das ofertas
     * (RepeatOffers::unsubscribeUrl). O host vem do APP_URL.
     *
     * `$locale`: a lingua do email. Sem ela, na de omissao ou numa que a loja
     * desligou, a rota sem idioma; noutra, a `i18n.*` (`/en/newsletter/sair/...`),
     * assinada com o prefixo, que o `signed:relative` valida
     * (`SignedMailUrl`). O `List-Unsubscribe` leva-o sempre sem prefixo.
     */
    public function unsubscribeUrl(NewsletterSubscription $subscription, ?string $locale = null): string
    {
        return $this->signedUrl('store.newsletter.unsubscribe', $subscription, $locale);
    }

    /**
     * O link do centro de preferencias, para o rodape dos emails de
     * marketing. Como o de sair: sem prazo, assinado sobre o caminho, com o
     * host do APP_URL e, com `$locale`, na rota dessa lingua.
     */
    public function preferencesUrl(NewsletterSubscription $subscription, ?string $locale = null): string
    {
        return $this->signedUrl('store.newsletter.preferences', $subscription, $locale);
    }

    private function signedUrl(string $route, NewsletterSubscription $subscription, ?string $locale): string
    {
        return SignedMailUrl::make($route, ['subscription' => $subscription->id], $locale);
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
