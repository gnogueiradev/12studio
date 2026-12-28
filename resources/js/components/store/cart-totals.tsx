import { Link } from '@inertiajs/react';
import { Check, Gift } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { usePrice } from '@/lib/money';
import { useUnsavedEdits } from '@/lib/unsaved-edits';
import { cn } from '@/lib/utils';
import type { CartData } from '@/types/shop';

/**
 * "Finalizar compra", ou o mesmo botão desligado. Desligado, aponta
 * (`aria-describedby`) para a frase que diz porquê. Com uma correção por
 * guardar numa linha, o clique leva o cliente até ela em vez de seguir.
 */
export function CheckoutButton({
    cart,
    reasonId,
    className,
}: {
    cart: CartData;
    /** O id do CheckoutReason ao lado deste botão. */
    reasonId?: string;
    className?: string;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const unsaved = useUnsavedEdits();

    return cart.canCheckout ? (
        <Button asChild size="lg" className={cn('h-12 text-base', className)}>
            <Link
                href={url('/finalizar')}
                onClick={(event) => {
                    if (unsaved?.showFirst()) {
                        event.preventDefault();
                    }
                }}
            >
                {t('cart.checkout')}
            </Link>
        </Button>
    ) : (
        <Button
            size="lg"
            className={cn('h-12 text-base', className)}
            disabled
            aria-describedby={reasonId}
        >
            {t('cart.checkout')}
        </Button>
    );
}

/**
 * Porque é que ainda não se pode finalizar: linhas com problema, um código
 * que deixa o total abaixo do mínimo, ou as duas coisas. Nada quando se pode
 * (ou quando o carrinho está vazio, que se vê sozinho).
 */
export function CheckoutReason({
    cart,
    id,
    className,
}: {
    cart: CartData;
    id: string;
    className?: string;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const problems = cart.lines.some((line) => line.problem !== null);
    const needsGift = cart.gift?.needsChoice === true;

    if (cart.canCheckout || (!problems && !cart.belowMinimum && !needsGift)) {
        return null;
    }

    return (
        <div
            id={id}
            className={cn(
                'flex flex-col gap-1 text-sm text-muted-foreground',
                className,
            )}
        >
            {problems && <p>{t('cart.blocked')}</p>}
            {needsGift && <p>{t('cart.gift.needs_choice')}</p>}
            {cart.belowMinimum && (
                <p>
                    {t('cart.below_minimum')}{' '}
                    <Link
                        href={url('/contacto')}
                        className="font-medium text-foreground underline underline-offset-4"
                    >
                        {t('cart.talk_to_us')}
                    </Link>
                    .
                </p>
            )}
        </div>
    );
}

/**
 * O total do carrinho sem os portes, que só se calculam ao finalizar: o que o
 * resumo e a barra do telemóvel mostram, sempre o mesmo número.
 */
export function totalBeforeShipping(cart: CartData): number {
    return cart.totalCents - cart.shippingCents;
}

/**
 * As contas do carrinho (painel e página) e o que falta para os portes
 * grátis — a razão para juntar mais uma peça. Anunciadas com calma a quem usa
 * leitor de ecrã: mudar uma quantidade lê o total novo.
 *
 * Com `shippingAtCheckout` (carrinho e painel) os portes ainda não têm valor:
 * dependem da morada e da entrega, que só se escolhem ao finalizar. A linha
 * diz isso e o total fica sem eles. O finalizar mostra o valor a sério, mas
 * só depois do email: no 1.º passo vem com `shippingNote`, que troca o texto
 * da linha ("Calculados no passo seguinte").
 */
export function CartTotals({
    cart,
    shippingAtCheckout = false,
    shippingNote,
    className,
    handDelivery = false,
}: {
    cart: CartData;
    shippingAtCheckout?: boolean;
    /** O texto da linha dos portes quando ainda não têm valor. */
    shippingNote?: string;
    className?: string;
    /** Entrega em mão: o carrinho já vem sem portes, e a linha diz porquê. */
    handDelivery?: boolean;
}) {
    const t = useT();
    const price = usePrice();
    const total = shippingAtCheckout
        ? totalBeforeShipping(cart)
        : cart.totalCents;

    // Os portes são grátis quando o que se paga pelas peças (já com o
    // desconto) chega ao limite: o limite é esse valor mais o que falta.
    const paidForItems = Math.max(0, cart.subtotalCents - cart.discountCents);
    const threshold = paidForItems + cart.freeShippingLeftCents;
    const progress = threshold > 0 ? Math.min(1, paidForItems / threshold) : 1;

    return (
        <div
            aria-live="polite"
            className={cn('flex flex-col gap-4 text-sm', className)}
        >
            {handDelivery ? null : cart.freeShippingLeftCents > 0 ? (
                <div className="flex flex-col gap-2">
                    <p>
                        {t('cart.shipping_left', {
                            amount: price(cart.freeShippingLeftCents),
                        })}
                    </p>
                    <div
                        aria-hidden="true"
                        className="h-1.5 overflow-hidden rounded-full bg-muted"
                    >
                        <div
                            className="h-full rounded-full bg-success transition-[width] duration-500"
                            style={{ width: `${progress * 100}%` }}
                        />
                    </div>
                </div>
            ) : (
                <p className="flex items-center gap-1.5 font-medium text-success-soft-foreground">
                    <Check aria-hidden="true" className="size-4" />
                    {t('cart.free_shipping')}
                </p>
            )}

            {cart.gift && cart.gift.missingCents > 0 && (
                <p className="flex items-center gap-1.5">
                    <Gift
                        aria-hidden="true"
                        className="size-4 shrink-0 text-muted-foreground"
                    />
                    {t(
                        cart.gift.tierMinCents === null
                            ? 'cart.gift.missing'
                            : 'cart.gift.missing_next',
                        { amount: price(cart.gift.missingCents) },
                    )}
                </p>
            )}

            <dl className="grid grid-cols-[1fr_auto] gap-x-4 gap-y-2">
                <dt className="text-muted-foreground">{t('cart.subtotal')}</dt>
                <dd className="text-right">{price(cart.subtotalCents)}</dd>

                {cart.discountCents > 0 && (
                    <>
                        <dt className="text-muted-foreground">
                            {t('cart.discount')}
                        </dt>
                        <dd className="text-right">
                            −{price(cart.discountCents)}
                        </dd>
                    </>
                )}

                <dt className="text-muted-foreground">{t('cart.shipping')}</dt>
                {handDelivery ? (
                    <dd className="text-right">
                        {t('checkout.delivery.summary_hand')}
                    </dd>
                ) : cart.shippingCents === 0 ? (
                    <dd className="text-right">{t('cart.free')}</dd>
                ) : shippingAtCheckout ? (
                    <dd className="text-right text-muted-foreground">
                        {shippingNote ?? t('cart.shipping_at_checkout')}
                    </dd>
                ) : (
                    <dd className="text-right">{price(cart.shippingCents)}</dd>
                )}

                <dt className="border-t border-border pt-3 text-base font-semibold">
                    {t('cart.total')}
                </dt>
                <dd className="border-t border-border pt-3 text-right text-base font-semibold">
                    {price(total)}
                </dd>
            </dl>
        </div>
    );
}
