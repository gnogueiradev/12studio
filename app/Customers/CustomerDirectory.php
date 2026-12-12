<?php

namespace App\Customers;

use App\Email\Locale\MailLocale;
use App\Models\CustomerLoginToken;
use App\Models\CustomerRegistration;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Quem e quem pelo email. Os emails comparam-se normalizados (minusculas, sem
 * espacos) e as linhas antigas casam por `lower(email)`: uma conta criada com
 * "Ana@x.pt" tem de ser a mesma de quem compra com "ana@x.pt".
 *
 * A equipa nunca e cliente: nao se liga a compras e nao entra por ligacao.
 */
class CustomerDirectory
{
    /**
     * Com mais de um resultado (duas contas que so diferem nas maiusculas) nao
     * se adivinha: devolve null e avisa, sem o email, que e dado pessoal.
     */
    public function findByEmail(string $email): ?User
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            return null;
        }

        $matches = $this->matches($normalized);

        if ($matches->count() > 1) {
            report(new RuntimeException('Mais de uma conta com o mesmo email (maiusculas diferentes).'));

            return null;
        }

        return $matches->first();
    }

    /**
     * O cliente que entra com este email (pelo link ou pelo Google): null se
     * ainda nao ha conta, false se este email nao entra: equipa, conta
     * desativada, ou duas contas que so diferem nas maiusculas (o findByEmail
     * nao adivinha, e criar uma terceira piorava).
     */
    public function loginOwner(string $email): User|false|null
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            return false;
        }

        $user = $this->findByEmail($normalized);

        if ($user === null) {
            return User::query()->whereRaw('lower(email) = ?', [$normalized])->exists() ? false : null;
        }

        return $user->isStaff() || $user->isDisabled() ? false : $user;
    }

    /**
     * Uma palavra-passe nova foi escolhida: os links de "Esqueci-me" e os
     * registos por confirmar deste email deixam de servir. Um deles, usado
     * depois, desfazia a palavra-passe de agora.
     */
    public function endPendingLinks(string $email): void
    {
        $email = PromoCode::normalizeEmail($email) ?? $email;

        CustomerLoginToken::query()->where('email', $email)->whereNull('used_at')->update(['used_at' => now()]);
        CustomerRegistration::query()->where('email', $email)->whereNull('used_at')->update(['used_at' => now()]);
    }

    /**
     * A primeira prova do email (o primeiro link usado, ou a primeira entrada
     * com o Google): o `email_verified_at` passa de vazio a preenchido e vem
     * com as encomendas antigas desse email que ainda nao tem conta. Corre na
     * transacao de quem chama, e quem chama dispara o `Registered` (o codigo
     * de boas-vindas) depois do commit quando recebe true.
     */
    public function proveEmail(User $user): bool
    {
        if ($user->email_verified_at !== null) {
            return false;
        }

        $user->forceFill(['email_verified_at' => now()])->save();

        $email = PromoCode::normalizeEmail((string) $user->email);

        // Nunca se tira uma encomenda ja ligada a outro cliente.
        if ($email !== null) {
            Order::query()
                ->whereNull('user_id')
                ->whereRaw('lower(email) = ?', [$email])
                ->update(['user_id' => $user->getKey()]);
        }

        return true;
    }

    /**
     * @return Collection<int, User>
     */
    private function matches(string $normalized): Collection
    {
        return User::query()->whereRaw('lower(email) = ?', [$normalized])->limit(2)->get();
    }

    /**
     * A lingua da montra em que a pessoa esta agora (so a que um pedido da
     * montra passa): a conta fica com a da ultima vez que comprou, entrou ou
     * se registou. Sem lingua (null) ou desconhecida, nada muda.
     */
    public function rememberLocale(User $user, ?string $locale): void
    {
        $locale = MailLocale::storable($locale);

        if ($locale !== null && $user->locale !== $locale) {
            $user->forceFill(['locale' => $locale])->save();
        }
    }

    /**
     * A conta a que uma compra pertence. Um cliente que ja existe volta como
     * esta: comprar sem entrar nunca lhe altera nada. Se nao existe, nasce
     * so com o email (e a parte dele como nome), sem email verificado e com uma password que
     * ninguem conhece.
     *
     * `$locale` (a do checkout) so entra numa conta que nasce agora ou que
     * ainda nao tem lingua: o email de quem compra sem entrar nao esta provado
     * e nunca muda a lingua que uma conta ja tem.
     *
     * @param  array<string, mixed>  $customer
     */
    public function forPurchase(string $email, array $customer, ?string $locale = null): ?User
    {
        $normalized = PromoCode::normalizeEmail($email);

        if ($normalized === null) {
            return null;
        }

        $matches = $this->matches($normalized);

        // Ambiguo: nao se adivinha e tambem nao se cria (o indice unico
        // rebentava o aviso do Stripe). A encomenda fica sem conta.
        if ($matches->count() > 1) {
            report(new RuntimeException('Mais de uma conta com o mesmo email (maiusculas diferentes).'));

            return null;
        }

        $existing = $matches->first();

        if ($existing !== null) {
            if ($existing->isStaff()) {
                return null;
            }

            // Uma conta sem lingua (a de antes desta fase) fica com a da
            // compra; uma que ja a tem nao muda, porque o email nao esta provado.
            if ($existing->locale === null && ($storable = MailLocale::storable($locale)) !== null) {
                // Condicional na BD: nunca sobrepoe uma lingua gravada entretanto.
                User::query()->whereKey($existing->getKey())->whereNull('locale')->update(['locale' => $storable]);
                $existing->locale = $storable;
                $existing->syncOriginal();
            }

            return $existing;
        }

        try {
            // Aninhada na transacao do aviso e por isso um savepoint: se o
            // create falhar, so ele recua e a encomenda segue.
            // So o email (revisao de seguranca de 2026-11-27): o email de uma
            // compra sem conta nao esta confirmado, e quem comprasse com o de
            // outra pessoa deixava o seu nome, telefone, NIF e morada na conta
            // dela, ja preenchidos no /finalizar dela. Ficam na encomenda; a
            // conta recebe-os numa compra com a sessao aberta. Ate la o nome
            // e a parte do email antes do @.
            return DB::transaction(fn (): User => User::query()->create([
                'name' => Str::before($normalized, '@'),
                'email' => $normalized,
                'password' => Hash::make(Str::password(32)),
                'locale' => MailLocale::storable($locale),
            ]));
        } catch (UniqueConstraintViolationException) {
            // Outro aviso criou a mesma conta entre a procura e o create:
            // passa a ser a que la esta.
            $created = $this->findByEmail($normalized);

            return $created === null || $created->isStaff() ? null : $created;
        }
    }

    /**
     * O que o cliente escreveu agora sobrepoe-se ao que estava: nome, telefone,
     * NIF e a morada por omissao (criada se ainda nao houver).
     *
     * @param  array<string, mixed>  $customer
     * @param  array<string, mixed>  $address
     */
    public function saveDetails(User $user, array $customer, array $address): void
    {
        DB::transaction(function () use ($user, $customer, $address): void {
            $user->update([
                'name' => $customer['name'],
                'phone' => $customer['phone'],
                'nif' => $customer['nif'] ?? null,
            ]);

            $this->saveAddress($user, $address);
        });
    }

    /**
     * @param  array<string, mixed>  $address
     */
    private function saveAddress(User $user, array $address): void
    {
        $user->addresses()->updateOrCreate(
            ['is_default' => true],
            [
                'name' => $address['name'],
                'line1' => $address['line1'],
                'line2' => $address['line2'] ?? null,
                'postal_code' => $address['postalCode'],
                'city' => $address['city'],
                'country' => $address['country'],
            ],
        );
    }
}
