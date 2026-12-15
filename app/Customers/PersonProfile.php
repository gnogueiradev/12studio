<?php

namespace App\Customers;

use App\Email\Locale\MailLocale;
use App\Marketing\ContactProfile;
use App\Marketing\Contacts;
use App\Marketing\Purchases;
use App\Models\ContactNote;
use App\Models\NewsletterSubscription;
use App\Models\Order;
use App\Models\OutboundEmail;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;

/**
 * A ficha de uma pessoa (com ou sem conta): a linha da lista (`People::find`,
 * para os numeros nunca divergirem dos da lista) e o que esta por tras dela.
 *
 * As encomendas sao todas, em qualquer estado: com ficha, as do `user_id` e
 * as do email, sem repetir; sem ficha, as do email. A inscricao, os emails e
 * as notas sao do email (`Contacts::find`); sem email nao ha nenhum.
 */
final readonly class PersonProfile
{
    /**
     * @param  User|null  $user  a ficha; null para quem comprou sem conta ou so se inscreveu
     * @param  Collection<int, Order>  $orders  a mais recente primeiro (as `ContactProfile::ORDER_COLUMNS`)
     * @param  Collection<int, OutboundEmail>  $emails  as ultimas `Contacts::PROFILE_EMAILS` da caixa de saida
     * @param  Collection<int, ContactNote>  $notes  com o autor, a mais recente primeiro
     * @param  bool  $canHaveNotes  so com email: as notas estao presas a ele
     * @param  User|null  $ordersAccount  sem ficha, a conta de outro email onde as encomendas deste foram feitas
     */
    public function __construct(
        public PersonRow $row,
        public ?User $user,
        public ?NewsletterSubscription $subscription,
        public Collection $orders,
        public Collection $emails,
        public Collection $notes,
        public bool $canHaveNotes,
        public ?User $ordersAccount = null,
    ) {}

    /**
     * A ficha de um cliente (quem chama ja recusou a equipa), pela linha da
     * lista desta conta (`People::findForUser`). Um cliente que a lista nao
     * tem (o email e o de alguem da equipa) da ModelNotFoundException: um 404.
     */
    public static function forUser(User $user): self
    {
        $row = app(People::class)->findForUser($user->id)
            ?? throw (new ModelNotFoundException)->setModel(User::class, [$user->id]);

        return self::build($row, $user);
    }

    /**
     * A ficha pelo email, ou null quando o email nao e de ninguem dos
     * Contactos (a equipa, ou um email que a loja nao conhece). Com ficha, e
     * a da conta mais antiga com esse email, como na lista.
     *
     * Um email que os Contactos conhecem e a lista nao (so aparece em
     * encomendas feitas numa conta com outro email) abre como quem comprou
     * sem conta, com os numeros das encomendas desse email e a conta onde
     * foram feitas (`ordersAccount`).
     */
    public static function forEmail(string $email): ?self
    {
        $email = PromoCode::normalizeEmail($email);

        // `#<id>` e a chave de um cliente sem email, nao um email.
        if ($email === null || ! str_contains($email, '@')) {
            return null;
        }

        $row = app(People::class)->find($email);

        if ($row === null) {
            return self::forOrderEmail($email);
        }

        $user = $row->userId === null ? null : User::query()->customers()->find($row->userId);

        return self::build($row, $user);
    }

    /**
     * A ficha de um email que so os Contactos conhecem, ou null. A linha
     * leva os numeros do contacto (as encomendas validas desse email), como
     * a ficha do contacto de antes.
     */
    private static function forOrderEmail(string $email): ?self
    {
        $contact = app(Contacts::class)->find($email);

        if ($contact === null) {
            return null;
        }

        $found = $contact->row;

        $row = new PersonRow(
            key: $found->email,
            userId: null,
            email: $found->email,
            name: $found->name,
            origin: 'bought',
            subscribed: $found->subscribed,
            inCustomerBase: $found->inCustomerBase,
            suppression: $found->suppression,
            customerType: null,
            tags: [],
            ordersCount: $found->ordersCount,
            totalCents: $found->totalCents,
            lastOrderAt: $found->lastOrderAt,
        );

        // A conta (de cliente) onde estas encomendas foram feitas: a mais
        // antiga, se houver mais do que uma.
        $accountId = Purchases::validOrders()
            ->whereRaw(Purchases::emailExpression().' = ?', [$found->email])
            ->whereIn('user_id', User::query()->customers()->select('id'))
            ->min('user_id');

        return self::build(
            $row,
            null,
            $contact,
            $accountId === null ? null : User::query()->customers()->find((int) $accountId),
        );
    }

    private static function build(PersonRow $row, ?User $user, ?ContactProfile $contact = null, ?User $ordersAccount = null): self
    {
        $contact ??= $row->email === null ? null : app(Contacts::class)->find($row->email);

        /** @var Collection<int, Order> $orders */
        $orders = collect($contact?->orders->all() ?? []);

        if ($user !== null) {
            $orders = $orders
                ->concat(Order::query()
                    ->where('user_id', $user->id)
                    ->whereKeyNot($orders->map(fn (Order $order): int => $order->id)->all())
                    ->select(ContactProfile::ORDER_COLUMNS)
                    ->get()
                    ->all())
                ->sort(fn (Order $a, Order $b): int => [$b->created_at, $b->id] <=> [$a->created_at, $a->id])
                ->values();
        }

        return new self(
            row: $row,
            user: $user,
            subscription: $contact?->subscription,
            orders: $orders,
            emails: collect($contact?->emails->all() ?? []),
            notes: collect($contact?->notes->all() ?? []),
            canHaveNotes: $row->email !== null,
            ordersAccount: $ordersAccount,
        );
    }

    /**
     * A lingua guardada: a da inscricao (e nela que esta o consentimento) e,
     * sem ela, a da conta; null para quem existia antes das linguas.
     */
    public function locale(): ?string
    {
        return MailLocale::storable($this->subscription?->locale)
            ?? MailLocale::storable($this->user?->locale);
    }

    /**
     * O canal mais frequente nas encomendas da ficha (todas, em qualquer
     * estado); num empate, o da mais recente. Null sem encomendas.
     */
    public function usualChannel(): ?string
    {
        $counts = $this->orders->countBy(fn (Order $order): string => $order->sales_channel);

        if ($counts->isEmpty()) {
            return null;
        }

        // `countBy` guarda a ordem da primeira vez (a mais recente primeiro)
        // e o `arsort` do PHP 8 e estavel: num empate fica a mais recente.
        return (string) $counts->sortDesc()->keys()->first();
    }
}
