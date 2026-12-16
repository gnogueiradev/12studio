import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeft, ArrowRight, Lock, Tag, X } from 'lucide-react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { CartGift } from '@/components/store/cart-gift';
import { CartTotals } from '@/components/store/cart-totals';
import { CheckoutSteps } from '@/components/store/checkout-steps';
import type { CheckoutStep } from '@/components/store/checkout-steps';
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
    CheckoutEmailPayload,
    CheckoutFormData,
    CheckoutReminder,
    ContactPreference,
    HandDeliveryData,
    ReminderMode,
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

/** As mesmas regras do StartCheckoutRequest, para o "Continuar" do 2.º passo. */
const PHONE = /^\+?[0-9\s()-]{6,}$/;
const POSTAL_CODE = /^\d{4}-\d{3}$/;

const PROMO_ERROR_ID = 'checkout-promo-error';
const PAY_ERROR_ID = 'checkout-pay-error';
const DELIVERY_ERROR_ID = 'checkout-delivery-error';
const HAND_MINIMUM_ID = 'checkout-hand-minimum';
const STEP_HEADING_ID = 'checkout-step-heading';
const REMINDER_ID = 'checkout-reminder';
const CONTACT_ERROR_ID = 'checkout-contact-error';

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

/** Os campos do 2.º passo: um erro do "Pagar" num deles leva de volta lá. */
const DELIVERY_FIELDS = [
    'name',
    'phone',
    'nif',
    'line1',
    'line2',
    'postal_code',
    'city',
    'delivery',
    'contact_preference',
] as const;

/** O `?passo=N` de um URL, ou null se não traz um passo válido. */
function stepIn(href: string): CheckoutStep | null {
    const asked = Number(
        new URL(href, 'http://localhost').searchParams.get('passo'),
    );

    return asked === 1 || asked === 2 || asked === 3 ? asked : null;
}

/** O NIF como o StartCheckoutRequest::validNif: 9 dígitos, o último de controlo. */
function validNif(nif: string): boolean {
    if (!/^\d{9}$/.test(nif)) {
        return false;
    }

    const sum = [...nif.slice(0, 8)].reduce(
        (total, digit, index) => total + Number(digit) * (9 - index),
        0,
    );
    const rest = sum % 11;

    return Number(nif[8]) === (rest < 2 ? 0 : 11 - rest);
}

type Confirmed = { email: string; cart: CartData };

/**
 * O que já se escreveu no /finalizar, fora do componente. O "Voltar" e o
 * "Avançar" do browser entre passos fazem o Inertia montar a página de novo
 * a partir do histórico, e o estado do React perdia-se. Vive só na memória
 * desta aba (recarregar, ou sair para o Stripe, apaga-o) e só vale para o
 * mesmo carrinho e a mesma conta. Não é o `useRemember` do Inertia: esse
 * guarda uma cópia por entrada do histórico, e o que se escreveu depois de
 * "Voltar" perdia-se no "Continuar" seguinte.
 */
type CheckoutDraft = {
    key: string;
    data: CheckoutFormData;
    reached: CheckoutStep;
    reminderTicked: boolean;
    // A caixa em que se marcou: outra caixa (o dono mudou o interruptor) não
    // herda a marca, que lá quer dizer o contrário.
    reminderMode: ReminderMode;
    confirmed: Confirmed | null;
};

const draft: { current: CheckoutDraft | null } = { current: null };

/**
 * O carrinho e a conta do rascunho: as linhas e as quantidades (o código ou
 * o brinde podem mudar sem tocar no que se escreveu; as props que o Inertia
 * repõe do histórico são as desse momento).
 */
function draftKey(cart: CartData, account: { email: string } | null): string {
    return [
        account?.email ?? '',
        ...cart.lines.map((line) => `${line.id}:${line.qty}`),
    ].join('|');
}

