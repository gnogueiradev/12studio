<?php

namespace App\Automations;

use App\Email\EmailFamily;
use App\Email\Locale\ProductNames;
use App\Mail\NewsletterWelcomeMail;
use App\Marketing\Purchases;
use App\Models\Automation as AutomationState;
use App\Models\AutomationRun;
use App\Models\NewsletterSubscription;
use App\Models\OrderItem;
use App\Models\OutboundEmail;
use App\Models\Product;
use App\Newsletter\NewsletterTopics;
use App\Support\LocalizedUrl;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Mail\Mailable;

/**
 * A serie de boas-vindas da newsletter, a uma inscricao confirmada que
 * aceita as novidades (`NewsletterTopics::NEWS`; uma v1, so com o resumo
 * mensal, nunca):
 *
 * - passo 1, a historia da loja: confirmada nos ultimos 7 dias e depois de
 *   a automacao ter sido ligada (a ultima vez). As de antes nunca recebem;
 * - passo 2, os mais procurados: 4 dias depois de o passo 1 ter saido (o
 *   `sent_at` da linha, ou a reserva num `unknown`), e so nos 7 dias
 *   seguintes: uma automacao parada muito tempo nao continua a serie tarde.
 *
 * O sujeito e a inscricao; o email vai para o endereco dela. Familia
 * `marketing` com o tema `news`: o gate deixa-a de fora se a pessoa sair ou
 * deixar as novidades, e o `stillApplies` volta a perguntar o mesmo.
 */
class NewsletterWelcomeAutomation extends Automation
{
    public const KEY = 'newsletter_welcome';

    public const SUBJECT = 'newsletter_subscription';

    public const STEP_STORY = 1;

    public const STEP_BEST_SELLERS = 2;

    /** O passo 1, nos dias depois da confirmacao. */
    private const STORY_WINDOW_DAYS = 7;

    /** O passo 2, este numero de dias depois de o passo 1 sair... */
    private const BEST_SELLERS_AFTER_DAYS = 4;

    /** ...e so nos dias seguintes. */
    private const BEST_SELLERS_WINDOW_DAYS = 7;

    /** As vendas que contam para os mais procurados, em dias. */
    private const SALES_DAYS = 90;

