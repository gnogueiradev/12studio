<?php

namespace App\Shop;

use App\Gifts\GiftResolver;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Order;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\Variant;
use App\Services\OrderTotalsCalculator;
use App\Services\PromoCodeValidator;
use App\Shop\Personalization\PersonalizationSchema;
use App\Store\ProductDetail;
use App\Support\PromoCodeValidation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;

/**
 * A unica conta do carrinho. O carrinho, a compra e a fotografia da encomenda
 * perguntam aqui: nenhum outro sitio calcula um preco ou um total, e os precos
 * saem da base de dados de cada vez, nunca do que o cliente enviou.
 */
final class CartQuoter
{
    public function __construct(
        private readonly OrderTotalsCalculator $totals,
        private readonly PromoCodeValidator $promoCodes,
        private readonly LeadTime $leadTime,
        private readonly GiftResolver $gifts,
    ) {}

    /**
     * `$delivery` 'hand': entrega em mao, sem portes. A zona nao se valida
     * aqui (e do checkout); a conta so sabe que nao ha envio.
     */
    public function quote(Cart $cart, ?string $email = null, string $delivery = Order::DELIVERY_POST): Quote
    {
        $items = $cart->items()->with([
            'variant.product' => fn ($query) => $query->with([...Product::withTranslations(), 'primaryImage']),
            'variant.color',
            'variant.material',
        ])->get();

        // Uma consulta para o carrinho todo: o que ja nao esta a venda sai daqui.
        $forSale = Buyable::forSale($items->map(fn (CartItem $item) => $item->variant));

        // A mesma variante em varias linhas (personalizacoes diferentes)
        // gasta o mesmo stock: as linhas mais antigas ficam com ele primeiro.
        $before = [];
        $taken = [];
        foreach ($items->sortBy('id') as $item) {
            $before[$item->id] = $taken[$item->variant_id] ?? 0;
            $taken[$item->variant_id] = $before[$item->id] + $item->qty;
        }

        $lines = [];
        foreach ($items as $item) {
            $lines[] = $this->line($item, $forSale[$item->variant_id], $before[$item->id]);
        }

        // Uma linha com problema fica a mostra mas nao conta: o cliente ve o
        // que se passa sem pagar por ela.
        $counting = array_filter($lines, fn (QuoteLine $line): bool => $line->problem === null);
        $subtotal = array_sum(array_map(fn (QuoteLine $line): int => $line->lineCents, $counting));

        [$promoStatus, $promoMessage, $promoCodeId, $discount] = $this->promo($cart, $subtotal, $email);

        // Sem nada para enviar nao ha portes (nem falta para os portes gratis).
        // Em mao tambem nao: portes 0 e nada em falta para os gratis.
        $noShipping = $counting === [] || $delivery === Order::DELIVERY_HAND;
        $totals = $this->totals->calculate($subtotal, $discount, $noShipping ? 0 : null);
        $freeLeft = $noShipping ? 0 : $this->totals->freeShippingLeft($subtotal, $discount);

        // O brinde conta sobre o que se paga pelas pecas (sem portes) e entra
        // so depois das contas: e uma linha a 0 € fora de todos os totais.
        $gift = $counting === [] ? null : $this->gifts->resolve(
            $cart,
            $totals->subtotalCents - $totals->discountCents,
            array_reduce($counting, function (array $taken, QuoteLine $line): array {
                $taken[$line->variant->id] = ($taken[$line->variant->id] ?? 0) + $line->qty;

                return $taken;
            }, []),
        );

        // Antes de juntar o brinde: so as linhas pagas tem problemas.
        $problems = count($counting) !== count($lines);

        if ($gift?->line !== null) {
            $lines[] = $gift->line;
        }

        return new Quote(
            lines: $lines,
            subtotalCents: $totals->subtotalCents,
            discountCents: $totals->discountCents,
            shippingCents: $totals->shippingCents,
            totalCents: $totals->totalCents,
            freeShippingLeftCents: $freeLeft,
            promoCode: $cart->promo_code,
            promoStatus: $promoStatus,
            promoMessage: $promoMessage,
            promoCodeId: $promoCodeId,
            problems: $problems,
            belowMinimum: $lines !== [] && $counting !== [] && $totals->totalCents < Quote::MINIMUM_TOTAL_CENTS,
            gift: $gift,
        );
    }

