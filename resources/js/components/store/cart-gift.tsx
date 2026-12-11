import { router } from '@inertiajs/react';
import { Check, Gift } from 'lucide-react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { CartData, CartGift as CartGiftData } from '@/types/shop';

type Option = CartGiftData['options'][number];

/**
 * O brinde da campanha em vigor, quando o carrinho chega a um escalão: as
 * opções em cartões e, para a escolhida, os campos de personalização do
 * produto. O servidor confere a escolha contra o escalão de cada vez.
 */
type Props = {
    gift: CartGiftData;
    /** No checkout: o email escrito, porque um código pessoal muda o escalão. */
    email?: string;
    /** No checkout: o carrinho feito conta com esse email, depois de guardar. */
    onCart?: (cart: CartData) => void;
};

export function CartGift({ gift, email, onCart }: Props) {
    const t = useT();
    const url = useLocalizedUrl();
    const [selected, setSelected] = useState<number | null>(
        gift.chosenVariantId,
    );
    const [values, setValues] = useState<Record<string, string>>(
        () => gift.chosenPersonalization ?? {},
    );
    const [busy, setBusy] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});

    if (gift.tierMinCents === null || gift.options.length === 0) {
        return null;
    }

    const option = gift.options.find((o) => o.variantId === selected) ?? null;
    const fields = option?.personalization?.fields ?? [];

    const save = (chosen: Option, personalization: Record<string, string>) => {
        setBusy(true);
        router.post(
            url('/carrinho/brinde'),
            {
                variant_id: chosen.variantId,
                personalization,
                ...(email ? { email } : {}),
            },
            {
                preserveScroll: true,
                onStart: () => setErrors({}),
                onSuccess: (page) => {
                    const flash = page.flash as { cart?: CartData };

                    if (flash.cart) {
                        onCart?.(flash.cart);
                    }
                },
                onError: (e: Record<string, string>) => setErrors(e),
                onFinish: () => setBusy(false),
            },
        );
    };

    const pick = (chosen: Option) => {
        setSelected(chosen.variantId);
        setValues({});

        // Sem nada para preencher, escolher é guardar.
        if (!chosen.personalization) {
            save(chosen, {});
        }
    };

    return (
        <section
            aria-labelledby="cart-gift-title"
            className="flex flex-col gap-4 rounded-xl border border-border/60 bg-card p-5 text-card-foreground"
        >
            <h2
                id="cart-gift-title"
                className="flex items-center gap-2 text-lg font-semibold"
            >
                <Gift aria-hidden="true" className="size-5 text-primary" />
                {gift.options.length > 1 || gift.needsChoice
                    ? t('cart.gift.choose')
                    : t('cart.gift.title')}
            </h2>

            <ul className="grid gap-3 sm:grid-cols-2">
                {gift.options.map((o) => {
                    const isChosen = gift.chosenVariantId === o.variantId;
                    const isSelected = selected === o.variantId;

                    return (
                        <li key={o.variantId}>
                            <button
                                type="button"
                                aria-pressed={isSelected}
                                disabled={busy}
                                onClick={() => pick(o)}
                                className={cn(
                                    'flex w-full items-center gap-3 rounded-lg border p-3 text-left transition-colors',
                                    isSelected
                                        ? 'border-primary bg-primary/5'
                                        : 'border-border hover:border-foreground/30',
                                )}
                            >
                                {o.image ? (
                                    <img
                                        src={o.image}
                                        alt=""
                                        loading="lazy"
                                        className="size-14 shrink-0 rounded-md bg-muted object-cover"
                                    />
                                ) : (
                                    <span className="block size-14 shrink-0 rounded-md bg-muted" />
                                )}
                                <span className="min-w-0 flex-1 text-sm">
                                    <span className="block font-medium">
                                        {o.name}
                                    </span>
                                    {o.label && (
                                        <span className="block text-muted-foreground">
                                            {o.label}
                                        </span>
                                    )}
                                    <span className="mt-1 flex items-center gap-1 text-xs font-medium text-success-soft-foreground">
                                        {isChosen ? (
                                            <>
                                                <Check
                                                    aria-hidden="true"
                                                    className="size-3.5"
                                                />
                                                {t('cart.gift.chosen')}
                                            </>
                                        ) : (
                                            t('cart.gift.free')
                                        )}
                                    </span>
                                </span>
                            </button>
                        </li>
                    );
                })}
            </ul>

            {option && fields.length > 0 && (
                <form
                    noValidate
                    className="flex flex-col gap-4"
                    onSubmit={(event) => {
                        event.preventDefault();
                        save(option, values);
                    }}
                >
                    <fieldset className="flex flex-col gap-4">
                        <legend className="mb-2.5 text-sm">
                            {t('cart.personalization')}
                        </legend>
                        {fields.map((field) => {
                            const id = `cart-gift-${field.key}`;
                            const error =
                                errors[`personalization.${field.key}`];

                            return (
                                <div key={field.key} className="grid gap-1.5">
                                    <Label htmlFor={id}>
                                        {field.label}
                                        {field.required && (
                                            <span className="font-normal text-muted-foreground">
                                                {' '}
                                                ({t('cart.required')})
                                            </span>
                                        )}
                                    </Label>
                                    <Input
                                        id={id}
                                        type={
                                            field.type === 'number'
                                                ? 'number'
                                                : 'text'
                                        }
                                        required={field.required}
                                        maxLength={field.maxLength ?? undefined}
                                        aria-invalid={error ? true : undefined}
                                        className="h-11"
                                        value={values[field.key] ?? ''}
                                        onChange={(event) =>
                                            setValues({
                                                ...values,
                                                [field.key]: event.target.value,
                                            })
                                        }
                                    />
                                    <InputError message={error} />
                                </div>
                            );
                        })}
                    </fieldset>
                    <Button
                        type="submit"
                        disabled={busy}
                        className="self-start"
                    >
                        {busy && <Spinner aria-hidden="true" />}
                        {t('cart.gift.save')}
                    </Button>
                </form>
            )}

            <InputError message={errors.gift} />
        </section>
    );
}
