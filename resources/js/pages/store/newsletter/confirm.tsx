import { Head, Link, useForm } from '@inertiajs/react';
import { MailCheck } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';

/**
 * O /newsletter/confirmar/{token}, aberto a partir do email. Abrir não
 * confirma: os leitores de email abrem os links sozinhos e gastavam-no. Quem
 * confirma é o botão. Link gasto, expirado, ou de quem já saiu: diz-se que
 * não serve.
 */
export default function NewsletterConfirm({
    token,
    state,
}: {
    token: string;
    state: 'ready' | 'done' | 'invalid';
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const form = useForm({});

    return (
        <>
            <Head title={t('newsletter.confirm_title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-md flex-col gap-4 px-4 py-16">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('newsletter.confirm_title')}
                </h1>
                {state === 'ready' ? (
                    <form
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(url(`/newsletter/confirmar/${token}`));
                        }}
                    >
                        <p className="text-muted-foreground">
                            {t('newsletter.confirm_text')}
                        </p>
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="self-start"
                        >
                            {form.processing ? (
                                <Spinner />
                            ) : (
                                <MailCheck aria-hidden="true" />
                            )}
                            {t('newsletter.confirm_button')}
                        </Button>
                    </form>
                ) : (
                    <>
                        <p
                            role={state === 'done' ? 'status' : undefined}
                            className="text-muted-foreground"
                        >
                            {state === 'done'
                                ? t('newsletter.confirmed')
                                : t('newsletter.link_invalid')}
                        </p>
                        <Button asChild className="self-start">
                            <Link href={url('/')}>
                                {t('newsletter.to_shop')}
                            </Link>
                        </Button>
                    </>
                )}
            </div>
        </>
    );
}