/** Um passo: o título recebe o foco quando se muda de passo. */
function StepSection({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <section
            aria-labelledby={STEP_HEADING_ID}
            className="flex flex-col gap-8"
        >
            <h2
                id={STEP_HEADING_ID}
                tabIndex={-1}
                className="text-xl font-semibold outline-none"
            >
                {title}
            </h2>
            {children}
        </section>
    );
}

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
                {line.personalization.map((field, index) => (
                    <p
                        key={`${index}-${field.label}`}
                        className="break-words text-muted-foreground"
                    >
                        {field.label}:{' '}
                        <span className="text-foreground">{field.value}</span>
                    </p>
                ))}
                {line.personalization.length > 0 && (
                    <p className="mt-1 text-xs text-muted-foreground">
                        {t('checkout.check_personalization')}
                    </p>
                )}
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
 * O /finalizar, em três passos na mesma página: 1. o contacto (o email e a
 * caixa do lembrete), 2. a entrega (nome, telefone, NIF, morada ou a mão em
 * Gaia), 3. o pagamento. O resumo fica à direita em todos (no telemóvel, por
 * baixo, com o total e o botão do passo numa barra em baixo). O passo vai no
 * URL (`?passo=N`) e no histórico do browser: "Voltar" recua um passo, sem
 * perder o que já está escrito.
 *
 * O "Continuar" do 1.º passo grava o email no carrinho (POST
 * /finalizar/email); o do 2.º só valida no browser, para dar o erro cedo. O
 * "Pagar" envia o total que o cliente está a ver; se as contas do servidor
 * derem outro, nada se cobra e a página volta com o novo. Um erro do servidor
 * num campo de outro passo leva de volta a esse passo.
 *
 * Um código pessoal só se confirma com o email: quando o carrinho traz um à
 * espera, a resposta do 1.º passo já vem com as contas feitas com o email; se
 * não vier (o email não se gravou), a página pergunta ao servidor (sem gravar
 * nada). No "Pagar", se ainda faltar, pergunta antes e só paga depois, com o
 * total novo. O resumo passa a ser o que o servidor devolve; quando o "Pagar"
 * volta com as contas mudadas, também.
 */
