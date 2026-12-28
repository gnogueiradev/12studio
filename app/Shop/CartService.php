<?php

namespace App\Shop;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\PromoCode;
use App\Models\User;
use App\Models\Variant;
use App\Shop\Personalization\PersonalizationSchema;
use App\Stats\DailyCounter;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Tudo o que muda um carrinho. Nao calcula precos (e do CartQuoter) e nao
 * cria nada em leituras: so o `add` cria o carrinho, e so depois de validar.
 * Cada escrita faz touch ao carrinho, que e o que o mantem vivo ate ao prune.
 *
 * Cada escrita de um cliente com sessao (a guarda `customer`, nunca a
 * equipa) grava-o no carrinho (`user_id`); outro cliente passa a ser o dono,
 * e uma escrita sem sessao de cliente (um visitante, ou a equipa) larga o
 * dono (`user_id` a null). E o que o carrinho abandonado procura
 * (App\Automations\AbandonedCartAutomation).
 */
class CartService
{
    /** Teto absoluto de cada valor de personalizacao, diga o produto o que disser. */
    public const MAX_PERSONALIZATION_LENGTH = 200;

    /** O tamanho da coluna carts.promo_code. */
    private const MAX_PROMO_CODE_LENGTH = 40;

    public function find(?string $token): ?Cart
    {
        if ($token === null || $token === '') {
            return null;
        }

        return Cart::query()->where('token', $token)->first();
    }

    /** O carrinho do cookie deste pedido, se houver; nunca cria. */
    public function fromRequest(Request $request): ?Cart
    {
        return $this->find($request->cookies->getString((string) config('shop.cart.cookie')));
    }

    /**
     * @param  array<string, mixed>  $personalization  o que o cliente escreveu, por limpar
     *
     * @throws ValidationException
     */
    public function add(?Cart $cart, Variant $variant, int $qty, array $personalization): Cart
    {
        // A venda antes da personalizacao: o erro dos campos dizia os nomes
        // dos de um produto em rascunho (reverificacao de 2026-11-28).
        $this->assertBuyable($variant, $qty);

        $clean = $this->personalizationFor($variant->product, $personalization, $variant);
        $hash = CartItem::hashFor($clean);

        return DB::transaction(function () use ($cart, $variant, $qty, $clean, $hash): Cart {
            if ($cart === null) {
                $this->assertBuyable($variant, $qty);

                $cart = new Cart;
                $cart->token = Str::random(64);
                $this->claim($cart);
                $cart->save();

                // O carrinho nasce aqui: conta uma vez, nao a cada linha.
                DailyCounter::bumpFunnel(DailyCounter::CART);
            }

            try {
                $this->writeLine($cart, $variant, $qty, $clean, $hash);
            } catch (UniqueConstraintViolationException) {
                // Um duplo clique: o outro pedido criou esta linha entre a
                // consulta e a escrita. Agora ja existe, soma-se a ela.
                $this->writeLine($cart, $variant, $qty, $clean, $hash);
            }

            $this->touch($cart);

            return $cart;
        });
    }

    /**
     * @throws ValidationException
     * @throws ModelNotFoundException quando a linha nao e deste carrinho
     */
    public function setQty(Cart $cart, CartItem $item, int $qty): void
    {
        $this->assertOwns($cart, $item);
        $this->assertBuyable($item->variant, $qty, $this->inOtherLines($cart, $item->variant, $item));

        $item->update(['qty' => $qty]);
        $this->touch($cart);
    }

    /**
     * Corrige o que o cliente escreveu numa linha, sem a tirar do carrinho.
     * Se ficar igual a outra linha da mesma variante, as duas juntam-se na
     * mais antiga (a chave unica da tabela nao deixa haver duas iguais).
     *
     * @param  array<string, mixed>  $input  o que o cliente escreveu, por limpar
     *
     * @throws ValidationException
     * @throws ModelNotFoundException quando a linha nao e deste carrinho
     */
    public function setPersonalization(Cart $cart, CartItem $item, array $input): void
    {
        $this->assertOwns($cart, $item);

        // A venda primeiro, como no add: os erros dos campos dizem os nomes deles.
        $variant = $item->variant;
        $this->assertBuyable($variant, $item->qty, $this->inOtherLines($cart, $variant, $item));

        $clean = $this->personalizationFor($variant->product, $input, $variant);
        $hash = CartItem::hashFor($clean);

        DB::transaction(function () use ($cart, $item, $variant, $clean, $hash): void {
            $twin = $cart->items()
                ->where('variant_id', $variant->id)
                ->where('personalization_hash', $hash)
                ->whereKeyNot($item->id)
                ->first();
            $keep = $item;

            if ($twin !== null) {
                [$keep, $drop] = $twin->id < $item->id ? [$twin, $item] : [$item, $twin];
                $qty = $item->qty + $twin->qty;

                $this->assertBuyable($variant, $qty, $this->inOtherLines($cart, $variant, $keep));

                $drop->delete();
                $keep->qty = $qty;
            }

            $keep->fill([
                'personalization' => $clean === [] ? null : $clean,
                'personalization_hash' => $hash,
            ])->save();

            $this->touch($cart);
        });
    }

