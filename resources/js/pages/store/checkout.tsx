import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Lock, Tag, X } from 'lucide-react';
import type { ComponentProps, FormEvent } from 'react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { CartGift } from '@/components/store/cart-gift';
import { CartTotals } from '@/components/store/cart-totals';
import { ShippingAbroadForm } from '@/components/store/shipping-abroad-form';
import type { Country } from '@/components/store/shipping-abroad-form';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { coversPostalCode } from '@/lib/hand-delivery';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { usePrice } from '@/lib/money';
import { cn } from '@/lib/utils';
import type {
    CartData,
    CartLine,
    CheckoutFormData,
    ContactPreference,
    HandDeliveryData,
} from '@/types/shop';

type Field = Exclude<
    keyof CheckoutFormData,
    | 'expected_total_cents'
    | 'expected_gift_variant_id'
    | 'delivery'
    | 'contact_preference'
>;

/** Só para decidir quando vale a pena confirmar o código; quem valida é o servidor. */
const LOOKS_LIKE_EMAIL = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;

const fieldId = (name: Field) => `checkout-${name}`;

const PROMO_ERROR_ID = 'checkout-promo-error';
const PAY_ERROR_ID = 'checkout-pay-error';
const DELIVERY_ERROR_ID = 'checkout-delivery-error';
const HAND_MINIMUM_ID = 'checkout-hand-minimum';

const CONTACT_OPTIONS: ContactPreference[] = ['phone', 'whatsapp', 'email'];

/**
 * Onde aparece cada erro, pela ordem da página: o primeiro que vier recebe o
 * foco e é trazido à vista — no telemóvel o "Pagar" da barra fica longe dele.
 */
const ERROR_TARGETS: [string, string][] = [
    ['name', fieldId('name')],
    ['email', fieldId('email')],
    ['phone', fieldId('phone')],
    ['nif', fieldId('nif')],
    ['line1', fieldId('line1')],
    ['line2', fieldId('line2')],
    ['postal_code', fieldId('postal_code')],
    ['city', fieldId('city')],
    // Sem a escolha de entrega na página (a mão desapareceu ao recarregar),
    // o erro dela aparece junto do "Pagar": ver o `useEffect` do foco.
    ['delivery', DELIVERY_ERROR_ID],
    ['contact_preference', DELIVERY_ERROR_ID],
    ['promo_code', PROMO_ERROR_ID],
    ['terms', fieldId('terms')],
    ['cart', PAY_ERROR_ID],
    ['payment', PAY_ERROR_ID],
    ['expected_total_cents', PAY_ERROR_ID],
];

