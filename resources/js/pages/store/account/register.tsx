import { Head, Link, useForm } from '@inertiajs/react';
import { MailCheck, UserPlus } from 'lucide-react';
import InputError from '@/components/input-error';
import GoogleSignIn from '@/components/store/google-sign-in';
import NewPasswordFields from '@/components/store/new-password-fields';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';

/**
 * "Criar conta": nome, email e palavra-passe. A resposta é sempre a mesma
 * ("vai ao teu email"), haja conta com esse email ou não, e a conta só
 * funciona depois de se confirmar pelo link do email.
 */
export default function AccountRegister({
    returnTo,
    googleEnabled,
    sent,
}: {
    /** A página de onde se veio (`?voltar=`), já validada no servidor. */
    returnTo: string | null;
    /** Só com as duas chaves do Google configuradas. */
    googleEnabled: boolean;
    /** Depois do POST: mostra "vai ao teu email" em vez do formulário. */
    sent: boolean;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    // A caixa nunca vem marcada: é um consentimento, e só vale se for marcada.
    const form = useForm({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
        newsletter: false,
        voltar: returnTo ?? '',
    });
    const query = returnTo ? `?voltar=${encodeURIComponent(returnTo)}` : '';

    return (
        <>
            <Head title={t('account.register_title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-md flex-col gap-4 px-4 py-16">
                {sent ? (
                    <>
                        <MailCheck
                            className="size-8 text-primary"
                            aria-hidden="true"
                        />
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {t('account.register_sent_title')}
                        </h1>
                        <p className="text-muted-foreground">
                            {t('account.register_sent')}
                        </p>
                        <Button
                            asChild
                            variant="outline"
                            className="self-start"
                        >
                            <Link href={url('/entrar')}>
                                {t('account.back_to_login')}
                            </Link>
                        </Button>
                    </>
                ) : (
                    <>
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {t('account.register_title')}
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
                            {t('account.register_text')}
                        </p>
                        <form
                            className="flex flex-col gap-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                form.post(url('/criar-conta'), {
                                    onFinish: () =>
                                        form.reset(
                                            'password',
                                            'password_confirmation',
                                        ),
                                });
                            }}
                        >
                            <div className="flex flex-col gap-2">
                                <Label htmlFor="register-name">
                                    {t('form.name')}
                                </Label>
                                <Input
                                    id="register-name"
                                    autoComplete="name"
                                    required
                                    value={form.data.name}
                                    onChange={(event) =>
                                        form.setData('name', event.target.value)
                                    }
                                />
                                <InputError message={form.errors.name} />
                            </div>
                            <div className="flex flex-col gap-2">
                                <Label htmlFor="register-email">
                                    {t('form.email')}
                                </Label>
                                <Input
                                    id="register-email"
                                    type="email"
                                    autoComplete="email"
                                    required
                                    value={form.data.email}
                                    onChange={(event) =>
                                        form.setData(
                                            'email',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={form.errors.email} />
                            </div>
                            <NewPasswordFields
                                form={form}
                                idPrefix="register"
                                label={t('account.password')}
                            />
                            <div className="flex items-start gap-3">
                                <Checkbox
                                    id="register-newsletter"
                                    checked={form.data.newsletter}
                                    onCheckedChange={(checked) =>
                                        form.setData(
                                            'newsletter',
                                            checked === true,
                                        )
                                    }
                                    className="mt-0.5"
                                />
                                <Label
                                    htmlFor="register-newsletter"
                                    className="font-normal"
                                >
                                    {t('newsletter.consent')}
                                </Label>
                            </div>
                            <Button
                                type="submit"
                                disabled={form.processing}
                                className="self-start"
                            >
                                {form.processing ? (
                                    <Spinner />
                                ) : (
                                    <UserPlus aria-hidden="true" />
                                )}
                                {t('account.register_button')}
                            </Button>
                        </form>
                        <p className="text-sm">
                            {t('account.have_account')}{' '}
                            <Link
                                href={url('/entrar') + query}
                                className="font-medium underline underline-offset-4"
                            >
                                {t('account.enter')}
                            </Link>
                        </p>
                    </>
                )}
            </div>
        </>
    );
}