    /**
     * @throws ModelNotFoundException quando a linha nao e deste carrinho
     */
    public function remove(Cart $cart, CartItem $item): void
    {
        $this->assertOwns($cart, $item);

        $item->delete();
        $this->touch($cart);
    }

    /**
     * @throws ValidationException
     */
    public function setPromoCode(Cart $cart, ?string $code): void
    {
        $code = $code === null ? '' : PromoCode::normalizeCode($code);

        if (mb_strlen($code) > self::MAX_PROMO_CODE_LENGTH) {
            throw ValidationException::withMessages([
                'promo_code' => trans('store.cart.errors.promo_too_long', ['max' => self::MAX_PROMO_CODE_LENGTH]),
            ]);
        }

        $cart->update(['promo_code' => $code === '' ? null : $code]);
        $this->touch($cart);
    }

    /**
     * Esvazia o carrinho depois da compra. O clique num email que trazia
     * tambem sai: ja passou para o checkout, e uma compra seguinte neste
     * browser nao lho volta a dever.
     */
    public function clear(Cart $cart): void
    {
        $cart->items()->delete();
        $cart->update(['promo_code' => null, 'attribution' => null, 'gift_variant_id' => null, 'gift_personalization' => null]);
        $this->touch($cart);
    }

    /**
     * O brinde que o cliente escolheu. So se aceita uma opcao do escalao que
     * o carrinho atinge agora (a conta e do CartQuoter, a partir da BD); a
     * personalizacao passa pelas mesmas regras de uma peca paga. Com o email
     * do checkout, o escalao e o que esse email da (um codigo pessoal muda a base).
     *
     * @param  array<string, mixed>  $personalizationInput
     *
     * @throws ValidationException
     */
    public function setGift(Cart $cart, Variant $variant, array $personalizationInput, ?string $email = null): void
    {
        $gift = app(CartQuoter::class)->quote($cart, $email)->gift;
        $allowed = $gift !== null && collect($gift->options)->contains(fn (Variant $option): bool => $option->id === $variant->id);

        if (! $allowed) {
            throw ValidationException::withMessages(['gift' => trans('store.cart.gift.unavailable')]);
        }

        $clean = $this->personalizationFor($variant->product, $personalizationInput, $variant);

        $cart->update([
            'gift_variant_id' => $variant->id,
            'gift_personalization' => $clean === [] ? null : $clean,
        ]);
        $this->touch($cart);
    }

