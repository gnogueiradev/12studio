import { router } from '@inertiajs/react';
import { ShoppingBag } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import type { ReactNode } from 'react';
import InputError from '@/components/input-error';
import { CartDrawer } from '@/components/store/cart-drawer';
import { QuantityStepper, useMaxQty } from '@/components/store/cart-lines';
import { PersonalizationInputs } from '@/components/store/personalization-inputs';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { metaValue, trackMeta } from '@/lib/meta-pixel';
import { usePrice } from '@/lib/money';
import {
    chargesSurcharge,
    errorsAfterChange,
    fieldsForVariant,
    focusFirstError,
    groupFields,
    isPalette,
    missingFields,
} from '@/lib/personalization';
import { cn } from '@/lib/utils';
import type { CartData } from '@/types/shop';
import type { ProductDetailData, ProductVariantData } from '@/types/store';

/**
 * Comprar a variante escolhida: personalização, quantidade e "Adicionar ao
 * carrinho". Só aparece quando a loja vende e a variante se pode comprar —
 * quem decide isso é o product-main; aqui já se sabe que sim.
 *
 * O botão fica desligado enquanto o pedido corre: um duplo clique no
 * primeiro "Adicionar" criava dois carrinhos. Com sucesso, abre o painel com
 * o carrinho que veio no flash.
 */
