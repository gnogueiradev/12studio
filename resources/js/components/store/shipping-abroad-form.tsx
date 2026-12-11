import { Link, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, MessageCircle } from 'lucide-react';
import type { ComponentProps, FormEvent, ReactNode } from 'react';
import { useState } from 'react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';

export type Country = { code: string; name: string };

type FormData = {
    name: string;
    email: string;
    phone: string;
    country: string;
    line1: string;
    line2: string;
    postal_code: string;
    city: string;
    message: string;
    started: string;
    website: string;
};

type Field = Exclude<keyof FormData, 'started' | 'website'>;

const fieldId = (name: Field) => `abroad-${name}`;

function FieldBox({
    name,
    label,
    help,
    optional = false,
    error,
    className,
    children,
}: {
    name: Field;
    label: string;
    help?: string;
    optional?: boolean;
    error?: string;
    className?: string;
    children: ReactNode;
}) {
    const t = useT();
    const id = fieldId(name);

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
            {children}
            {help && (
                <p id={`${id}-help`} className="text-xs text-muted-foreground">
                    {help}
                </p>
            )}
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

/** As ligações de acessibilidade de um campo: a ajuda e o erro. */
function described(name: Field, help: boolean, error?: string) {
    const id = fieldId(name);
    const describedBy =
        [help && `${id}-help`, error && `${id}-error`]
            .filter(Boolean)
            .join(' ') || undefined;

    return {
        id,
        name,
        'aria-invalid': error ? true : undefined,
        'aria-describedby': describedBy,
    } satisfies ComponentProps<'input'>;
}

/**
 * "Moras fora de Portugal?" no /finalizar. A loja só vende para Portugal,
 * mas pode enviar para outro país se o cliente pagar os portes: isto abre
 * uma conversa com o carrinho e a morada (ShippingAbroadController), e a loja
 * responde por email com um orçamento. Não se cobra nada aqui.
 *
 * Abre com o que o cliente já escreveu no formulário da compra. O `website`
 * e o `started` são o anti-spam dos formulários da montra.
 */
export function ShippingAbroadForm({
    countries,
    initial,
    onCancel,
}: {
    countries: Country[];
    initial: Pick<
        FormData,
        'name' | 'email' | 'phone' | 'line1' | 'line2' | 'city'
    >;
    onCancel: () => void;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const { storefront } = usePage().props;
    const [sent, setSent] = useState<string | null>(null);

    const { data, setData, post, processing, errors, transform } =
        useForm<FormData>({
            ...initial,
            country: '',
            postal_code: '',
            message: '',
            started: storefront?.form.started ?? '',
            website: '',
        });

    const fieldErrors = errors as Partial<Record<string, string>>;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        // O carimbo `started` vem sempre o mais recente das props: um
        // formulário aberto há mais de 2 h recebe um novo com o erro.
        transform((current) => ({
            ...current,
            started: storefront?.form.started ?? current.started,
        }));
        post(url('/finalizar/fora-de-portugal'), {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = page.flash as {
                    conversation?: { url: string };
                };

                if (flash.conversation) {
                    setSent(flash.conversation.url);
                    // A confirmação é mais curta do que o formulário: sem
                    // isto ficava acima do ecrã, com o rodapé à vista.
                    window.scrollTo({ top: 0 });
                }
            },
        });
    };

    if (sent) {
        return (
            <div
                role="status"
                className="flex flex-col items-start gap-3 rounded-xl border border-border/60 bg-card p-6 text-card-foreground"
            >
                <CheckCircle2
                    aria-hidden="true"
                    className="size-6 text-success"
                />
                <p className="text-lg font-semibold">
                    {t('conversation.sent_title')}
                </p>
                <p className="text-sm text-muted-foreground">
                    {t('conversation.sent_text')}
                </p>
                <Button asChild className="mt-2">
                    <Link href={sent}>
                        <MessageCircle aria-hidden="true" />
                        {t('conversation.view')}
                    </Link>
                </Button>
            </div>
        );
    }

    return (
        <form
            onSubmit={submit}
            noValidate
            aria-labelledby="abroad-title"
            className="relative flex flex-col gap-4 rounded-xl border border-border/60 bg-card p-5 text-card-foreground"
        >
            <div className="flex flex-col gap-1">
                <h2 id="abroad-title" className="text-lg font-semibold">
                    {t('checkout.abroad.title')}
                </h2>
                <p className="text-sm text-muted-foreground">
                    {t('checkout.abroad.text')}
                </p>
            </div>

            {/* Só um robô preenche isto. */}
            <div aria-hidden="true" className="absolute -left-[9999px]">
                <label htmlFor="abroad-website">Website</label>
                <input
                    id="abroad-website"
                    name="website"
                    tabIndex={-1}
                    autoComplete="off"
                    value={data.website}
                    onChange={(event) => setData('website', event.target.value)}
                />
            </div>

            <InputError message={fieldErrors.started} />
            <InputError message={fieldErrors.cart} />

            <FieldBox
                name="name"
                label={t('checkout.name')}
                error={errors.name}
            >
                <Input
                    {...described('name', false, errors.name)}
                    required
                    autoComplete="name"
                    maxLength={120}
                    className="h-11"
                    value={data.name}
                    onChange={(event) => setData('name', event.target.value)}
                />
            </FieldBox>
            <div className="grid gap-4 sm:grid-cols-2">
                <FieldBox
                    name="email"
                    label={t('checkout.email')}
                    error={errors.email}
                >
                    <Input
                        {...described('email', false, errors.email)}
                        required
                        type="email"
                        inputMode="email"
                        autoComplete="email"
                        autoCapitalize="none"
                        spellCheck={false}
                        maxLength={255}
                        className="h-11"
                        value={data.email}
                        onChange={(event) =>
                            setData('email', event.target.value)
                        }
                    />
                </FieldBox>
                <FieldBox
                    name="phone"
                    label={t('checkout.phone')}
                    error={errors.phone}
                >
                    <Input
                        {...described('phone', false, errors.phone)}
                        required
                        type="tel"
                        inputMode="tel"
                        autoComplete="tel"
                        maxLength={30}
                        className="h-11"
                        value={data.phone}
                        onChange={(event) =>
                            setData('phone', event.target.value)
                        }
                    />
                </FieldBox>
            </div>

            <FieldBox
                name="country"
                label={t('checkout.abroad.country')}
                error={errors.country}
            >
                <select
                    {...described('country', false, errors.country)}
                    required
                    autoComplete="country"
                    className="h-11 w-full rounded-md border border-input bg-background px-3 text-sm aria-invalid:border-destructive"
                    value={data.country}
                    onChange={(event) => setData('country', event.target.value)}
                >
                    <option value="">
                        {t('checkout.abroad.country_placeholder')}
                    </option>
                    {countries.map((country) => (
                        <option key={country.code} value={country.code}>
                            {country.name}
                        </option>
                    ))}
                </select>
            </FieldBox>
            <FieldBox
                name="line1"
                label={t('checkout.line1')}
                error={errors.line1}
            >
                <Input
                    {...described('line1', false, errors.line1)}
                    required
                    autoComplete="address-line1"
                    maxLength={120}
                    className="h-11"
                    value={data.line1}
                    onChange={(event) => setData('line1', event.target.value)}
                />
            </FieldBox>
            <FieldBox
                name="line2"
                label={t('checkout.line2')}
                optional
                error={errors.line2}
            >
                <Input
                    {...described('line2', false, errors.line2)}
                    autoComplete="address-line2"
                    maxLength={120}
                    className="h-11"
                    value={data.line2}
                    onChange={(event) => setData('line2', event.target.value)}
                />
            </FieldBox>
            <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                <FieldBox
                    name="postal_code"
                    label={t('checkout.postal_code')}
                    help={t('checkout.abroad.postal_code_help')}
                    optional
                    error={errors.postal_code}
                >
                    <Input
                        {...described('postal_code', true, errors.postal_code)}
                        autoComplete="postal-code"
                        maxLength={20}
                        className="h-11"
                        value={data.postal_code}
                        onChange={(event) =>
                            setData('postal_code', event.target.value)
                        }
                    />
                </FieldBox>
                <FieldBox
                    name="city"
                    label={t('checkout.city')}
                    error={errors.city}
                >
                    <Input
                        {...described('city', false, errors.city)}
                        required
                        autoComplete="address-level2"
                        maxLength={80}
                        className="h-11"
                        value={data.city}
                        onChange={(event) =>
                            setData('city', event.target.value)
                        }
                    />
                </FieldBox>
            </div>
            <FieldBox
                name="message"
                label={t('checkout.abroad.message')}
                error={errors.message}
            >
                <Textarea
                    {...described('message', false, errors.message)}
                    rows={3}
                    maxLength={2000}
                    placeholder={t('checkout.abroad.message_placeholder')}
                    value={data.message}
                    onChange={(event) => setData('message', event.target.value)}
                />
            </FieldBox>

            <div className="flex flex-wrap gap-2 pt-1">
                <Button type="submit" disabled={processing}>
                    {processing && <Spinner />}
                    {t('checkout.abroad.submit')}
                </Button>
                <Button type="button" variant="ghost" onClick={onCancel}>
                    {t('checkout.abroad.cancel')}
                </Button>
            </div>
        </form>
    );
}