    /**
     * Fica so com os campos que o produto tem (com variante, os do tamanho
     * dela), limpos: sem espacos nem HTML,
     * sem vazios. As falhas vem todas juntas, com a chave `personalization.<campo>`.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     *
     * @throws ValidationException
     */
    public function personalizationFor(Product $product, array $input, ?Variant $variant = null): array
    {
        $clean = [];
        $errors = [];
        $locale = app()->getLocale();

        // A leitura tolerante do esquema: tipo desconhecido vale como texto.
        foreach (PersonalizationSchema::fields($product, $variant) as $field) {
            $key = $field['key'];
            $label = $this->labelOf($field, $key, $locale);
            $raw = $input[$key] ?? null;
            $value = is_scalar($raw) ? trim(strip_tags((string) $raw)) : '';
            $max = $field['maxLength'] !== null
                ? min($field['maxLength'], self::MAX_PERSONALIZATION_LENGTH)
                : self::MAX_PERSONALIZATION_LENGTH;

            if ($value === '') {
                if (! empty($field['required'])) {
                    $errors["personalization.{$key}"] = trans('store.cart.errors.required', ['label' => $label]);
                }

                continue;
            }

            // O valor gravado e o texto canonico (portugues) de uma das opcoes.
            if ($field['type'] === 'choice' && ! in_array($value, array_column($field['options'], 'value'), true)) {
                $errors["personalization.{$key}"] = trans('store.cart.errors.choice', ['label' => $label]);

                continue;
            }

            if ($field['type'] === 'number' && ! is_numeric($value)) {
                $errors["personalization.{$key}"] = trans('store.cart.errors.number', ['label' => $label]);

                continue;
            }

            if (mb_strlen($value) > $max) {
                $errors["personalization.{$key}"] = trans('store.cart.errors.too_long', ['label' => $label, 'max' => $max]);

                continue;
            }

            $clean[$key] = $value;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $clean;
    }

    /**
     * O rotulo no idioma do cliente, como a pagina do produto o mostra.
     *
     * @param  array<string, mixed>  $field
     */
    private function labelOf(array $field, string $key, string $locale): string
    {
        $translated = $field['label_i18n'][$locale] ?? null;

        if (is_string($translated) && $translated !== '') {
            return $translated;
        }

        return is_string($field['label'] ?? null) ? $field['label'] : $key;
    }

    /**
     * Soma a quantidade a linha que ja la esta, ou cria-a, sempre dentro
     * dos limites.
     *
     * @param  array<string, string>  $clean
     *
     * @throws ValidationException
     * @throws UniqueConstraintViolationException quando outro pedido criou a mesma linha entretanto
     */
    private function writeLine(Cart $cart, Variant $variant, int $qty, array $clean, string $hash): void
    {
        $existing = $cart->items()
            ->where('variant_id', $variant->id)
            ->where('personalization_hash', $hash)
            ->first();

        if ($existing !== null) {
            $this->assertBuyable($variant, $existing->qty + $qty, $this->inOtherLines($cart, $variant, $existing));
            $existing->update(['qty' => $existing->qty + $qty]);

            return;
        }

        $maxLines = (int) config('shop.cart.max_lines');

        if ($cart->items()->count() >= $maxLines) {
            throw ValidationException::withMessages([
                'cart' => trans('store.cart.errors.max_lines', ['max' => $maxLines]),
            ]);
        }

        $this->assertBuyable($variant, $qty, $this->inOtherLines($cart, $variant));

        $cart->items()->create([
            'variant_id' => $variant->id,
            'qty' => $qty,
            'personalization' => $clean === [] ? null : $clean,
            'personalization_hash' => $hash,
        ]);
    }

    /** O touch de cada escrita, com o cliente que a fez. */
    private function touch(Cart $cart): void
    {
        $this->claim($cart);
        $cart->touch();
    }

    /**
     * Grava no carrinho quem lhe escreve (o `save` do touch leva-o): o
     * cliente com sessao. Sem sessao de cliente (ou da equipa, que nunca e
     * dona), o carrinho deixa de ser de alguem: num computador partilhado, o
     * email do carrinho abandonado de um cliente podia levar o que outra
     * pessoa la pos.
     */
    private function claim(Cart $cart): void
    {
        $user = Auth::guard('customer')->user();

        $cart->user_id = $user instanceof User && ! $user->isStaff() ? $user->id : null;
    }

    private function assertOwns(Cart $cart, CartItem $item): void
    {
        if ((int) $item->cart_id !== (int) $cart->id) {
            throw (new ModelNotFoundException)->setModel(CartItem::class, [$item->id]);
        }
    }

    /**
     * As unidades da variante nas linhas mais antigas do carrinho (as mesmas
     * pecas com outra personalizacao). Mais antigas, como no CartQuoter: o
     * stock vai primeiro para elas, e o teto que a cotacao mostra numa linha
     * e o mesmo que o setQty aceita. Sem linha, conta todas.
     */
    private function inOtherLines(Cart $cart, Variant $variant, ?CartItem $line = null): int
    {
        return (int) $cart->items()
            ->where('variant_id', $variant->id)
            ->when($line !== null, fn ($query) => $query->where('id', '<', $line->id))
            ->sum('qty');
    }

    /**
     * A quantidade pedida tem de passar pela regra unica do que se compra.
     *
     * @throws ValidationException
     */
    private function assertBuyable(Variant $variant, int $qty, int $alsoInCart = 0): void
    {
        $check = Buyable::check($variant, $qty, alsoInCart: $alsoInCart);

        if ($check->ok) {
            return;
        }

        $message = match ($check->reason) {
            Buyable::BAD_QTY => trans('store.cart.errors.qty_range', ['max' => (int) config('shop.cart.max_qty')]),
            Buyable::OVER_STOCK => trans('store.cart.errors.over_stock', ['max' => (int) $check->maxQty]),
            Buyable::SOLD_OUT => trans('store.cart.errors.sold_out'),
            default => trans('store.cart.errors.not_buyable'),
        };

        throw ValidationException::withMessages(['qty' => $message]);
    }
}