    private function line(CartItem $item, bool $forSale, int $alsoInCart = 0): QuoteLine
    {
        $variant = $item->variant;
        $product = $variant->product;
        $check = Buyable::check($variant, $item->qty, $forSale, $alsoInCart);

        // Sem o que for de outro tamanho: um carrinho de antes de o campo ser
        // so do conjunto levava as cores dele na peca sozinha.
        $personalization = PersonalizationSchema::valuesFor($product, $variant, $item->personalization ?? []) ?: null;
        // Uma nota sozinha nunca paga a sobretaxa.
        $surcharge = $personalization !== null && PersonalizationSchema::chargesSurcharge($product, $personalization, $variant)
            ? (int) $product->personalization_surcharge_cents
            : 0;

        return new QuoteLine(
            itemId: $item->id,
            variant: $variant,
            productName: $product->name,
            variantLabel: self::variantLabel($variant),
            sku: $variant->sku,
            qty: $item->qty,
            maxQty: $check->maxQty,
            unitCents: $variant->price_cents,
            surchargeCents: $surcharge,
            lineCents: ($variant->price_cents + $surcharge) * $item->qty,
            vatRate: $product->vat_rate,
            personalization: $personalization,
            mode: $check->mode,
            imageUrl: $product->primaryImage?->url,
            // Pronto a enviar: o de sempre. Por encomenda: os pratos que esta
            // quantidade ocupa (o produto ja veio com a variante, sem N+1).
            leadDays: match ($check->mode) {
                null => null,
                'in_stock' => ProductDetail::READY_DAYS,
                default => $this->leadTime->forVariant($variant, $item->qty),
            },
            problem: $check->reason,
        );
    }

    /**
     * O que distingue a variante na compra: cor · material · tamanho, o que
     * ela tiver. So o tamanho deixava duas cores do mesmo tamanho iguais no
     * Stripe, no email e na encomenda. Com os nomes da lingua da loja, como o
     * resto da encomenda — o cliente ve-os traduzidos no CartPresenter.
     */
    public static function variantLabel(Variant $variant): ?string
    {
        $locale = (string) config('locales.default');

        $label = implode(' · ', array_filter([
            $variant->color?->translatedName($locale),
            $variant->material?->translatedName($locale),
            $variant->size_label,
        ], fn (?string $part): bool => $part !== null && $part !== ''));

        return $label === '' ? null : $label;
    }

    /**
     * O codigo do carrinho contra o subtotal das linhas que contam. Uma
     * recusa nao trava a compra: so deixa o desconto a zero.
     *
     * @return array{0: ?string, 1: ?string, 2: ?int, 3: int} estado, mensagem, id do codigo, desconto
     */
    private function promo(Cart $cart, int $subtotal, ?string $email): array
    {
        if ($cart->promo_code === null || $cart->promo_code === '') {
            return [null, null, null, 0];
        }

        $result = $this->promoCodes->validate($cart->promo_code, $subtotal, $email, ['cart_id' => $cart->id], ignoreCartId: $cart->id);

        // Um codigo pessoal (BEMVINDO-..., o de voltar a comprar) so na
        // montra com a sessao de cliente desse email (revisao de seguranca de
        // 2026-12-10): o email do "Pagar" nao esta provado, e quem soubesse o
        // codigo e o email do dono gastava-o por ele. Nao no PromoCodeValidator:
        // no backoffice o dono aplica-o pelo cliente.
        if ($result->promoCode?->email !== null
            && ($result->valid || in_array($result->reason, [PromoCodeValidation::EMAIL_REQUIRED, PromoCodeValidation::WRONG_EMAIL], true))) {
            $owner = Auth::guard('customer')->user();

            if ($owner === null) {
                $result = PromoCodeValidation::refused(PromoCodeValidation::SIGN_IN, 'Este código é pessoal: só com a sessão de cliente desse email.', $result->promoCode);
            } elseif (PromoCode::normalizeEmail((string) $owner->email) !== $result->promoCode->email) {
                $result = PromoCodeValidation::refused(PromoCodeValidation::WRONG_EMAIL, 'Este código é pessoal e pertence a outro email.', $result->promoCode);
            }
        }

        if ($result->valid) {
            return ['applied', null, $result->promoCode?->id, $result->discountCents];
        }

        $status = $result->reason === PromoCodeValidation::EMAIL_REQUIRED ? 'pending_email' : 'refused';

        // O texto do validador e portugues (o backoffice usa-o assim): ao
        // cliente a mensagem vai no idioma dele, pela razao da recusa, e o
        // valor com os separadores dele — a mesma localizacao `intl` com que
        // a montra formata os precos.
        $locale = app()->getLocale();
        $message = trans('store.cart.promo.'.$result->reason, [
            'amount' => Number::format(
                ($result->promoCode->min_subtotal_cents ?? 0) / 100,
                precision: 2,
                locale: (string) config("locales.available.{$locale}.intl", $locale),
            ),
        ]);

        return [$status, $message, null, 0];
    }
}
