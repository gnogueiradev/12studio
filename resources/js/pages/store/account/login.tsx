import { Head, Link, router, useForm } from '@inertiajs/react';
import { LogIn, Mail } from 'lucide-react';
import InputError from '@/components/input-error';
import GoogleSignIn from '@/components/store/google-sign-in';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';

/**
 * "Entrar na tua conta": com o Google (se a loja tiver as chaves) ou com o
 * email e a palavra-passe. O erro é sempre o mesmo, haja conta ou não; só
 * quem escreve a palavra-passe de uma conta por confirmar (`unconfirmed`)
 * vê o botão para reenviar o email de confirmação.
 */
export default function AccountLogin({
    returnTo,
    googleEnabled,
    unconfirmed,
}: {
    /** A página de onde se veio (`?voltar=`), já validada no servidor. */
    returnTo: string | null;
    /** Só com as duas chaves do Google configuradas. */
    googleEnabled: boolean;
    /** A palavra-passe estava certa, mas o email ainda não foi confirmado. */
    unconfirmed: boolean;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    // O `voltar` vai escondido no formulário; o servidor volta a validá-lo.
    const form = useForm({
        email: '',
        password: '',
        remember: true,
        voltar: returnTo ?? '',
    });
    const query = returnTo ? `?voltar=${encodeURIComponent(returnTo)}` : '';

    return (
        <>
            <Head title={t('account.login_title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-md flex-col gap-4 px-4 py-16">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('account.login_title')}
                </h1>
                {googleEnabled && (
                    <>
                        <GoogleSignIn returnTo={returnTo} />
                        <div
                            className="flex items-center gap-3 text-sm text-muted-foreground"
                            role="separator"
                        >
                            <span className="h-px flex-1 bg-border" />
                            {t('account.or')}
                            <span className="h-px flex-1 bg-border" />
                        </div>
                    </>
                )}
                <p className="text-muted-foreground">
                    {t('account.login_text')}
                </p>
                <form
                    className="flex flex-col gap-3"
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(url('/entrar'), {
                            preserveScroll: true,
                            onFinish: () => form.reset('password'),
                        });
                    }}
                >
                    <Label htmlFor="login-email">{t('form.email')}</Label>
                    <Input
                        id="login-email"
                        type="email"
                        autoComplete="email"
                        required
                        value={form.data.email}
                        onChange={(event) =>
                            form.setData('email', event.target.value)
                        }
                    />
                    <InputError message={form.errors.email} />
                    {unconfirmed && form.data.email !== '' && (
                        <Button
                            type="button"
                            variant="outline"
                            className="self-start"
                            onClick={() =>
                                router.post(url('/criar-conta/reenviar'), {
                                    email: form.data.email,
                                })
                            }
                        >
                            <Mail aria-hidden="true" />
                            {t('account.resend')}
                        </Button>
                    )}
                    <Label htmlFor="login-password">
                        {t('account.password')}
                    </Label>
                    <Input
                        id="login-password"
                        type="password"
                        autoComplete="current-password"
                        required
                        value={form.data.password}
                        onChange={(event) =>
                            form.setData('password', event.target.value)
                        }
                    />
                    <InputError message={form.errors.password} />
                    <div className="flex items-center gap-3">
                        <Checkbox
                            id="login-remember"
                            checked={form.data.remember}
                            onCheckedChange={(checked) =>
                                form.setData('remember', checked === true)
                            }
                        />
                        <Label htmlFor="login-remember" className="font-normal">
                            {t('account.remember')}
                        </Label>
                    </div>
                    <div className="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <Button type="submit" disabled={form.processing}>
                            {form.processing ? (
                                <Spinner />
                            ) : (
                                <LogIn aria-hidden="true" />
                            )}
                            {t('account.enter')}
                        </Button>
                        <Link
                            href={url('/entrar/recuperar') + query}
                            className="text-sm underline underline-offset-4"
                        >
                            {t('account.forgot_link')}
                        </Link>
                    </div>
                </form>
                <p className="text-sm text-muted-foreground">
                    {t('account.first_time')}
                </p>
                <p className="text-sm">
                    {t('account.no_account')}{' '}
                    <Link
                        href={url('/criar-conta') + query}
                        className="font-medium underline underline-offset-4"
                    >
                        {t('account.register_link')}
                    </Link>
                </p>
            </div>
        </>
    );
}
