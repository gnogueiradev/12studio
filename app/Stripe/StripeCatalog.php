<?php

namespace App\Stripe;

use App\Models\Product;
use App\Models\Variant;
use App\Services\SettingService;
use Illuminate\Support\Str;

/**
 * O espelho do catalogo no Stripe: um Product por produto, um Price por
 * variante. Serve os relatorios do Stripe — o que se cobra numa encomenda e
 * sempre o preco da encomenda (ver StripeCheckout).
 *
 * O 12studio manda e o Stripe segue: nada do que la se mudar a mao volta para
 * ca, e a proxima sincronizacao escreve por cima.
 *
 * Um Price do Stripe nao se edita. Quando o preco de uma variante muda, cria-se
 * um novo e arquiva-se o antigo — as vendas antigas continuam ligadas ao preco
 * com que foram feitas.
 */
class StripeCatalog
{
    /**
     * O modo da chave ('test'/'live') com que os ids gravados nos produtos e
     * nas variantes foram criados. Os ids de um modo nao existem no outro:
     * quem ensaia a loja com sk_test_ e depois passa a sk_live_ ficava com a
     * sincronizacao e o pagamento a falhar em todos os produtos (verificacao
     * de 2026-11-30).
     */
    public const MODE_KEY = 'stripe.catalog_mode';

    public function __construct(
        private StripeClient $stripe,
        private SettingService $settings,
    ) {}

    /**
     * Se os ids gravados sao do modo da chave em uso, e por isso se podem
     * mandar numa sessao. Sem modo gravado (antes da primeira sincronizacao)
     * nao se sabe, e a sessao vai sem eles: perde-se so o agrupamento nos
     * relatorios do Stripe, nunca o pagamento.
     */
    public function idsMatchKey(): bool
    {
        $mode = $this->stripe->keyMode();

        return $mode !== null && $this->settings->get(self::MODE_KEY) === $mode;
    }

    /** Se a chave mudou de modo (teste ↔ producao) desde a ultima sincronizacao completa. */
    public function modeChanged(): bool
    {
        $recorded = $this->settings->get(self::MODE_KEY);
        $mode = $this->stripe->keyMode();

        return $recorded !== null && $mode !== null && $recorded !== $mode;
    }

    /**
     * Depois de uma troca de modo, os produtos APAGADOS esquecem os ids do
     * outro: neste modo nunca venderam nada, e nao ha o que arquivar. Os
     * outros nao se tocam aqui — o 404 do Stripe recria-os um a um
     * (syncProduct), e um que um job ja tenha recriado neste modo fica como
     * esta, sem um segundo Product orfao no Dashboard. Devolve quantos.
     */
    public function forgetDeletedIds(): int
    {
        $products = Product::onlyTrashed()->whereNotNull('stripe_product_id')->pluck('id');

        Variant::query()->whereIn('product_id', $products)->toBase()->update(['stripe_price_id' => null, 'stripe_price_cents' => null]);

        return Product::onlyTrashed()->whereKey($products)->toBase()->update(['stripe_product_id' => null]);
    }

    /** Depois de uma sincronizacao completa sem falhas: os ids sao deste modo. */
    public function rememberMode(): void
    {
        $mode = $this->stripe->keyMode();

        if ($mode !== null) {
            $this->settings->set(self::MODE_KEY, $mode);
        }
    }

    /**
     * Um Product do Stripe so esta ativo enquanto o produto se pode vender: um
     * arquivado ou apagado fica la (as vendas apontam para ele), mas inativo.
     */
    public static function sellable(Product $product): bool
    {
        return ! $product->trashed() && $product->status !== 'archived';
    }

    public function sync(Product $product): void
    {
        $product->loadMissing(['variants.color', 'primaryImage', 'images']);

        $recreated = $this->syncProduct($product);

        foreach ($product->variants as $variant) {
            $this->syncPrice($product, $variant);
        }

        // A primeira sincronizacao de sempre diz de que modo sao os ids, mas
        // so se nao houver outros: ids gravados antes, de um modo que nao se
        // sabe, ficam por confirmar ate a sincronizacao completa (o comando).
        // Um produto que teve de nascer de novo e sinal de ids do outro modo.
        if (! $recreated
            && $this->settings->get(self::MODE_KEY) === null
            && Product::withTrashed()->whereNotNull('stripe_product_id')->whereKeyNot($product->getKey())->doesntExist()) {
            $this->rememberMode();
        }
    }

