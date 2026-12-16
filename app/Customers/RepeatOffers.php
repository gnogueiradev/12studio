<?php

namespace App\Customers;

use App\Email\Locale\SignedMailUrl;
use App\Models\Order;
use App\Models\PromoCode;
use App\Models\RepeatOffer;
use App\Models\User;
use App\Services\StoreSettings;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * As ofertas para voltar a comprar: uns dias depois do envio, um codigo
 * pessoal de desconto, e um lembrete antes de ele expirar.
 *
 * A base legal e a do cliente (Lei 41/2004, art. 13.º-A): so se manda a quem
 * comprou no checkout da loja e marcou a caixa de novidades, ofertas e
 * lembretes do passo 1 (ou, numa compra de antes dela, nao marcou a antiga
 * caixa "nao quero ofertas" do passo 3): `checkouts.marketing_opt_out` a
 * `false`, como na CustomerBase. Uma encomenda sem esse checkout — feita no
 * backoffice, paga por link, de uma conversa, ou da loja de antes — nunca da
 * oferta. Quem recusou (na conta, pelo link do email, ou no antigo passo 3)
 * nunca recebe, e cada email leva a recusa de um clique.
 *
 * Os emails saem pelo motor das automacoes (App\Automations\RepeatOfferAutomation):
 * aqui ficam as consultas, o codigo e as regras.
 */
class RepeatOffers
{
    /** Os dias, depois da data de envio, em que a oferta ainda sai. */
    private const WINDOW_DAYS = 30;

    public function __construct(
        private StoreSettings $settings,
    ) {}