    /** Quantas pecas leva o passo 2. */
    private const PRODUCTS = 4;

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Boas-vindas da newsletter';
    }

    public function description(): string
    {
        return 'Dois emails a quem confirma a inscrição na newsletter e aceita as novidades: a história da loja logo a seguir e, 4 dias depois de esse sair, as peças mais vendidas dos últimos 90 dias. Só para inscrições confirmadas depois de ligares a automação.';
    }

    public function templateKeys(): array
    {
        return ['newsletter_welcome_1', 'newsletter_welcome_2'];
    }

    public function templateKey(int $step): string
    {
        return $step === self::STEP_BEST_SELLERS ? 'newsletter_welcome_2' : 'newsletter_welcome_1';
    }

    public function topicFor(string $family): ?string
    {
        return NewsletterTopics::NEWS;
    }

    /** @return list<AutomationCandidate> */
    public function due(CarbonImmutable $now): array
    {
        return [...$this->storiesDue($now), ...$this->bestSellersDue($now)];
    }

    /**
     * A inscricao ainda confirmada, com o mesmo endereco, a aceitar as
     * novidades. No passo 2, tambem pelo menos uma peca na montra: sem
     * nenhuma, "os mais procurados" sairia vazio.
     */
    public function stillApplies(AutomationRun $run): bool
    {
        $subscription = NewsletterSubscription::query()->find($run->subject_id);

        if ($subscription === null || ! $this->receives($subscription) || $subscription->email !== $run->email) {
            return false;
        }

        return $run->step !== self::STEP_BEST_SELLERS || self::products()['products'] !== [];
    }

    public function mail(AutomationRun $run, ?string $locale = null): Mailable
    {
        $products = $run->step === self::STEP_BEST_SELLERS ? self::products($locale) : ['best_sellers' => false, 'products' => []];

        return $this->inLocale(new NewsletterWelcomeMail(
            $run->step,
            $products['products'],
            $products['best_sellers'],
            WinBackAutomation::shopUrl($locale),
            OptOutLink::requiredFor($run, $locale),
            OptOutLink::preferencesFor((string) $run->family, $run->email, $locale),
        ), $locale);
    }

    /**
     * As pecas do passo 2: ate 4 da montra, as mais vendidas (em unidades)
     * nos ultimos 90 dias, nas compras que contam (`Purchases`). Sem vendas,
     * as mais recentes (e `best_sellers` fica false, para o titulo nao
     * mentir). So o nome e o link: sem precos. Na lingua `$locale` (sem ela,
     * a de omissao): o nome traduzido e o link com o prefixo.
     *
     * @return array{best_sellers: bool, products: list<array{name: string, url: string}>}
     */
    public static function products(?string $locale = null): array
    {
        $locale ??= (string) config('locales.default');
        $card = fn (Product $product): array => self::card($product, $locale);

        $sold = OrderItem::query()
            ->join('variants', 'variants.id', '=', 'order_items.variant_id')
            ->whereIn('order_items.order_id', Purchases::validOrders()->where('created_at', '>=', now()->subDays(self::SALES_DAYS))->select('id'))
            ->whereIn('variants.product_id', Product::query()->visibleInStore()->select('products.id'))
            ->groupBy('variants.product_id')
            ->selectRaw('variants.product_id as product_id, sum(order_items.qty) as sold')
            ->orderByDesc('sold')
            ->orderBy('variants.product_id')
            ->limit(self::PRODUCTS)
            ->pluck('product_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($sold !== []) {
            $products = Product::query()->whereKey($sold)->get()->keyBy('id');

            return [
                'best_sellers' => true,
                'products' => array_values(array_map(fn (int $id): array => $card($products[$id]), array_filter($sold, fn (int $id): bool => isset($products[$id])))),
            ];
        }

        $newest = Product::query()
            ->visibleInStore()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::PRODUCTS)
            ->get();

        return ['best_sellers' => false, 'products' => array_values(array_map($card, $newest->all()))];
    }

    /**
     * O nome na lingua (o portugues, sem traducao) e a pagina do produto, com
     * o host do `APP_URL`: na lingua de omissao, na rota sem idioma; noutra,
     * com o prefixo.
     *
     * @return array{name: string, url: string}
     */
    private static function card(Product $product, string $locale): array
    {
        return [
            'name' => ProductNames::of($product, $locale),
            'url' => rtrim((string) config('app.url'), '/')
                .LocalizedUrl::path(route('store.product', ['slug' => $product->slug], absolute: false), $locale),
        ];
    }

    /**
     * As confirmadas desde a ultima vez que a automacao foi ligada e nos
     * ultimos 7 dias. Desligada, nenhuma: ligar agora so conta as que vierem.
     *
     * @return list<AutomationCandidate>
     */
    private function storiesDue(CarbonImmutable $now): array
    {
        $enabledAt = AutomationState::query()->where('key', self::KEY)->value('enabled_at');

        if ($enabledAt === null) {
            return [];
        }

        $since = CarbonImmutable::parse($enabledAt)->max($now->subDays(self::STORY_WINDOW_DAYS));
        $candidates = [];

        $subscriptions = $this->confirmed()
            ->where('confirmed_at', '>=', $since)
            ->where('confirmed_at', '<=', $now)
            ->orderBy('id')
            ->get();

        foreach ($subscriptions as $subscription) {
            if ($subscription->accepts(NewsletterTopics::NEWS)) {
                $candidates[] = $this->candidate($subscription, self::STEP_STORY, $now);
            }
        }

        return $candidates;
    }

    /**
     * As inscricoes cujo passo 1 saiu (ou pode ter saido) entre 11 e 4 dias
     * atras, e que ainda recebem.
     *
     * @return list<AutomationCandidate>
     */
    private function bestSellersDue(CarbonImmutable $now): array
    {
        $until = $now->subDays(self::BEST_SELLERS_AFTER_DAYS);
        $from = $until->subDays(self::BEST_SELLERS_WINDOW_DAYS);

        $runs = AutomationRun::query()
            ->where('automation', self::KEY)
            ->where('subject_type', self::SUBJECT)
            ->where('step', self::STEP_STORY)
            ->whereHas('outboundEmail', fn (Builder $query) => $query
                ->whereIn('status', [OutboundEmail::STATUS_SENT, OutboundEmail::STATUS_UNKNOWN])
                ->whereRaw('coalesce(sent_at, reserved_at) >= ?', [$from->format('Y-m-d H:i:s')])
                ->whereRaw('coalesce(sent_at, reserved_at) <= ?', [$until->format('Y-m-d H:i:s')]))
            ->orderBy('subject_id')
            ->get();

        $subscriptions = $this->confirmed()->whereKey($runs->pluck('subject_id'))->get()->keyBy('id');
        $candidates = [];

        foreach ($runs as $run) {
            $subscription = $subscriptions[$run->subject_id] ?? null;

            if ($subscription !== null && $subscription->accepts(NewsletterTopics::NEWS) && $subscription->email === $run->email) {
                $candidates[] = $this->candidate($subscription, self::STEP_BEST_SELLERS, $now);
            }
        }

        return $candidates;
    }

    /** @return Builder<NewsletterSubscription> */
    private function confirmed(): Builder
    {
        return NewsletterSubscription::query()->where('status', NewsletterSubscription::STATUS_CONFIRMED);
    }

    private function receives(NewsletterSubscription $subscription): bool
    {
        return $subscription->status === NewsletterSubscription::STATUS_CONFIRMED && $subscription->accepts(NewsletterTopics::NEWS);
    }

    private function candidate(NewsletterSubscription $subscription, int $step, CarbonImmutable $now): AutomationCandidate
    {
        return new AutomationCandidate(self::SUBJECT, $subscription->id, $step, $subscription->email, EmailFamily::MARKETING, $now);
    }
}