/** Um campo de texto com rótulo, ajuda e erro, ligados por aria-describedby. */
function TextField({
    name,
    label,
    help,
    optional = false,
    error,
    className,
    ...input
}: {
    name: Field;
    label: string;
    help?: string;
    optional?: boolean;
    error?: string;
    className?: string;
} & Omit<ComponentProps<typeof Input>, 'id' | 'name' | 'className'>) {
    const t = useT();
    const id = fieldId(name);
    const describedBy =
        [help && `${id}-help`, error && `${id}-error`]
            .filter(Boolean)
            .join(' ') || undefined;

    return (
        <div className={cn('grid content-start gap-1.5', className)}>
            <Label htmlFor={id}>
                {label}
                {optional && (
                    <span className="font-normal text-muted-foreground">
                        {' '}
                        ({t('form.optional')})
                    </span>
                )}
            </Label>
            <Input
                id={id}
                name={name}
                required={!optional}
                aria-invalid={error ? true : undefined}
                aria-describedby={describedBy}
                className="h-11"
                {...input}
            />
            {help && (
                <p id={`${id}-help`} className="text-xs text-muted-foreground">
                    {help}
                </p>
            )}
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

/** Uma linha do resumo: só para ler, as mudanças fazem-se no carrinho. */
function SummaryLine({ line }: { line: CartLine }) {
    const price = usePrice();
    const t = useT();

    return (
        <li className="flex gap-3 py-3">
            <span className="relative shrink-0">
                {line.image ? (
                    <img
                        src={line.image}
                        alt=""
                        loading="lazy"
                        className="size-14 rounded-md bg-muted object-cover"
                    />
                ) : (
                    <span className="block size-14 rounded-md bg-muted" />
                )}
                <span className="absolute -top-1.5 -right-1.5 flex size-5 items-center justify-center rounded-full bg-foreground text-[11px] font-semibold text-background tabular-nums">
                    {line.qty}
                </span>
            </span>
            <div className="min-w-0 flex-1 text-sm">
                <p className="font-medium">
                    <span className="sr-only">{line.qty} × </span>
                    {line.name}
                </p>
                {line.label && (
                    <p className="text-muted-foreground">{line.label}</p>
                )}
                {line.personalization.map((field) => (
                    <p
                        key={field.label}
                        className="break-words text-muted-foreground"
                    >
                        {field.label}:{' '}
                        <span className="text-foreground">{field.value}</span>
                    </p>
                ))}
            </div>
            <p className="shrink-0 text-sm font-medium">
                {line.isGift ? t('cart.gift.free') : price(line.lineCents)}
            </p>
        </li>
    );
}

/**
 * A forma de entrega, só para quem mora numa zona de entrega em mão: a mão
 * vem marcada, o contacto é obrigatório e não vem marcado. O servidor
 * volta a decidir tudo no "Pagar".
 */
function DeliveryChoice({
    handDelivery,
    delivery,
    contact,
    error,
    handTooLow,
    postShippingCents,
    onDelivery,
    onContact,
}: {
    handDelivery: NonNullable<HandDeliveryData>;
    delivery: 'post' | 'hand';
    contact: ContactPreference | '';
    error?: string;
    /** Sem portes, o total ficava abaixo do mínimo do Stripe: só o correio. */
    handTooLow: boolean;
    /** Os portes do correio para este carrinho (0 = já grátis). */
    postShippingCents: number;
    onDelivery: (value: 'post' | 'hand') => void;
    onContact: (value: ContactPreference) => void;
}) {
    const t = useT();
    const price = usePrice();
    const hand = delivery === 'hand';

    return (
        <fieldset
            className="flex flex-col gap-4"
            aria-describedby={error ? DELIVERY_ERROR_ID : undefined}
        >
            <legend className="mb-4 text-lg font-semibold">
                {t('checkout.delivery.title')}
            </legend>
            <label className="flex items-start gap-3 text-sm">
                <input
                    type="radio"
                    name="delivery"
                    value="hand"
                    checked={hand}
                    disabled={handTooLow}
                    aria-describedby={handTooLow ? HAND_MINIMUM_ID : undefined}
                    onChange={() => onDelivery('hand')}
                    className="mt-0.5 size-4 accent-primary"
                />
                <span className="grid gap-1">
                    <span
                        className={cn(
                            'font-medium',
                            handTooLow && 'text-muted-foreground',
                        )}
                    >
                        {t('checkout.delivery.hand')}
                    </span>
                    {handTooLow && (
                        <span
                            id={HAND_MINIMUM_ID}
                            className="text-muted-foreground"
                        >
                            {t('cart.below_minimum')}
                        </span>
                    )}
                    {hand && (
                        <>
                            <span className="text-muted-foreground">
                                {t('checkout.delivery.hand_when')}
                            </span>
                            <span className="text-muted-foreground">
                                {t('checkout.delivery.hand_fallback', {
                                    amount: price(handDelivery.shippingCents),
                                })}
                            </span>
                        </>
                    )}
                </span>
            </label>
            {hand && (
                <fieldset className="ml-7 flex flex-col gap-2">
                    <legend className="mb-1 text-sm font-medium">
                        {t('checkout.delivery.contact_question')}
                    </legend>
                    {CONTACT_OPTIONS.map((option) => (
                        <label
                            key={option}
                            className="flex items-center gap-2 text-sm"
                        >
                            <input
                                type="radio"
                                name="contact_preference"
                                value={option}
                                checked={contact === option}
                                onChange={() => onContact(option)}
                                className="size-4 accent-primary"
                            />
                            {t(`checkout.delivery.contact.${option}`)}
                        </label>
                    ))}
                </fieldset>
            )}
            <label className="flex items-start gap-3 text-sm">
                <input
                    type="radio"
                    name="delivery"
                    value="post"
                    checked={!hand}
                    onChange={() => onDelivery('post')}
                    className="mt-0.5 size-4 accent-primary"
                />
                <span className="font-medium">
                    {postShippingCents === 0
                        ? t('checkout.delivery.post_free')
                        : t('checkout.delivery.post_paid', {
                              amount: price(postShippingCents),
                              threshold: price(handDelivery.freeAboveCents),
                          })}
                </span>
            </label>
            <InputError
                id={DELIVERY_ERROR_ID}
                role="alert"
                tabIndex={-1}
                message={error}
            />
        </fieldset>
    );
}

/**
 * O /finalizar: os dados de quem compra à esquerda e o resumo à direita (no
 * telemóvel, um a seguir ao outro, com o total e o "Pagar" sempre à mão numa
 * barra em baixo). O "Pagar" envia o total que o cliente está a ver; se as
 * contas do servidor derem outro, nada se cobra e a página volta com o novo.
 *
 * Um código pessoal só se confirma com o email: quando o carrinho traz um à
 * espera e o email parece certo, a página pergunta ao servidor (sem gravar
 * nada) ao sair do campo, ou no "Pagar" se o campo nunca perdeu o foco
 * (preenchimento automático, Enter) — e só paga depois, com o total novo. O
 * resumo passa a ser o que o servidor devolve; quando o "Pagar" volta com as
 * contas mudadas, também.
 */
export default function CheckoutPage({
    cart,
    customer,
    account,
    marketing_opt_out,
    multibanco_notice,
    countries,
    handDelivery,
}: {
    cart: CartData;
    /** Os dados da conta, ou do último "Pagar" ainda em aberto (voltou do Stripe), ou null. */
    customer: Omit<
        CheckoutFormData,
        'terms' | 'expected_total_cents' | 'marketing_opt_out'
    > | null;
    /** Com sessão de cliente: o email é o da conta e não se edita. */
    account: { email: string } | null;
    /** A recusa de ofertas da conta; sem conta, desmarcada. */
    marketing_opt_out: boolean;
    /** Porque o Multibanco não vai aparecer no Stripe, ou null se aparece. */
    multibanco_notice: string | null;
    /** Os países do "Moras fora de Portugal?", já na língua da página. */
    countries: Country[];
    /** Entrega em mão em Gaia, ou null se está desligada. */
    handDelivery: HandDeliveryData;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const price = usePrice();

    // O carrinho feito conta com o email, e o email com que se fez.
    const [confirmed, setConfirmed] = useState<{
        email: string;
        cart: CartData;
    } | null>(null);
    const [checking, setChecking] = useState(false);
    const [removing, setRemoving] = useState(false);
    // "Moras fora de Portugal?": o pedido de envio toma o lugar do formulário
    // da compra (um formulário não pode estar dentro de outro). Cancelar
    // volta a ele com tudo o que já estava escrito.
    const [abroad, setAbroad] = useState(false);
    // O "Pagar" foi aceite e o browser está a caminho do Stripe: o Inertia
    // dá o pedido por acabado antes de a página sair, e um segundo clique
    // expirava a sessão que se está a abrir. Nada volta a ligar-se.
    const [leaving, setLeaving] = useState(false);
    // Os mesmos dois estados, mas já certos no próprio clique (o estado do
    // React só muda no render seguinte): um duplo clique não manda dois.
    const confirming = useRef(false);
    const paying = useRef(false);
    // O "Pagar" que espera pela confirmação do código.
    const afterConfirm = useRef<((answer: CartData | null) => void) | null>(
        null,
    );
    // O erro a trazer à vista depois de a página o mostrar.
    const focusNext = useRef<string | null>(null);

    useEffect(() => {
        if (focusNext.current === null) {
            return;
        }

        // O erro da entrega sem a escolha na página mostra-se no "Pagar".
        const target =
            document.getElementById(focusNext.current) ??
            (focusNext.current === DELIVERY_ERROR_ID
                ? document.getElementById(PAY_ERROR_ID)
                : null);
        focusNext.current = null;
        target?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        target?.focus({ preventScroll: true });
    });

    const { data, setData, post, processing, errors, transform, setError } =
        useForm<CheckoutFormData>({
            name: customer?.name ?? '',
            email: customer?.email ?? '',
            phone: customer?.phone ?? '',
            nif: customer?.nif ?? '',
            line1: customer?.line1 ?? '',
            line2: customer?.line2 ?? '',
            postal_code: customer?.postal_code ?? '',
            city: customer?.city ?? '',
            marketing_opt_out,
            // Os termos aceitam-se de cada vez: nunca vêm marcados.
            terms: false,
            expected_total_cents: cart.totalCents,
            expected_gift_variant_id: cart.gift?.line?.variantId ?? 0,
            // Numa zona de entrega em mão, a mão vem marcada.
            delivery:
                handDelivery &&
                coversPostalCode(
                    customer?.postal_code ?? '',
                    handDelivery.postalCodes,
                )
                    ? 'hand'
                    : 'post',
            contact_preference: '',
        });

    // A escolha só existe com o código postal dentro da zona. Ao entrar na
    // zona a mão vem marcada; ao sair, volta ao correio e esquece o contacto.
    const covered =
        handDelivery !== null &&
        coversPostalCode(data.postal_code, handDelivery.postalCodes);
    const wasCovered = useRef(covered);

    useEffect(() => {
        if (covered === wasCovered.current) {
            return;
        }

        wasCovered.current = covered;
        setData((form) => ({
            ...form,
            delivery: covered ? 'hand' : 'post',
            contact_preference: '',
        }));
    }, [covered, setData]);

    const email = data.email.trim();
    const waitsForEmail = cart.promo?.status === 'pending_email';
    // A confirmação só vale para o email com que foi feita.
    const summary =
        confirmed && confirmed.email === email ? confirmed.cart : cart;

    // Com a mão, o servidor recebe o total sem portes: os dois valores
    // diferem exatamente nos portes. Um código que deixe esse total abaixo
    // do mínimo do Stripe tira a mão (pelo correio ainda se cobra); o
    // servidor recusa o mesmo, no campo da entrega.
    const handBlocked =
        handDelivery !== null &&
        summary.lines.length > 0 &&
        summary.totalCents - summary.shippingCents < handDelivery.minimumCents;
    const hand = covered && data.delivery === 'hand' && !handBlocked;

    const quote = (shown: CartData): CartData =>
        hand
            ? {
                  ...shown,
                  shippingCents: 0,
                  freeShippingLeftCents: 0,
                  totalCents: shown.totalCents - shown.shippingCents,
              }
            : shown;

    const busy = processing || checking || leaving;
    const needsConfirmation =
        waitsForEmail &&
        LOOKS_LIKE_EMAIL.test(email) &&
        confirmed?.email !== email;

    const confirmCode = () => {
        if (!needsConfirmation || confirming.current) {
            return;
        }

        const asked = email;
        let answer: CartData | null = null;
        confirming.current = true;

        router.post(
            url('/finalizar/codigo'),
            { email: asked },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setChecking(true),
                onSuccess: (page) => {
                    const flash = page.flash as { cart?: CartData };

                    if (flash.cart) {
                        answer = flash.cart;
                        setConfirmed({ email: asked, cart: flash.cart });
                    }
                },
                onFinish: () => {
                    confirming.current = false;
                    setChecking(false);

                    const next = afterConfirm.current;
                    afterConfirm.current = null;
                    next?.(answer);
                },
            },
        );
    };

    const showFirstError = (errors: Record<string, string>) => {
        focusNext.current =
            ERROR_TARGETS.find(([key]) => errors[key])?.[1] ?? null;
    };

    const stopPaying = () => {
        paying.current = false;
        setLeaving(false);
    };

    // Vai o total e o brinde que o resumo mostrava: o brinde não mexe no
    // total, por isso o servidor confere-o à parte (0 = nenhum).
    const pay = (shown: CartData) => {
        paying.current = true;
        transform((form) => ({
            ...form,
            // Vai a entrega que a página mostra, não a que ficou no
            // formulário: com a mão tirada pelo mínimo do Stripe, o
            // formulário ainda diz "hand" e o resumo já é o do correio.
            delivery: hand ? 'hand' : 'post',
            // O contacto só vai com a mão; o servidor não o quer no correio.
            contact_preference: hand ? form.contact_preference : '',
            expected_total_cents: quote(shown).totalCents,
            expected_gift_variant_id: shown.gift?.line?.variantId ?? 0,
        }));
        post(url('/finalizar/pagar'), {
            preserveScroll: true,
            onStart: () => setLeaving(true),
            // As contas mudaram: o servidor manda-as feitas com este email, e
            // o resumo (e o próximo "Pagar") passa a ser esse.
            onFlash: (flash) => {
                const changed = (flash as { cart?: CartData }).cart;

                if (changed) {
                    setConfirmed({ email, cart: changed });
                }
            },
            onError: (errors) => {
                stopPaying();
                showFirstError(errors);
            },
            // O pedido falhou sem resposta de validação: também não se saiu.
            onHttpException: stopPaying,
            onNetworkError: stopPaying,
        });
    };

    // Depois da confirmação: paga com o total novo se o código ficou
    // aplicado; se foi recusado, para e mostra porquê. Sem resposta (o
    // servidor recusou o email), paga e deixa o servidor dizer o que falta.
    const payAfterConfirm = (answer: CartData | null) => {
        if (answer && answer.promo?.status !== 'applied') {
            focusNext.current = PROMO_ERROR_ID;

            return;
        }

        pay(answer ?? cart);
    };

    const removeCode = () => {
        router.delete(url('/carrinho/codigo/remover'), {
            preserveScroll: true,
            onStart: () => setRemoving(true),
            onFinish: () => setRemoving(false),
            onSuccess: () => setConfirmed(null),
        });
    };

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (paying.current) {
            return;
        }

        // Com a mão, o contacto é obrigatório; o servidor recusa o mesmo.
        if (hand && data.contact_preference === '') {
            setError(
                'contact_preference',
                t('checkout.delivery.contact_required'),
            );
            focusNext.current = DELIVERY_ERROR_ID;

            return;
        }

        // A confirmação já vai a caminho (o clique tirou o foco ao email) ou
        // ainda falta: o "Pagar" segue quando ela voltar.
        if (confirming.current || needsConfirmation) {
            afterConfirm.current = payAfterConfirm;
            confirmCode();

            return;
        }

        pay(summary);
    };

    // Os erros que não são de um campo: o carrinho, o código, o Stripe.
    const otherErrors = errors as Record<string, string | undefined>;
    const payLabel = t('checkout.pay', {
        amount: price(quote(summary).totalCents),
    });
    // O erro da entrega vive na escolha; se ela já não está na página (a mão
    // foi desligada ou deixou de cobrir este código), mostra-se aqui, para
    // o total com portes nunca subir sem uma palavra.
    const payError =
        otherErrors.cart ??
        otherErrors.payment ??
        otherErrors.expected_total_cents ??
        (covered ? undefined : otherErrors.delivery);

    const payButton = (className?: string) => (
        <Button
            type="submit"
            size="lg"
            disabled={busy}
            aria-describedby="checkout-secure"
            className={cn('h-12 text-base', className)}
        >
            {processing || leaving ? (
                <>
                    <Spinner aria-hidden="true" />
                    {t('checkout.paying')}
                </>
            ) : (
                <>
                    <Lock aria-hidden="true" />
                    {payLabel}
                </>
            )}
        </Button>
    );

    if (abroad) {
        return (
            <>
                <Head title={t('checkout.abroad.title')} />
                <div className="mx-auto w-full max-w-2xl px-4 pt-8 pb-16 md:pt-12">
                    <ShippingAbroadForm
                        countries={countries}
                        initial={{
                            name: data.name,
                            email: data.email,
                            phone: data.phone,
                            line1: data.line1,
                            line2: data.line2,
                            city: data.city,
                        }}
                        onCancel={() => setAbroad(false)}
                    />
                </div>
            </>
        );
    }

    return (
        <>
            {/* O noindex vem do servidor (Seo), no HTML da primeira carga. */}
            <Head title={t('checkout.title')} />

            <form
                onSubmit={submit}
                noValidate
                className="mx-auto w-full max-w-6xl px-4 pt-8 pb-32 md:pt-12 md:pb-16"
            >
                <div className="mb-6 flex flex-wrap items-baseline justify-between gap-x-4 gap-y-2 md:mb-8">
                    <h1 className="text-2xl font-semibold tracking-tight md:text-3xl">
                        {t('checkout.title')}
                    </h1>
                    <Link
                        href={url('/carrinho')}
                        className="inline-flex items-center gap-1.5 text-sm text-muted-foreground underline-offset-4 hover:text-foreground hover:underline"
                    >
                        <ArrowLeft aria-hidden="true" className="size-4" />
                        {t('checkout.back')}
                    </Link>
                    {/* Só sem sessão: volta-se aqui depois de entrar. */}
                    {account === null && (
                        <p className="basis-full text-sm text-muted-foreground">
                            {t('checkout.have_account')}{' '}
                            <Link
                                href={`${url('/entrar')}?voltar=${encodeURIComponent(url('/finalizar'))}`}
                                className="font-medium text-foreground underline underline-offset-4"
                            >
                                {t('account.enter')}
                            </Link>
                        </p>
                    )}
                </div>

                <div className="grid gap-8 md:grid-cols-[minmax(0,1fr)_340px] lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-12">
                    <div className="flex min-w-0 flex-col gap-8">
                        {/* Em todas as línguas: quem compra em português também pode morar fora. */}
                        <div className="flex flex-col items-start gap-1 rounded-lg border border-border/60 bg-muted/50 px-4 py-3 text-sm">
                            <p>{t('checkout.portugal_only')}</p>
                            <button
                                type="button"
                                className="text-left font-medium underline underline-offset-4"
                                onClick={() => {
                                    setAbroad(true);
                                    window.scrollTo({ top: 0 });
                                }}
                            >
                                {t('checkout.abroad.open')}
                            </button>
                        </div>

                        <fieldset className="flex flex-col gap-4">
                            <legend className="mb-4 text-lg font-semibold">
                                {t('checkout.details')}
                            </legend>
                            <TextField
                                name="name"
                                label={t('checkout.name')}
                                autoComplete="name"
                                maxLength={120}
                                value={data.name}
                                error={errors.name}
                                onChange={(event) =>
                                    setData('name', event.target.value)
                                }
                            />
                            <TextField
                                name="email"
                                label={t('checkout.email')}
                                help={t('checkout.email_help')}
                                type="email"
                                inputMode="email"
                                autoComplete="email"
                                autoCapitalize="none"
                                spellCheck={false}
                                maxLength={255}
                                value={data.email}
                                readOnly={account !== null}
                                error={errors.email}
                                onChange={(event) =>
                                    setData('email', event.target.value)
                                }
                                onBlur={confirmCode}
                            />
                            {account && (
                                <p className="-mt-2 text-sm text-muted-foreground">
                                    {t('checkout.not_you')}{' '}
                                    <button
                                        type="button"
                                        className="font-medium text-foreground underline underline-offset-4"
                                        onClick={() =>
                                            router.post(url('/conta/sair'))
                                        }
                                    >
                                        {t('checkout.sign_out')}
                                    </button>
                                </p>
                            )}
                            <div className="grid gap-4 sm:grid-cols-2">
                                <TextField
                                    name="phone"
                                    label={t('checkout.phone')}
                                    help={t('checkout.phone_help')}
                                    type="tel"
                                    inputMode="tel"
                                    autoComplete="tel"
                                    maxLength={30}
                                    value={data.phone}
                                    error={errors.phone}
                                    onChange={(event) =>
                                        setData('phone', event.target.value)
                                    }
                                />
                                <TextField
                                    name="nif"
                                    label={t('checkout.nif')}
                                    help={t('checkout.nif_help')}
                                    optional
                                    inputMode="numeric"
                                    autoComplete="off"
                                    maxLength={11}
                                    value={data.nif}
                                    error={errors.nif}
                                    onChange={(event) =>
                                        setData('nif', event.target.value)
                                    }
                                />
                            </div>
                        </fieldset>

                        <fieldset className="flex flex-col gap-4">
                            <legend className="mb-4 text-lg font-semibold">
                                {t('checkout.address')}
                            </legend>
                            <TextField
                                name="line1"
                                label={t('checkout.line1')}
                                autoComplete="address-line1"
                                maxLength={120}
                                value={data.line1}
                                error={errors.line1}
                                onChange={(event) =>
                                    setData('line1', event.target.value)
                                }
                            />
                            <TextField
                                name="line2"
                                label={t('checkout.line2')}
                                optional
                                autoComplete="address-line2"
                                maxLength={120}
                                value={data.line2}
                                error={errors.line2}
                                onChange={(event) =>
                                    setData('line2', event.target.value)
                                }
                            />
                            <div className="grid gap-4 sm:grid-cols-[minmax(0,10rem)_minmax(0,1fr)]">
                                <TextField
                                    name="postal_code"
                                    label={t('checkout.postal_code')}
                                    help={t('checkout.postal_code_help')}
                                    inputMode="numeric"
                                    autoComplete="postal-code"
                                    maxLength={8}
                                    value={data.postal_code}
                                    error={errors.postal_code}
                                    onChange={(event) =>
                                        setData(
                                            'postal_code',
                                            event.target.value,
                                        )
                                    }
                                />
                                <TextField
                                    name="city"
                                    label={t('checkout.city')}
                                    autoComplete="address-level2"
                                    maxLength={80}
                                    value={data.city}
                                    error={errors.city}
                                    onChange={(event) =>
                                        setData('city', event.target.value)
                                    }
                                />
                            </div>
                            <div className="grid gap-1.5">
                                <p className="text-sm font-medium">
                                    {t('checkout.country')}
                                </p>
                                <p className="flex h-11 items-center rounded-md border border-border/60 bg-muted/50 px-3 text-sm">
                                    {t('checkout.portugal')}
                                </p>
                            </div>
                        </fieldset>

                        {handDelivery !== null && covered && (
                            <DeliveryChoice
                                handDelivery={handDelivery}
                                delivery={hand ? 'hand' : 'post'}
                                contact={data.contact_preference}
                                error={
                                    otherErrors.delivery ??
                                    otherErrors.contact_preference
                                }
                                handTooLow={handBlocked}
                                postShippingCents={summary.shippingCents}
                                onDelivery={(value) =>
                                    setData((form) => ({
                                        ...form,
                                        delivery: value,
                                        contact_preference: '',
                                    }))
                                }
                                onContact={(value) =>
                                    setData('contact_preference', value)
                                }
                            />
                        )}
                    </div>

                    <aside
                        aria-label={t('cart.summary')}
                        className="flex flex-col gap-6 self-start rounded-xl border border-border/60 bg-card p-5 text-card-foreground md:sticky md:top-24 md:p-6"
                    >
                        <h2 className="text-lg font-semibold">
                            {t('cart.summary')}
                        </h2>

                        <ul className="-my-3 flex flex-col divide-y divide-border">
                            {summary.lines.map((line) => (
                                <SummaryLine key={line.id} line={line} />
                            ))}
                            {summary.gift?.line && (
                                <SummaryLine
                                    key="gift"
                                    line={summary.gift.line}
                                />
                            )}
                        </ul>

                        {/* Com o email, um código pessoal pode mudar o escalão: a escolha faz-se aqui. */}
                        {summary.gift &&
                            (summary.gift.needsChoice ||
                                summary.gift.options.length > 1) && (
                                <CartGift
                                    key={`${summary.gift.tierMinCents}-${summary.gift.chosenVariantId}`}
                                    gift={summary.gift}
                                    email={email}
                                    onCart={(changed) =>
                                        setConfirmed({ email, cart: changed })
                                    }
                                />
                            )}

                        {summary.promo && (
                            <div className="flex flex-col gap-2 border-t border-border pt-4 text-sm">
                                <div className="flex items-center justify-between gap-3">
                                    <p className="flex min-w-0 items-center gap-2">
                                        <Tag
                                            aria-hidden="true"
                                            className="size-4 shrink-0 text-muted-foreground"
                                        />
                                        <span className="truncate font-medium">
                                            {summary.promo.status === 'applied'
                                                ? t('cart.code.applied', {
                                                      code: summary.promo.code,
                                                  })
                                                : summary.promo.code}
                                        </span>
                                    </p>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        disabled={removing || busy}
                                        onClick={removeCode}
                                    >
                                        {removing ? (
                                            <Spinner aria-hidden="true" />
                                        ) : (
                                            <X aria-hidden="true" />
                                        )}
                                        {t('cart.code.remove')}
                                    </Button>
                                </div>
                                {summary.promo.status === 'pending_email' && (
                                    <p
                                        className="text-muted-foreground"
                                        aria-live="polite"
                                    >
                                        {checking
                                            ? t('checkout.checking_code')
                                            : t('checkout.code_pending')}
                                    </p>
                                )}
                                {summary.promo.status === 'refused' &&
                                summary.promo.message ? (
                                    <p
                                        id={PROMO_ERROR_ID}
                                        role="alert"
                                        tabIndex={-1}
                                        className="text-destructive"
                                    >
                                        {summary.promo.message}
                                    </p>
                                ) : (
                                    <InputError
                                        id={PROMO_ERROR_ID}
                                        role="alert"
                                        tabIndex={-1}
                                        message={otherErrors.promo_code}
                                    />
                                )}
                            </div>
                        )}

                        <CartTotals cart={quote(summary)} handDelivery={hand} />

                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="checkout-marketing-opt-out"
                                checked={data.marketing_opt_out}
                                onCheckedChange={(checked) =>
                                    setData(
                                        'marketing_opt_out',
                                        checked === true,
                                    )
                                }
                                className="mt-0.5"
                            />
                            <Label
                                htmlFor="checkout-marketing-opt-out"
                                className="text-sm leading-relaxed font-normal"
                            >
                                {t('checkout.marketing_opt_out')}
                            </Label>
                        </div>

                        <div className="flex flex-col gap-1.5">
                            <div className="flex items-start gap-3">
                                <Checkbox
                                    id={fieldId('terms')}
                                    checked={data.terms}
                                    onCheckedChange={(checked) =>
                                        setData('terms', checked === true)
                                    }
                                    aria-invalid={
                                        errors.terms ? true : undefined
                                    }
                                    aria-describedby={
                                        errors.terms
                                            ? `${fieldId('terms')}-error`
                                            : undefined
                                    }
                                    className="mt-0.5"
                                />
                                <Label
                                    htmlFor={fieldId('terms')}
                                    className="block text-sm leading-snug font-normal"
                                >
                                    {t('checkout.terms_before')}
                                    <a
                                        href={url('/termos')}
                                        target="_blank"
                                        rel="noopener"
                                        className="font-medium underline underline-offset-4"
                                    >
                                        {t('checkout.terms_link')}
                                        <span className="sr-only">
                                            {' '}
                                            {t('checkout.new_tab')}
                                        </span>
                                    </a>
                                    {t('checkout.terms_middle')}
                                    <a
                                        href={url('/envios-e-devolucoes')}
                                        target="_blank"
                                        rel="noopener"
                                        className="font-medium underline underline-offset-4"
                                    >
                                        {t('checkout.shipping_link')}
                                        <span className="sr-only">
                                            {' '}
                                            {t('checkout.new_tab')}
                                        </span>
                                    </a>
                                    {t('checkout.privacy_middle')}
                                    <a
                                        href={url('/privacidade')}
                                        target="_blank"
                                        rel="noopener"
                                        className="font-medium underline underline-offset-4"
                                    >
                                        {t('checkout.privacy_link')}
                                        <span className="sr-only">
                                            {' '}
                                            {t('checkout.new_tab')}
                                        </span>
                                    </a>
                                    {t('checkout.terms_after')}
                                </Label>
                            </div>
                            <InputError
                                id={`${fieldId('terms')}-error`}
                                message={errors.terms}
                            />
                        </div>

                        <div className="flex flex-col gap-3">
                            <InputError
                                id={PAY_ERROR_ID}
                                role="alert"
                                tabIndex={-1}
                                message={payError}
                            />
                            {payButton('w-full')}
                            <p
                                id="checkout-secure"
                                className="text-center text-xs text-muted-foreground"
                            >
                                {t('checkout.secure')}
                                {multibanco_notice !== null && (
                                    <span className="mt-1 block">
                                        {multibanco_notice}
                                    </span>
                                )}
                            </p>
                        </div>
                    </aside>
                </div>

                {/* Telemóvel: o total e o "Pagar" sempre à mão. */}
                <div className="fixed inset-x-0 bottom-0 z-30 flex items-center gap-3 border-t border-border/60 bg-background/95 px-4 py-3 backdrop-blur md:hidden">
                    <div className="min-w-0 flex-1">
                        <p className="text-xs text-muted-foreground">
                            {t('cart.total')}
                        </p>
                        <p className="font-semibold">
                            {price(quote(summary).totalCents)}
                        </p>
                    </div>
                    {payButton('shrink-0')}
                </div>
            </form>
        </>
    );
}
