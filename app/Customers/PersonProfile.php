<?php

namespace App\Customers;

use App\Email\Locale\MailLocale;
use App\Marketing\ContactProfile;
use App\Marketing\Contacts;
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
     */
    public function __construct(
        public PersonRow $row,
        public ?User $user,
        public ?NewsletterSubscription $subscription,
        public Collection $orders,
        public Collection $emails,
        public Collection $notes,
        public bool $canHaveNotes,
    ) {}

    /**
     * A ficha de um cliente (quem chama ja recusou a equipa). A chave e o
     * email normalizado ou, sem email, `#<id>`. Um cliente que a lista nao
     * tem (o email e o de alguem da equipa) da ModelNotFoundException: um 404.
     */
    public static function forUser(User $user): self
    {
        $key = PromoCode::normalizeEmail($user->email) ?? '#'.$user->id;

        $row = app(People::class)->find($key)
            ?? throw (new ModelNotFoundException)->setModel(User::class, [$user->id]);

        return self::build($row, $user);
    }

    /**
     * A ficha pelo email, ou null quando o email nao e de ninguem da lista
     * (a equipa, ou um email que a loja nao conhece). Com ficha, e a da conta
     * mais antiga com esse email, como na lista.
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
            return null;
        }

        $user = $row->userId === null ? null : User::query()->customers()->find($row->userId);

        return self::build($row, $user);
    }

    private static function build(PersonRow $row, ?User $user): self
    {
        $contact = $row->email === null ? null : app(Contacts::class)->find($row->email);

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