export function BuyBox({
    product,
    variant,
    barInfo,
}: {
    product: ProductDetailData;
    variant: ProductVariantData;
    /** O nome e o preço da barra fixa do telemóvel (do product-main). */
    barInfo: ReactNode;
}) {
    const t = useT();
    const price = usePrice();
    const url = useLocalizedUrl();
    const formId = useId();
    const formRef = useRef<HTMLFormElement>(null);
    const id = (field: string) => `${formId}-${field}`;

    const [qty, setQty] = useState(1);
    const [values, setValues] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [cart, setCart] = useState<CartData | null>(null);
    const [drawerOpen, setDrawerOpen] = useState(false);

    const limit = useMaxQty();
    const max = variant.buy.maxQty ?? limit;
    // Trocar para uma variante com menos stock não deixa a quantidade acima
    // do teto novo.
    const quantity = Math.min(qty, Math.max(1, max));
    // Com encomenda, levar mais do que há pronto faz a linha toda por
    // encomenda (Buyable): diz-se antes de adicionar, não depois.
    const beyondReady =
        variant.buy.mode === 'in_stock' && quantity > variant.buy.ready;
    // O prazo desta quantidade, da tabela do servidor. Acima do stock vale o
    // dela (a linha passa toda a encomenda); sem tabela, o da página.
    const lead = variant.leadByQty?.[quantity - 1] ?? null;
    const beyondLead = lead ?? product.orderLeadDays;
    // Por encomenda: só quando o prazo desta variante, nesta quantidade, não
    // é o que o bloco da página já diz (o da variante predefinida, com uma
    // peça). Cresce com os pratos que a quantidade ocupa, e uma variante
    // maior pode já ter outro prazo com uma peça só. Sem dados dos pratos é
    // igual ao da página, e nada aparece.
    const pageLead = product.leadDays;
    const leadForQty =
        variant.buy.mode === 'made_to_order' &&
        lead !== null &&
        (pageLead === null ||
            lead[0] !== pageLead[0] ||
            lead[1] !== pageLead[1])
            ? lead
            : null;
    // Só os deste tamanho; o que se escolheu nos outros fica guardado, para
    // quem volta atrás, mas não segue no pedido.
    const fields = fieldsForVariant(
        product.personalization?.fields ?? [],
        variant.id,
    );
    const surcharge = product.personalization?.surcharge ?? null;
    // Só a paleta de um conjunto: ela já traz o seu título, e dois seguidos
    // diziam o mesmo. A sobretaxa mostra-se sempre.
    const groups = groupFields(fields);
    const onlyPalette =
        groups.length === 1 && isPalette(groups[0]) && !surcharge;
    // O que esta escolha custa, com a sobretaxa só quando se aplica.
    const total =
        (variant.price +
            (chargesSurcharge(fields, values) ? (surcharge ?? 0) : 0)) *
        quantity;
    // No botão só quando difere do preço que a página já mostra em cima.
    const totalLabel = total !== variant.price ? ` · ${price(total)}` : '';
    const hasText = fields.some(
        (field) =>
            (field.type === 'text' || field.type === 'number') &&
            (values[field.key] ?? '').trim() !== '',
    );

    const changeValues = (next: Record<string, string>) => {
        // O erro de um campo sai assim que se mexe nele.
        setErrors((current) => errorsAfterChange(current, values, next));
        setValues(next);
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (busy) {
            return;
        }

        // Os obrigatórios vazios dizem-se já, sem ir ao servidor (que volta
        // a conferir tudo).
        const missing = missingFields(fields, values);

        if (missing.length > 0) {
            const next = Object.fromEntries(
                missing.map((field) => [
                    `personalization.${field.key}`,
                    t(
                        field.type === 'choice'
                            ? 'cart.errors.choice'
                            : 'cart.errors.required',
                        { label: field.label },
                    ),
                ]),
            );

            setErrors(next);
            focusFirstError(fields, next, id('p'));

            return;
        }

        setBusy(true);
        router.post(
            url('/carrinho/itens'),
            {
                variant_id: variant.id,
                qty: quantity,
                personalization: Object.fromEntries(
                    fields
                        .filter(({ key }) => key in values)
                        .map(({ key }) => [key, values[key]]),
                ),
            },
            {
                preserveScroll: true,
                onStart: () => setErrors({}),
                onFinish: () => setBusy(false),
                onError: (next) => {
                    setErrors(next);

                    if (!focusFirstError(fields, next, id('p'))) {
                        formRef.current?.scrollIntoView({
                            block: 'nearest',
                            behavior: 'smooth',
                        });
                    }
                },
                onSuccess: (page) => {
                    const flash = page.flash as { cart?: CartData };

                    if (flash.cart) {
                        trackMeta('AddToCart', {
                            content_ids: [String(variant.id)],
                            content_type: 'product',
                            content_name: product.name,
                            currency: 'EUR',
                            value: metaValue(total),
                        });
                        setCart(flash.cart);
                        setDrawerOpen(true);
                        setQty(1);
                        setValues({});
                    }
                },
            },
        );
    };

    return (
        <>
            <form
                id={formId}
                ref={formRef}
                onSubmit={submit}
                noValidate
                className="flex flex-col gap-6"
            >
                {fields.length > 0 && (
                    <fieldset className="flex flex-col gap-4">
                        <legend
                            className={cn(
                                'mb-2.5 text-sm',
                                onlyPalette && 'sr-only',
                            )}
                        >
                            {t('cart.personalization')}
                            {surcharge !== null && surcharge > 0 && (
                                <span className="text-muted-foreground">
                                    {' '}
                                    ·{' '}
                                    {t('cart.surcharge', {
                                        price: price(surcharge),
                                    })}
                                </span>
                            )}
                        </legend>
                        <PersonalizationInputs
                            fields={fields}
                            values={values}
                            onChange={changeValues}
                            errors={errors}
                            idPrefix={id('p')}
                        />
                        {hasText && (
                            <p className="text-xs text-muted-foreground">
                                {t('checkout.check_personalization')}
                            </p>
                        )}
                    </fieldset>
                )}

                <div className="flex flex-col gap-3">
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <span className="text-sm" aria-hidden="true">
                            {t('cart.quantity')}
                        </span>
                        <QuantityStepper
                            value={quantity}
                            max={max}
                            onChange={setQty}
                            disabled={busy}
                            label={t('cart.quantity')}
                            className="h-12"
                        />
                        {variant.buy.mode === 'in_stock' &&
                            variant.buy.maxQty !== null &&
                            variant.buy.maxQty < limit && (
                                <span className="text-sm text-muted-foreground">
                                    {t('cart.only_left', {
                                        count: variant.buy.maxQty,
                                    })}
                                </span>
                            )}
                    </div>
                    {/* Sempre no DOM (vazio, fora do fluxo) para o leitor
                        de ecrã anunciar quando aparece. */}
                    <p
                        aria-live="polite"
                        className={cn(
                            'text-sm text-muted-foreground',
                            !beyondReady && !leadForQty && 'sr-only',
                        )}
                    >
                        {beyondReady &&
                            t.choice('cart.beyond_ready', variant.buy.ready)}
                        {beyondReady &&
                            beyondLead &&
                            ` ${t('detail.lead.made_to_order', {
                                min: beyondLead[0],
                                max: beyondLead[1],
                            })}.`}
                        {leadForQty &&
                            `${t.choice('detail.lead.for_quantity', quantity, {
                                qty: quantity,
                                min: leadForQty[0],
                                max: leadForQty[1],
                            })}.`}
                    </p>
                    <InputError message={errors.qty} />

                    <Button
                        type="submit"
                        size="lg"
                        className="h-12 w-full text-base"
                        disabled={busy}
                    >
                        {busy ? (
                            <Spinner aria-hidden="true" />
                        ) : (
                            <ShoppingBag aria-hidden="true" />
                        )}
                        {busy
                            ? t('cart.adding')
                            : `${t('cart.add')}${totalLabel}`}
                    </Button>
                    <InputError message={errors.variant_id ?? errors.cart} />
                </div>
            </form>

            {/* Telemóvel: o preço e o "Adicionar" ficam sempre à mão. O
                botão submete o mesmo formulário (atributo `form`). */}
            <div className="fixed inset-x-0 bottom-0 z-30 flex items-center gap-3 border-t border-border/60 bg-background/95 px-4 py-3 backdrop-blur md:hidden">
                {barInfo}
                <Button type="submit" form={formId} disabled={busy}>
                    {busy ? (
                        <Spinner aria-hidden="true" />
                    ) : (
                        <ShoppingBag aria-hidden="true" />
                    )}
                    {t('cart.add_short')}
                    {totalLabel}
                </Button>
            </div>

            <CartDrawer
                open={drawerOpen}
                onOpenChange={setDrawerOpen}
                cart={cart}
                onCart={setCart}
            />
        </>
    );
}
