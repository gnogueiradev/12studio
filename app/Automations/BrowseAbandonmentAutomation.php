<?php

namespace App\Automations;

use App\Automations\Concerns\FamilyByLegalBase;
use App\Customers\CustomerBase;
use App\Email\EmailFamily;
use App\Email\Locale\MailFormat;
use App\Email\Locale\ProductNames;
use App\Mail\BrowseAbandonmentMail;
use App\Marketing\ViewTracking;
use App\Models\AutomationRun;
use App\Models\Cart;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductView;
use App\Models\PromoCode;
use App\Models\User;
use App\Support\LocalizedUrl;
use App\Support\PriceRange;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Collection;

/**
 * "Viu e nao comprou": a um cliente com sessao que abriu paginas de produto
 * (`product_views`, so com o registo ligado) e cuja ultima visita foi ha
 * entre 24 e 72 horas, um lembrete com ate 3 das pecas que viu. A janela
 * impede que ligar a automacao avise visitas antigas. Sem desconto.
 *
 * - nada se comprou (ou ficou a pagar no Multibanco) depois da primeira das
 *   visitas da janela, ou se mexeu num carrinho com linhas nas ultimas 72
 *   horas (esse caso e o do carrinho abandonado): as mesmas regras do
 *   `AbandonedCartAutomation`;
 * - so pecas ainda a venda (ativas e com uma variante a venda), as mais
 *   vistas primeiro e, a igualdade, as mais recentes;
 * - no maximo um por pessoa a cada 30 dias. O sujeito e o utilizador e o
 *   passo e o dia (dias desde 1970): o indice unico das corridas deixa
 *   repetir depois dos 30 dias e o `due()` impede-o antes.
 *
 * So com o registo de visitas ligado (ViewTracking): desligado, nem se
 * escolhem candidatos nem sai uma corrida ja agendada.
 *
 * A familia segue a regra D1(a) (`FamilyByLegalBase`). O email vai para o
 * endereco da conta, com o nome dela. A selecao dos candidatos le tudo em
 * lote (visitas, carrinhos, encomendas e corridas), nunca por pessoa.
 */
class BrowseAbandonmentAutomation extends Automation
{
    use FamilyByLegalBase;

    public const KEY = 'browse_abandonment';

    /**
     * So `customer` e `marketing`: sem carrinho, nunca sai como `reminder`
     * (essa e a do carrinho e do pagamento abandonados).
     *
     * @return list<string>
     */
    public function families(): array
    {
        return [EmailFamily::CUSTOMER, EmailFamily::MARKETING];
    }

    public const SUBJECT = 'user';

    /** A janela, em horas desde a ultima visita. */
    private const FROM_HOURS = 24;

    private const UNTIL_HOURS = 72;

    /** Um carrinho com linhas mexido nestas horas e do carrinho abandonado. */
    private const CART_HOURS = 72;

    /** Um email destes por pessoa neste numero de dias. */
    private const ONCE_EVERY_DAYS = 30;

    /** As pecas do email. */
    public const MAX_PRODUCTS = 3;