export default function CheckoutPage({
    cart,
    customer,
    account,
    marketing_opt_out,
    email_given,
    reminder,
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
    /** O email da conta, ou o do carrinho se foi dado nesta sessão do browser, ou null. */
    email_given: string | null;
    /** A caixa do lembrete do 1.º passo. */
    reminder: CheckoutReminder;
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
    const page = usePage();
    const key = draftKey(cart, account);
    // O que se escreveu antes de o Inertia montar a página de novo ("Voltar"
    // e "Avançar" do browser), se é deste carrinho; senão, nada.
    const [restored] = useState(() =>
        draft.current?.key === key ? draft.current : null,
    );

    // O passo de entrada, pelo `?passo` do URL. Com rascunho, até onde já se
    // tinha chegado. Sem ele: sem email dado nesta sessão, o 1.º, diga o URL
    // o que disser; com ele, no máximo o 2.º (o que se escreveu no 2.º não
    // se guarda no servidor); sem `?passo`, o 2.º, salvo com sessão iniciada
    // e a caixa por marcar, para a caixa se ver.
    const [firstStep] = useState<CheckoutStep>(() => {
        const asked = stepIn(
            typeof window === 'undefined' ? page.url : window.location.href,
        );
        const limit: CheckoutStep =
            restored?.reached ?? (email_given === null ? 1 : 2);
        const fresh: CheckoutStep =
            email_given === null && restored === null
                ? 1
                : account === null || !reminder.offered
                  ? 2
                  : 1;

        return Math.min(asked ?? fresh, limit) as CheckoutStep;
    });
    const [step, setStep] = useState<CheckoutStep>(firstStep);
    // O passo mais adiantado a que se chegou pelo "Continuar": o "Avançar"
    // do browser não abre um passo para lá dele.
    const reached = useRef<CheckoutStep>(restored?.reached ?? firstStep);
    // O passo já mostrado: montar a página não leva o foco ao título.
    const shownStep = useRef<CheckoutStep>(firstStep);
    // A caixa do lembrete, como o servidor a diz: marcada só com uma escolha
    // já feita nesta sessão (o consentimento dado, ou a recusa).
    const [reminderTicked, setReminderTicked] = useState(
        restored !== null && restored.reminderMode === reminder.mode
            ? restored.reminderTicked
            : reminder.checked,
    );
    const [savingEmail, setSavingEmail] = useState(false);
    // Um erro do 1.º passo que não é do email (a caixa, por exemplo).
    const [contactError, setContactError] = useState<string | null>(null);
    const savingEmailNow = useRef(false);

    // O carrinho feito conta com o email, e o email com que se fez.
    const [confirmed, setConfirmed] = useState<Confirmed | null>(
        restored?.confirmed ?? null,
    );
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
    // O erro (ou o título do passo) a trazer à vista depois de a página o mostrar.
    const focusNext = useRef<string | null>(null);

    // Mudou o passo: o foco vai para o título dele, salvo se há um erro à espera.
    useEffect(() => {
        if (shownStep.current === step) {
            return;
        }

        shownStep.current = step;
        focusNext.current ??= STEP_HEADING_ID;
    }, [step]);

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
        const heading = focusNext.current === STEP_HEADING_ID;
        focusNext.current = null;

        if (heading) {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        } else {
            target?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }

        target?.focus({ preventScroll: true });
    });

    // Avança ou recua um passo, com uma entrada nova no histórico.
    const go = (next: CheckoutStep) => {
        reached.current = Math.max(reached.current, next) as CheckoutStep;

        // A entrada atual passa a dizer o passo que mostra (o URL de entrada
        // pode não o trazer, ou trazer outro: um `?passo=2` numa sessão
        // nova abre no 1.º). Assim o "Voltar" cai sempre no passo anterior.
        const here = new URL(window.location.href);

        if (stepIn(here.href) !== step) {
            here.searchParams.set('passo', String(step));
            window.history.replaceState(window.history.state, '', here);
        }

        const target = new URL(window.location.href);
        target.searchParams.set('passo', String(next));

        if (target.href !== window.location.href) {
            window.history.pushState(window.history.state, '', target);
        }

        setStep(next);
    };

    const {
        data,
        setData,
        post,
        processing,
        errors,
        transform,
        setError,
        clearErrors,
    } = useForm<CheckoutFormData>(
        restored !== null
            ? {
                  ...restored.data,
                  // Os termos aceitam-se de cada vez: nunca vêm marcados.
                  terms: false,
                  expected_total_cents: cart.totalCents,
                  expected_gift_variant_id: cart.gift?.line?.variantId ?? 0,
              }
            : {
                  name: customer?.name ?? '',
                  // O email já dado nesta sessão (ou o da conta) vem preenchido.
                  email: email_given ?? customer?.email ?? '',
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
              },
    );

    // O rascunho acompanha cada mudança; outro carrinho (ou outra conta)
    // escreve por cima do anterior.
    useEffect(() => {
        draft.current = {
            key,
            data,
            reached: reached.current,
            reminderTicked,
            reminderMode: reminder.mode,
            confirmed,
        };
    }, [key, data, step, reminderTicked, reminder.mode, confirmed]);

    // A caminho do Stripe, a página sai: o rascunho não fica para depois.
    useEffect(
        () =>
            router.on('location', () => {
                draft.current = null;
            }),
        [],
    );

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

    const busy = processing || checking || leaving || savingEmail;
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

    // O primeiro erro recebe o foco; se é de um campo de outro passo, a
    // página volta a esse passo. O erro da entrega sem a escolha na página
    // fica no "Pagar", no 3.º.
    const showFirstError = (errors: Record<string, string>) => {
        const first = ERROR_TARGETS.find(([key]) => errors[key]);
        focusNext.current = first?.[1] ?? null;

        if (first === undefined) {
            return;
        }

        const [key] = first;

        if (key === 'email') {
            go(1);
        } else if (
            (DELIVERY_FIELDS as readonly string[]).includes(key) &&
            (covered || (key !== 'delivery' && key !== 'contact_preference'))
        ) {
            go(2);
        }
    };

    // O "Continuar" do 1.º passo: grava o email (e a caixa) no carrinho. A
    // resposta é a mesma seja qual for o email. Um erro do email vai para o
    // campo; outro qualquer (a caixa) aparece no fim do passo. Com um código à espera do email, as contas novas vêm
    // na resposta; se não vierem (o email não se gravou), pergunta-se. Um
    // pedido que falha sem erro de validação (429, 5xx, sem rede) segue
    // para o 2.º passo sem gravar: a venda nunca fica bloqueada, só se perde
    // o lembrete (o "Pagar" valida tudo outra vez).
    const saveEmail = () => {
        if (savingEmailNow.current) {
            return;
        }

        if (email === '') {
            setError('email', t('form.required'));
            focusNext.current = fieldId('email');

            return;
        }

        const asked = email;
        let saved = false;
        // O pedido falhou sem resposta de validação: segue sem gravar.
        let failed = false;
        let answer: CartData | undefined;
        savingEmailNow.current = true;
        clearErrors('email');
        setContactError(null);

        // A caixa que se mostrou vai com o pedido: o servidor só lhe dá o
        // sentido que tinha no ecrã.
        const payload: CheckoutEmailPayload = reminder.offered
            ? {
                  email: asked,
                  reminder: reminderTicked,
                  reminder_mode: reminder.mode,
              }
            : { email: asked, reminder: false };

        router.post(url('/finalizar/email'), payload, {
            preserveScroll: true,
            // O que já se escreveu para o 2.º passo fica.
            preserveState: true,
            onStart: () => setSavingEmail(true),
            onSuccess: (response) => {
                saved = true;
                answer = (response.flash as { cart?: CartData }).cart;
            },
            onError: (errors) => {
                if (errors.email) {
                    setError('email', errors.email);
                    focusNext.current = fieldId('email');
                }

                const other = Object.entries(errors).find(
                    ([key]) => key !== 'email',
                )?.[1];

                if (other) {
                    setContactError(other);
                    focusNext.current ??= CONTACT_ERROR_ID;
                }
            },
            // Devolver `false` tira o ecrã de erro do Inertia (e o erro da
            // rede não sobe): o passo segue como se não tivesse gravado.
            onHttpException: () => {
                failed = true;

                return false;
            },
            onNetworkError: () => {
                failed = true;

                return false;
            },
            onFinish: () => {
                savingEmailNow.current = false;
                setSavingEmail(false);

                if (!saved && !failed) {
                    return;
                }

                if (needsConfirmation) {
                    if (answer && answer.promo?.status !== 'pending_email') {
                        setConfirmed({ email: asked, cart: answer });
                    } else {
                        confirmCode();
                    }
                }

                go(2);
            },
        });
    };

    // O "Continuar" do 2.º passo: só no browser, com as regras do servidor,
    // para dar o erro cedo. O "Pagar" volta a validar tudo.
    const checkDelivery = () => {
        const required = t('form.required');
        const found: Partial<Record<Field | 'contact_preference', string>> = {};
        const nif = data.nif.replace(/\s+/g, '');
        const phone = data.phone.trim();
        const postalCode = data.postal_code.trim();

        if (data.name.trim() === '') {
            found.name = required;
        }

        if (phone === '') {
            found.phone = required;
        } else if (!PHONE.test(phone)) {
            found.phone = t('checkout.errors.phone');
        }

        if (nif !== '' && !validNif(nif)) {
            found.nif = t('checkout.errors.nif');
        }

        if (data.line1.trim() === '') {
            found.line1 = required;
        }

        if (postalCode === '') {
            found.postal_code = required;
        } else if (!POSTAL_CODE.test(postalCode)) {
            found.postal_code = `${t('checkout.errors.postal_code')} ${t('checkout.portugal_only')}`;
        }

        if (data.city.trim() === '') {
            found.city = required;
        }

        // Com a mão, o contacto é obrigatório; o servidor recusa o mesmo.
        if (hand && data.contact_preference === '') {
            found.contact_preference = t('checkout.delivery.contact_required');
        }

        clearErrors(...DELIVERY_FIELDS);

        if (Object.keys(found).length > 0) {
            setError(found);
            focusNext.current =
                ERROR_TARGETS.find(([key]) => key in found)?.[1] ?? null;

            return;
        }

        go(3);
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

    // O Enter num campo e o botão do passo: cada passo tem o seu.
    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (step === 1) {
            saveEmail();

            return;
        }

        if (step === 2) {
            checkDelivery();

            return;
        }

        if (paying.current) {
            return;
        }

        // Com a mão, o contacto é obrigatório; o servidor recusa o mesmo. A
        // escolha está no 2.º passo (chega-se aqui sem ela pelo "Avançar").
        if (hand && data.contact_preference === '') {
            setError(
                'contact_preference',
                t('checkout.delivery.contact_required'),
            );
            focusNext.current = DELIVERY_ERROR_ID;
            go(2);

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

    // A ajuda do email diz para que serve, conforme a caixa do lembrete.
    const emailHelp = !reminder.offered
        ? t('checkout.email_help')
        : reminder.mode === 'opt_in'
          ? t('checkout.email_help_opt_in')
          : t('checkout.email_help_opt_out');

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

    // O botão do 1.º e do 2.º passo (no passo e na barra do telemóvel).
    const continueButton = (className?: string) => (
        <Button
            type="submit"
            size="lg"
            disabled={savingEmail}
            className={cn('h-12 text-base', className)}
        >
            {t('checkout.continue')}
            {savingEmail ? (
                <Spinner aria-hidden="true" />
            ) : (
                <ArrowRight aria-hidden="true" />
            )}
        </Button>
    );

    // O botão do passo em que se está.
    const stepButton = (className?: string) =>
        step === 3 ? payButton(className) : continueButton(className);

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
                    <div className="mt-2 basis-full">
                        <CheckoutSteps step={step} onStep={go} />
                    </div>
                </div>

                <div className="grid gap-8 md:grid-cols-[minmax(0,1fr)_340px] lg:grid-cols-[minmax(0,1fr)_380px] lg:gap-12">
                    <div className="flex min-w-0 flex-col gap-8">
                        {/* Em todas as línguas: quem compra em português também pode morar fora. */}
                        {step < 3 && (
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
                        )}

                        {step === 1 && (
                            <StepSection title={t('checkout.steps.contact')}>
                                <div className="flex flex-col gap-4">
                                    <TextField
                                        name="email"
                                        label={t('checkout.email')}
                                        help={emailHelp}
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
                                    />
                                    {account && (
                                        <p className="-mt-2 text-sm text-muted-foreground">
                                            {t('checkout.not_you')}{' '}
                                            <button
                                                type="button"
                                                className="font-medium text-foreground underline underline-offset-4"
                                                onClick={() =>
                                                    router.post(
                                                        url('/conta/sair'),
                                                    )
                                                }
                                            >
                                                {t('checkout.sign_out')}
                                            </button>
                                        </p>
                                    )}
                                    {/* Vem como o servidor a diz (ReminderOffer): marcada só com uma escolha já feita nesta sessão (o consentimento dado, ou a recusa). */}
                                    {reminder.offered && (
                                        <div className="flex items-start gap-3">
                                            <Checkbox
                                                id={REMINDER_ID}
                                                checked={reminderTicked}
                                                onCheckedChange={(checked) =>
                                                    setReminderTicked(
                                                        checked === true,
                                                    )
                                                }
                                                aria-describedby={
                                                    reminder.mode === 'opt_in'
                                                        ? `${REMINDER_ID}-note`
                                                        : undefined
                                                }
                                                className="mt-0.5"
                                            />
                                            <div className="grid gap-1">
                                                <Label
                                                    htmlFor={REMINDER_ID}
                                                    className="text-sm leading-relaxed font-normal"
                                                >
                                                    {reminder.mode === 'opt_in'
                                                        ? t(
                                                              'checkout.reminder.opt_in',
                                                          )
                                                        : t(
                                                              'checkout.reminder.opt_out',
                                                          )}
                                                </Label>
                                                {reminder.mode === 'opt_in' && (
                                                    <p
                                                        id={`${REMINDER_ID}-note`}
                                                        className="text-xs text-muted-foreground"
                                                    >
                                                        {t(
                                                            'checkout.reminder.opt_in_note',
                                                        )}
                                                    </p>
                                                )}
                                            </div>
                                        </div>
                                    )}
                                    {/* Só sem sessão: volta-se aqui depois de entrar. */}
                                    {account === null && (
                                        <p className="text-sm text-muted-foreground">
                                            {t('checkout.have_account')}{' '}
                                            <Link
                                                href={`${url('/entrar')}?voltar=${encodeURIComponent(url('/finalizar'))}`}
                                                className="font-medium text-foreground underline underline-offset-4"
                                            >
                                                {t('account.enter')}
                                            </Link>
                                        </p>
                                    )}
                                    <InputError
                                        id={CONTACT_ERROR_ID}
                                        role="alert"
                                        tabIndex={-1}
                                        message={contactError ?? undefined}
                                    />
                                </div>
                                {continueButton(
                                    'w-full sm:w-auto sm:self-start',
                                )}
                            </StepSection>
                        )}

                        {step === 2 && (
                            <StepSection title={t('checkout.steps.delivery')}>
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
                                                setData(
                                                    'phone',
                                                    event.target.value,
                                                )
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
                                                setData(
                                                    'nif',
                                                    event.target.value,
                                                )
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
                                            help={t(
                                                'checkout.postal_code_help',
                                            )}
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
                                                setData(
                                                    'city',
                                                    event.target.value,
                                                )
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
                                        postShippingCents={
                                            summary.shippingCents
                                        }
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

                                {continueButton(
                                    'w-full sm:w-auto sm:self-start',
                                )}
                            </StepSection>
                        )}

                        {/* O pagamento faz-se no resumo; aqui, o que se deu nos outros passos. */}
                        {step === 3 && (
                            <StepSection title={t('checkout.steps.payment')}>
                                <dl className="divide-y divide-border rounded-lg border border-border/60 text-sm">
                                    <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 px-4 py-3">
                                        <dt className="text-muted-foreground">
                                            {t('checkout.steps.contact')}
                                        </dt>
                                        <dd className="break-words">
                                            {data.email}
                                        </dd>
                                        <dd className="col-start-2 row-span-2 row-start-1 self-center">
                                            <button
                                                type="button"
                                                className="font-medium underline underline-offset-4"
                                                onClick={() => go(1)}
                                            >
                                                {t('checkout.change')}
                                                <span className="sr-only">
                                                    {' '}
                                                    {t(
                                                        'checkout.steps.contact',
                                                    )}
                                                </span>
                                            </button>
                                        </dd>
                                    </div>
                                    <div className="grid grid-cols-[minmax(0,1fr)_auto] gap-x-4 gap-y-1 px-4 py-3">
                                        <dt className="text-muted-foreground">
                                            {t('checkout.steps.delivery')}
                                        </dt>
                                        <dd className="break-words">
                                            <span className="block">
                                                {data.name}
                                            </span>
                                            <span className="block">
                                                {[data.line1, data.line2]
                                                    .map((line) => line.trim())
                                                    .filter(Boolean)
                                                    .join(', ')}
                                            </span>
                                            <span className="block">
                                                {data.postal_code} {data.city}
                                            </span>
                                            {hand && (
                                                <span className="block text-muted-foreground">
                                                    {t(
                                                        'checkout.delivery.summary_hand',
                                                    )}
                                                </span>
                                            )}
                                        </dd>
                                        <dd className="col-start-2 row-span-2 row-start-1 self-center">
                                            <button
                                                type="button"
                                                className="font-medium underline underline-offset-4"
                                                onClick={() => go(2)}
                                            >
                                                {t('checkout.change')}
                                                <span className="sr-only">
                                                    {' '}
                                                    {t(
                                                        'checkout.steps.delivery',
                                                    )}
                                                </span>
                                            </button>
                                        </dd>
                                    </div>
                                </dl>
                            </StepSection>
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

                        {/* As ofertas, os termos e o "Pagar": só no 3.º passo. */}
                        {step === 3 && (
                            <>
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
                                                setData(
                                                    'terms',
                                                    checked === true,
                                                )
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
                                                href={url(
                                                    '/envios-e-devolucoes',
                                                )}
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
                            </>
                        )}
                    </aside>
                </div>

                {/* Telemóvel: o total e o botão do passo ("Continuar" ou "Pagar") sempre à mão. */}
                <div className="fixed inset-x-0 bottom-0 z-30 flex items-center gap-3 border-t border-border/60 bg-background/95 px-4 py-3 backdrop-blur md:hidden">
                    <div className="min-w-0 flex-1">
                        <p className="text-xs text-muted-foreground">
                            {t('cart.total')}
                        </p>
                        <p className="font-semibold">
                            {price(quote(summary).totalCents)}
                        </p>
                    </div>
                    {stepButton('shrink-0')}
                </div>
            </form>
        </>
    );
}