    /**
     * @return bool Se o produto teve de nascer de novo (o Stripe nao conhecia o id gravado).
     */
    private function syncProduct(Product $product): bool
    {
        $previous = null;
        $data = [
            'name' => Str::limit($product->name, 250, ''),
            'active' => self::sellable($product),
            'description' => $this->description($product),
            'metadata' => ['product_id' => (string) $product->getKey()],
        ];

        $image = $this->imageUrl($product);

        if ($image !== null) {
            $data['images'] = [$image];
        }

        if ($product->stripe_product_id !== null) {
            try {
                $this->stripe->post("products/{$product->stripe_product_id}", $data);

                return false;
            } catch (StripeException $exception) {
                if (! self::missing($exception)) {
                    throw $exception;
                }

                // O Stripe nao o conhece: e de outro modo (teste/producao) ou
                // foi apagado no Dashboard. Os Prices dele tambem nao
                // existem; nasce tudo de novo. O id antigo so se esquece
                // depois de o novo existir: com a resposta perdida, a proxima
                // tentativa precisa dele para repetir a mesma chave.
                $previous = $product->stripe_product_id;
            }
        }

        // Com chave de idempotencia: se a resposta se perder, a proxima
        // tentativa recebe o mesmo Product em vez de criar um segundo. Ao
        // nascer de novo leva o id antigo na chave: a primeira chave podia
        // devolver o Product que o Stripe ja nao conhece. E leva o modo da
        // chave, para um ensaio em teste nunca responder por producao.
        $key = "12studio-{$this->mode()}-product-{$product->getKey()}".($previous !== null ? "-de-novo-{$previous}" : '');
        $created = $this->stripe->post('products', $data, $key);

        $product->forceFill(['stripe_product_id' => (string) $created['id']])->saveQuietly();

        if ($previous !== null) {
            $this->forgetPrices($product);
        }

        return $previous !== null;
    }

    private function syncPrice(Product $product, Variant $variant): void
    {
        $wanted = $variant->active && self::sellable($product);

        // O stripe_price_cents e tambem o sinal de que o Price esta ativo: ao
        // arquivar fica a null. Assim uma sincronizacao sem mudancas nao faz
        // pedido nenhum — um produto com quarenta variantes nao faz quarenta.
        if (! $wanted) {
            if ($variant->stripe_price_id !== null && $variant->stripe_price_cents !== null) {
                $this->archivePrice($variant->stripe_price_id);
                $variant->forceFill(['stripe_price_cents' => null])->saveQuietly();
            }

            return;
        }

        if ($variant->stripe_price_id !== null && $variant->stripe_price_cents === $variant->price_cents) {
            return;
        }

        $created = $this->stripe->post('prices', [
            'product' => $product->stripe_product_id,
            'currency' => config('stripe.currency', 'eur'),
            'unit_amount' => $variant->price_cents,
            'nickname' => $this->nickname($variant),
            'metadata' => ['variant_id' => (string) $variant->getKey(), 'sku' => $variant->sku],
            // O Product na chave: um Price que nasce de novo com o produto
            // (troca de modo) nao pode receber o que a chave antiga criou.
        ], "12studio-{$this->mode()}-price-{$variant->getKey()}-{$variant->price_cents}-".($variant->stripe_price_id ?? 'novo')."-{$product->stripe_product_id}");

        // Um Price que volta (variante reativada) nasce de novo: o antigo ja
        // esta arquivado.
        if ($variant->stripe_price_id !== null && $variant->stripe_price_cents !== null) {
            $this->archivePrice($variant->stripe_price_id);
        }

        $variant->forceFill([
            'stripe_price_id' => (string) $created['id'],
            'stripe_price_cents' => $variant->price_cents,
        ])->saveQuietly();
    }

    private function archivePrice(string $priceId): void
    {
        try {
            $this->stripe->post("prices/{$priceId}", ['active' => false]);
        } catch (StripeException $exception) {
            // Um Price que o Stripe nao conhece ja nao se pode cobrar.
            if (! self::missing($exception)) {
                throw $exception;
            }
        }
    }

    private function mode(): string
    {
        return $this->stripe->keyMode() ?? 'chave';
    }

    /** Os Prices de um Product que nasceu de novo ficaram no antigo: nascem tambem. */
    private function forgetPrices(Product $product): void
    {
        foreach ($product->variants as $variant) {
            $variant->forceFill(['stripe_price_id' => null, 'stripe_price_cents' => null])->saveQuietly();
        }
    }

    /** O Stripe respondeu que o objeto nao existe (para esta chave). */
    private static function missing(StripeException $exception): bool
    {
        return $exception->status === 404 && $exception->stripeCode === 'resource_missing';
    }

    /** O que distingue a variante nas listas do Dashboard: "M · Azul", ou o SKU. */
    private function nickname(Variant $variant): string
    {
        $parts = array_filter([$variant->size_label, $variant->color?->name]);

        return $parts === [] ? $variant->sku : implode(' · ', $parts);
    }

    /** A descricao e HTML (o editor do backoffice); o Stripe quer texto. */
    private function description(Product $product): ?string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) $product->description))));

        return $text === '' ? null : Str::limit($text, 1000);
    }

    /**
     * O Stripe vai buscar a imagem ao URL: so serve um endereco publico. Em
     * desenvolvimento (http://localhost) fica sem imagem.
     */
    private function imageUrl(Product $product): ?string
    {
        $image = $product->primaryImage ?? $product->images->first();
        $url = $image?->url;

        return is_string($url) && str_starts_with($url, 'https://') ? $url : null;
    }
}
