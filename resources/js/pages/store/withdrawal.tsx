import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { CheckCircle2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { PrivacyNote } from '@/components/store/conversation-form';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { useLocalizedUrl, useT } from '@/lib/i18n';

type Step = 'form' | 'review' | 'sent';

/**
 * O direito de livre resolução em linha: preencher, confirmar, e receber por
 * email a cópia da declaração. São dois passos de propósito (a lei pede um
 * botão só para confirmar) e não se pede motivo nenhum.
 */
export default function Withdrawal() {
    const t = useT();
    const url = useLocalizedUrl();
    const { storefront } = usePage().props;
    const [step, setStep] = useState<Step>('form');
    const [conversationUrl, setConversationUrl] = useState<string | null>(null);
    const heading = useRef<HTMLHeadingElement>(null);
    const firstRender = useRef(true);

    const { data, setData, post, processing, errors, transform } = useForm({
        name: '',
        email: '',
        order_number: '',
        items: '',
        started: storefront?.form.started ?? '',
        website: '',
    });

    // Cada passo troca o conteúdo da página: o foco vai para o título, para
    // quem usa leitor de ecrã saber onde está.
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;

            return;
        }

        heading.current?.focus();
    }, [step]);

    const confirm = () => {
        // O carimbo é o da abertura da página; só depois de um erro nele
        // (página aberta há mais de 2 h) é que se usa o novo.
        transform((current) => ({
            ...current,
            started: errors.started
                ? (storefront?.form.started ?? current.started)
                : current.started,
        }));
        post(url('/livre-resolucao'), {
            preserveScroll: true,
            onSuccess: (page) => {
                const flash = page.flash as { conversation?: { url: string } };
                setConversationUrl(flash.conversation?.url ?? null);
                setStep('sent');
            },
            onError: (failed) => {
                // Um erro num campo só se corrige no primeiro passo.
                if (Object.keys(failed).some((key) => key !== 'started')) {
                    setStep('form');
                }
            },
        });
    };

    const title =
        step === 'form'
            ? t('withdrawal.title')
            : step === 'review'
              ? t('withdrawal.review_title')
              : t('withdrawal.sent_title');

    return (
        <>
            <Head title={t('withdrawal.title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-xl flex-col gap-6 px-4 py-16">
                {step === 'sent' && (
                    <CheckCircle2
                        aria-hidden="true"
                        className="size-8 text-success"
                    />
                )}
                <h1
                    ref={heading}
                    tabIndex={-1}
                    className="text-2xl font-semibold tracking-tight outline-none"
                >
                    {title}
                </h1>

                {step === 'form' && (
                    <>
                        <p className="text-muted-foreground">
                            {t('withdrawal.intro')}
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t('withdrawal.exception')}{' '}
                            <Link
                                href={url('/envios-e-devolucoes')}
                                className="underline"
                            >
                                {t('withdrawal.returns_link')}
                            </Link>
                        </p>
                        <form
                            className="flex flex-col gap-5"
                            onSubmit={(event) => {
                                event.preventDefault();
                                setStep('review');
                            }}
                        >
                            {/* Só um robô preenche isto. */}
                            <div
                                aria-hidden="true"
                                className="absolute -left-[9999px]"
                            >
                                <label htmlFor="withdrawal-website">
                                    Website
                                </label>
                                <input
                                    id="withdrawal-website"
                                    name="website"
                                    tabIndex={-1}
                                    autoComplete="off"
                                    value={data.website}
                                    onChange={(event) =>
                                        setData('website', event.target.value)
                                    }
                                />
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="withdrawal-name">
                                    {t('form.name')}
                                </Label>
                                <Input
                                    id="withdrawal-name"
                                    autoComplete="name"
                                    maxLength={120}
                                    required
                                    aria-invalid={
                                        errors.name ? true : undefined
                                    }
                                    value={data.name}
                                    onChange={(event) =>
                                        setData('name', event.target.value)
                                    }
                                />
                                <InputError message={errors.name} />
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="withdrawal-email">
                                    {t('form.email')}
                                </Label>
                                <Input
                                    id="withdrawal-email"
                                    type="email"
                                    autoComplete="email"
                                    maxLength={255}
                                    required
                                    aria-describedby="withdrawal-email-help"
                                    aria-invalid={
                                        errors.email ? true : undefined
                                    }
                                    value={data.email}
                                    onChange={(event) =>
                                        setData('email', event.target.value)
                                    }
                                />
                                <p
                                    id="withdrawal-email-help"
                                    className="text-xs text-muted-foreground"
                                >
                                    {t('withdrawal.email_help')}
                                </p>
                                <InputError message={errors.email} />
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="withdrawal-order">
                                    {t('withdrawal.order_number')}
                                </Label>
                                <Input
                                    id="withdrawal-order"
                                    maxLength={40}
                                    required
                                    aria-describedby="withdrawal-order-help"
                                    aria-invalid={
                                        errors.order_number ? true : undefined
                                    }
                                    value={data.order_number}
                                    onChange={(event) =>
                                        setData(
                                            'order_number',
                                            event.target.value,
                                        )
                                    }
                                />
                                <p
                                    id="withdrawal-order-help"
                                    className="text-xs text-muted-foreground"
                                >
                                    {t('withdrawal.order_help')}
                                </p>
                                <InputError message={errors.order_number} />
                            </div>

                            <div className="grid gap-1.5">
                                <Label htmlFor="withdrawal-items">
                                    {t('withdrawal.items')}{' '}
                                    <span className="font-normal text-muted-foreground">
                                        ({t('form.optional')})
                                    </span>
                                </Label>
                                <Textarea
                                    id="withdrawal-items"
                                    rows={3}
                                    maxLength={500}
                                    aria-describedby="withdrawal-items-help"
                                    aria-invalid={
                                        errors.items ? true : undefined
                                    }
                                    value={data.items}
                                    onChange={(event) =>
                                        setData('items', event.target.value)
                                    }
                                />
                                <p
                                    id="withdrawal-items-help"
                                    className="text-xs text-muted-foreground"
                                >
                                    {t('withdrawal.items_help')}
                                </p>
                                <InputError message={errors.items} />
                            </div>

                            <Button
                                type="submit"
                                size="lg"
                                className="self-start"
                            >
                                {t('withdrawal.continue')}
                            </Button>
                            <PrivacyNote />
                        </form>
                    </>
                )}

                {step === 'review' && (
                    <>
                        <p>{t('withdrawal.statement')}</p>
                        <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 rounded-xl border border-border/60 bg-card p-5 text-sm text-card-foreground">
                            {[
                                [t('form.name'), data.name],
                                [t('form.email'), data.email],
                                [
                                    t('withdrawal.order_number'),
                                    data.order_number,
                                ],
                                [
                                    t('withdrawal.items'),
                                    data.items.trim() ||
                                        t('withdrawal.whole_order'),
                                ],
                            ].map(([label, value]) => (
                                <div key={label} className="contents">
                                    <dt className="text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="min-w-0 break-words whitespace-pre-line">
                                        {value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        <p className="text-sm text-muted-foreground">
                            {t('withdrawal.review_text')}
                        </p>
                        <InputError message={errors.started} />
                        <div className="flex flex-wrap gap-2">
                            <Button
                                size="lg"
                                disabled={processing}
                                onClick={confirm}
                            >
                                {processing && <Spinner />}
                                {t('withdrawal.confirm')}
                            </Button>
                            <Button
                                size="lg"
                                variant="ghost"
                                disabled={processing}
                                onClick={() => setStep('form')}
                            >
                                {t('withdrawal.back')}
                            </Button>
                        </div>
                    </>
                )}

                {step === 'sent' && (
                    <>
                        <p className="text-muted-foreground">
                            {t('withdrawal.sent_text')}
                        </p>
                        {conversationUrl && (
                            <Button asChild className="self-start">
                                <Link href={conversationUrl}>
                                    {t('conversation.view')}
                                </Link>
                            </Button>
                        )}
                    </>
                )}
            </div>
        </>
    );
}