    /**
     * As encomendas que ja podem receber a oferta. A janela de 30 dias e para
     * nao mandar, ao ligar a funcionalidade, ofertas de compras antigas.
     *
     * @return Collection<int, Order>
     */
    public function due(?CarbonInterface $now = null): Collection
    {
        $now ??= now();
        $days = $this->settings->offers()['days_after_shipping'];

        return Order::query()
            ->where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->whereBetween('shipped_at', [$now->copy()->subDays($days + self::WINDOW_DAYS), $now->copy()->subDays($days)])
            ->whereNotNull('email')
            // So o checkout da loja com `marketing_opt_out` a `false`: hoje,
            // a caixa do passo 1 marcada; num checkout antigo, a caixa "nao
            // quero ofertas" do passo 3 por marcar. Um `null` nao conta
            // (CustomerBase).
            ->whereExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))
                ->from('checkouts')
                ->whereColumn('checkouts.order_id', 'orders.id')
                ->where('checkouts.marketing_opt_out', false))
            ->whereNotExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))
                ->from('repeat_offers')
                ->whereColumn('repeat_offers.order_id', 'orders.id'))
            ->whereHas('user', fn (Builder $query) => $this->acceptsOffers($query))
            ->whereNotExists(fn (QueryBuilder $query) => $this->laterPaidOrder($query))
            // Um codigo destes por usar e ainda valido chega.
            ->whereNotExists(fn (QueryBuilder $query) => $query->select(DB::raw(1))
                ->from('promo_codes')
                ->where('promo_codes.channel', PromoCode::CHANNEL_REPEAT)
                ->whereRaw('promo_codes.email = lower(trim(orders.email))')
                ->where('promo_codes.expires_at', '>', $now)
                ->whereNotExists(fn (QueryBuilder $redeemed) => $redeemed->select(DB::raw(1))
                    ->from('promo_code_redemptions')
                    ->whereColumn('promo_code_redemptions.promo_code_id', 'promo_codes.id')))
            ->orderBy('id')
            ->get();
    }

    /**
     * Cria o codigo e a oferta de uma encomenda, com as definicoes de agora.
     * Corre dentro da transacao do agendamento (RepeatOfferAutomation): o
     * indice unico de `repeat_offers.order_id` impede uma segunda oferta para
     * a mesma encomenda, mesmo com duas corridas ao mesmo tempo.
     */
    public function createOffer(Order $order): RepeatOffer
    {
        $settings = $this->settings->offers();
        $email = (string) PromoCode::normalizeEmail($order->email);

        $promoCode = PromoCode::query()->create([
            'code' => 'VOLTA-'.Str::upper(Str::random(8)),
            'type' => PromoCode::TYPE_PERCENT,
            'value' => $settings['percent'],
            'min_subtotal_cents' => 0,
            'expires_at' => now()->addDays($settings['valid_days']),
            'max_uses' => 1,
            'single_use_per_email' => true,
            'channel' => PromoCode::CHANNEL_REPEAT,
            'email' => $email,
            'is_active' => true,
        ]);

        return RepeatOffer::query()->create([
            'order_id' => $order->id,
            'promo_code_id' => $promoCode->id,
            'email' => $email,
            'sent_at' => now(),
        ]);
    }

    /**
     * As ofertas a lembrar: o codigo, ainda ativo e por usar, expira nos
     * proximos dias, e tudo o que deu direito a oferta ainda se mantem — a
     * encomenda paga e nao cancelada nem reembolsada, um cliente (nunca a
     * equipa) que nao recusou, e sem outra compra paga depois dela.
     *
     * @return Collection<int, RepeatOffer>
     */
    public function remindersDue(?CarbonInterface $now = null): Collection
    {
        $now ??= now();
        $days = $this->settings->offers()['reminder_days'];

        return RepeatOffer::query()
            ->whereNull('reminded_at')
            ->whereHas('promoCode', fn (Builder $query) => $query
                ->where('is_active', true)
                ->whereBetween('expires_at', [$now, $now->copy()->addDays($days)])
                ->whereDoesntHave('redemptions'))
            ->whereHas('order', fn (Builder $query) => $query
                ->where('payment_status', 'paid')
                ->whereNotIn('status', ['cancelled', 'refunded'])
                ->whereNotExists(fn (QueryBuilder $later) => $this->laterPaidOrder($later)))
            ->whereHas('order.user', fn (Builder $query) => $this->acceptsOffers($query))
            ->orderBy('id')
            ->get();
    }

    /**
     * Marca o lembrete da oferta de uma encomenda, so se ainda nao havia.
     * Devolve false se outra corrida (ou o caminho de antes do motor) ja o
     * marcou: quem agenda desiste, e o lembrete nao sai duas vezes.
     */
    public function markReminded(int $orderId): bool
    {
        return RepeatOffer::query()
            ->where('order_id', $orderId)
            ->whereNull('reminded_at')
            ->update(['reminded_at' => now()]) === 1;
    }

    /**
     * Na hora de sair, a oferta (ou o lembrete) ainda faz sentido? A
     * encomenda paga e nao cancelada nem reembolsada, sem outra compra paga
     * do mesmo email depois dela, de um cliente (nunca a equipa) que nao
     * recusou, e o codigo ainda ativo e por expirar (uma oferta presa na
     * fila ate depois do fim do codigo ja nao sai). No lembrete, o codigo
     * tambem por usar.
     */
    public function stillApplies(int $orderId, bool $reminder = false): bool
    {
        $orderApplies = Order::query()
            ->whereKey($orderId)
            ->where('payment_status', 'paid')
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->whereNotExists(fn (QueryBuilder $later) => $this->laterPaidOrder($later))
            ->whereHas('user', fn (Builder $query) => $this->acceptsOffers($query))
            ->exists();

        if (! $orderApplies) {
            return false;
        }

        return RepeatOffer::query()
            ->where('order_id', $orderId)
            ->whereHas('promoCode', function (Builder $query) use ($reminder): void {
                $query->where('is_active', true)->where('expires_at', '>', now());

                if ($reminder) {
                    $query->whereDoesntHave('redemptions');
                }
            })
            ->exists();
    }

    /**
     * O link de recusa de um clique, para o rodape e o `List-Unsubscribe`.
     *
     * Sem prazo: a lei quer que cada email deixe recusar, por mais antigo que
     * seja. Assinado sobre o caminho e nao sobre o endereco inteiro: um
     * APP_URL com outro host (www, o proxy) nao parte a assinatura. O host vem
     * do APP_URL e nunca do pedido.
     *
     * `$locale`: a lingua do email. Sem ela, na de omissao ou numa que a loja
     * desligou, a rota sem idioma; noutra, a `i18n.*` (`/en/ofertas/sair/...`),
     * assinada com o prefixo (`SignedMailUrl`). O `List-Unsubscribe` leva-o
     * sempre sem prefixo.
     */
    public function unsubscribeUrl(User $user, ?string $locale = null): string
    {
        return SignedMailUrl::make('store.offers.unsubscribe', ['user' => $user->id], $locale);
    }

    /**
     * Uma compra paga do mesmo email depois desta encomenda (`orders`): ja
     * voltou a comprar, e a oferta ou o lembrete chegavam tarde. A consulta e
     * a de um `whereNotExists`.
     */
    private function laterPaidOrder(QueryBuilder $query): QueryBuilder
    {
        return $query->select(DB::raw(1))
            ->from('orders as later')
            ->whereRaw('lower(trim(later.email)) = lower(trim(orders.email))')
            ->where('later.payment_status', 'paid')
            ->whereColumn('later.created_at', '>', 'orders.created_at');
    }

    /**
     * Cliente (nunca a equipa, User::scopeCustomers) que nao recusou ofertas.
     * A consulta e a do `whereHas` sobre o utilizador.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function acceptsOffers(Builder $query): Builder
    {
        return CustomerBase::constrainUser($query);
    }
}