    /** Quantas pessoas se consultam de cada vez (o limite de variaveis do SQLite). */
    private const BATCH = 400;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Viu e não comprou';
    }

    public function description(): string
    {
        return 'Um lembrete, entre 24 e 72 horas depois, a um cliente com sessão iniciada que viu peças da loja e não comprou, com até 3 dessas peças e um botão para a loja. Só há visitas com o registo de visitas ligado no painel de Marketing. No máximo um a cada 30 dias a cada pessoa. Sem desconto.';
    }

    public function templateKeys(): array
    {
        return ['browse_abandonment'];
    }

    /**
     * Uma lista (e nao um cursor): o varrimento escreve enquanto a percorre.
     *
     * @return list<AutomationCandidate>
     */
    public function due(CarbonImmutable $now): array
    {
        // Sem o registo ligado nao se manda nada (as visitas ficam e saem aos 90 dias).
        if (! app(ViewTracking::class)->enabled()) {
            return [];
        }

        // Para cada pessoa, a primeira visita das que contam.
        $firstViews = ProductView::query()
            ->whereBetween('last_viewed_at', [$now->subHours(self::UNTIL_HOURS), $now->subHours(self::FROM_HOURS)])
            ->whereIn('user_id', self::eligibleUsers()->select('users.id'))
            ->whereIn('product_id', self::sellableProducts()->select('products.id'))
            ->groupBy('user_id')
            ->selectRaw('user_id, min(first_viewed_at) as first_viewed_at')
            ->orderBy('user_id')
            ->pluck('first_viewed_at', 'user_id');

        $candidates = [];
        $step = intdiv($now->getTimestamp(), 86_400);

        foreach ($firstViews->keys()->chunk(self::BATCH) as $chunk) {
            $ids = array_values($chunk->map(fn (mixed $id): int => (int) $id)->all());
            $users = User::query()->whereIn('id', $ids)->orderBy('id')->get();
            $emails = $users->mapWithKeys(fn (User $user): array => [$user->id => PromoCode::normalizeEmail($user->email)])->filter();
            $emailList = array_values($emails->all());

            $withCart = Cart::query()
                ->whereIn('user_id', $ids)
                ->where('updated_at', '>=', $now->subHours(self::CART_HOURS))
                ->whereHas('items')
                ->distinct()
                ->pluck('user_id')
                ->flip();
            $reminded = AutomationRun::query()
                ->where('automation', self::KEY)
                ->whereIn('email', $emailList)
                ->where('created_at', '>=', $now->subDays(self::ONCE_EVERY_DAYS))
                ->distinct()
                ->pluck('email')
                ->flip();
            $orders = $this->ordersOf($ids, $emailList, CarbonImmutable::parse((string) $firstViews->min()));

            foreach ($users as $user) {
                $email = $emails[$user->id] ?? null;

                if ($email === null || $withCart->has($user->id) || $reminded->has($email)) {
                    continue;
                }

                $since = CarbonImmutable::parse((string) $firstViews[$user->id]);

                if ($this->boughtSince($orders, $user->id, $email, $since)) {
                    continue;
                }

                $candidates[] = new AutomationCandidate(self::SUBJECT, $user->id, $step, $email, $this->familyFor($email), $now);
            }
        }

        return $candidates;
    }

    /**
     * Ainda cliente ativo com o mesmo email, com pecas a mostrar (as visitas
     * da janela da corrida), sem compra desde a primeira delas, sem carrinho
     * com linhas mexido nas ultimas 72 horas, e a pessoa nao tirou os
     * lembretes (`FamilyByLegalBase`).
     */
    public function stillApplies(AutomationRun $run): bool
    {
        if (! app(ViewTracking::class)->enabled()) {
            return false;
        }

        $user = self::eligibleUsers()->find($run->subject_id);

        if (! $user instanceof User || PromoCode::normalizeEmail($user->email) !== $run->email) {
            return false;
        }

        $first = self::windowViews($user, $this->runTime($run))->min('first_viewed_at');

        if ($first === null) {
            return false;
        }

        $since = CarbonImmutable::parse((string) $first);

        return ! $this->hasRecentCart($user)
            && ! $this->boughtSince($this->ordersOf([$user->id], [$run->email], $since), $user->id, $run->email, $since)
            && ! $this->refusedReminders($run->email);
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $user = User::query()->findOrFail($run->subject_id);
        $language = $locale ?? (string) config('locales.default');

        return $this->inLocale(new BrowseAbandonmentMail(
            $user,
            self::items(self::productsFor($user, $this->runTime($run)), $language),
            (string) $run->family,
            WinBackAutomation::shopUrl($locale),
            OptOutLink::requiredFor($run, $locale),
            OptOutLink::preferencesFor((string) $run->family, $run->email, $locale),
        ), $locale);
    }

    /**
     * As visitas a mostrar: as da janela (24 a 72 horas antes de `$at`) a
     * pecas ainda a venda, as mais vistas primeiro e depois as mais recentes;
     * no maximo `MAX_PRODUCTS`, com o produto, as variantes a venda e as
     * imagens carregados.
     *
     * @return Collection<int, ProductView>
     */
    public static function productsFor(User $user, CarbonImmutable $at): Collection
    {
        return self::windowViews($user, $at)
            ->with(['product.variants' => fn ($variants) => $variants->scopes('visibleInStore'), 'product.images'])
            ->orderByDesc('views')
            ->orderByDesc('last_viewed_at')
            ->orderBy('product_id')
            ->limit(self::MAX_PRODUCTS)
            ->get();
    }

    /**
     * As pecas como o email as mostra: o nome na lingua do email, o link da
     * pagina publica (com o prefixo da lingua), a imagem principal (URL
     * absoluto) e o preco "desde" (a variante a venda mais barata).
     *
     * @param  Collection<int, ProductView>  $views
     * @return list<array{name: string, url: string, image: string|null, price: string}>
     */
    public static function items(Collection $views, string $locale): array
    {
        $items = [];

        foreach ($views as $view) {
            $product = $view->product;
            $image = $product->images->sortBy([['is_primary', 'desc'], ['sort_order', 'asc']])->first()?->og_url;

            $items[] = [
                'name' => ProductNames::of($product, $locale),
                'url' => self::productUrl($product, $locale),
                'image' => $image === null ? null : self::absolute($image),
                'price' => MailFormat::money((int) PriceRange::of($product->variants)->fromCents, $locale),
            ];
        }

        return $items;
    }

    /**
     * A pagina do produto, com o host do `APP_URL`: sem lingua (ou na de
     * omissao), na rota sem idioma; noutra, com o prefixo. Sem assinatura
     * nem dados pessoais: e a pagina publica.
     */
    public static function productUrl(Product $product, ?string $locale = null): string
    {
        return rtrim((string) config('app.url'), '/')
            .LocalizedUrl::path(
                route('store.product', ['slug' => $product->slug], absolute: false),
                $locale ?? (string) config('locales.default'),
            );
    }

    /** O URL de um ficheiro da loja, absoluto, com o host do `APP_URL`. */
    private static function absolute(string $url): string
    {
        return preg_match('#^https?://#i', $url) === 1 ? $url : rtrim((string) config('app.url'), '/').'/'.ltrim($url, '/');
    }

    /**
     * Os clientes que podem receber: nunca a equipa, ativos e com email.
     *
     * @return Builder<User>
     */
    private static function eligibleUsers(): Builder
    {
        // `constrainUser`: cliente (nunca a equipa) que nao recusou ofertas.
        return CustomerBase::constrainUser(User::query())->whereNull('disabled_at')->whereNotNull('email');
    }

    /**
     * Os produtos a venda: ativos, com categoria visivel e uma variante a
     * venda com preco.
     *
     * @return Builder<Product>
     */
    private static function sellableProducts(): Builder
    {
        return Product::query()
            ->visibleInStore()
            ->whereHas('variants', fn (Builder $variants) => $variants->scopes('visibleInStore')->where('price_cents', '>', 0));
    }

    /**
     * As visitas da pessoa na janela de `$at` a pecas a venda.
     *
     * @return Builder<ProductView>
     */
    private static function windowViews(User $user, CarbonImmutable $at): Builder
    {
        return ProductView::query()
            ->where('user_id', $user->id)
            ->whereBetween('last_viewed_at', [$at->subHours(self::UNTIL_HOURS), $at->subHours(self::FROM_HOURS)])
            ->whereIn('product_id', self::sellableProducts()->select('products.id'));
    }

    private function runTime(AutomationRun $run): CarbonImmutable
    {
        return CarbonImmutable::instance($run->created_at ?? now());
    }

    /**
     * As encomendas, pagas ou por pagar (no Multibanco), criadas desde
     * `$since`, das contas ou dos emails dados: so as colunas que contam,
     * numa consulta.
     *
     * @param  list<int>  $userIds
     * @param  list<string>  $emails
     * @return Collection<int, Order>
     */
    private function ordersOf(array $userIds, array $emails, DateTimeInterface $since): Collection
    {
        return Order::query()
            ->where(function (Builder $query) use ($userIds, $emails): void {
                $query->whereIn('user_id', $userIds);

                if ($emails !== []) {
                    $query->orWhereRaw('lower(trim(email)) in ('.implode(',', array_fill(0, count($emails), '?')).')', $emails);
                }
            })
            ->where('created_at', '>=', $since)
            ->where(fn (Builder $query) => $query
                ->where('payment_status', 'paid')
                ->orWhere('status', 'pending_payment'))
            ->get(['id', 'user_id', 'email', 'created_at']);
    }

    /**
     * Uma encomenda da pessoa (pela conta ou pelo email) criada desde
     * `$since`, paga ou ainda por pagar: a compra fez-se.
     *
     * @param  Collection<int, Order>  $orders
     */
    private function boughtSince(Collection $orders, int $userId, string $email, CarbonImmutable $since): bool
    {
        return $orders->contains(fn (Order $order): bool => $order->created_at !== null
            && $order->created_at->gte($since)
            && ($order->user_id === $userId || PromoCode::normalizeEmail($order->email) === $email));
    }

    private function hasRecentCart(User $user): bool
    {
        return Cart::query()
            ->where('user_id', $user->id)
            ->where('updated_at', '>=', now()->subHours(self::CART_HOURS))
            ->whereHas('items')
            ->exists();
    }
}
