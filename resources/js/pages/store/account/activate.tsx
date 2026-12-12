import { Head, Link, useForm } from '@inertiajs/react';
import { LogIn } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';

/**
 * O /criar-conta/{token}, aberto a partir do email de confirmação. Abrir não
 * ativa nada (os leitores de email abrem os links sozinhos). Ativar pede a
 * palavra-passe escolhida no registo: quem recebe um email que não pediu não
 * a sabe, e não fica com uma conta ativada por outra pessoa.
 */
export default function AccountActivate({
    token,
    email,
}: {
    token: string;
    /** O email mascarado; null se o link já foi usado ou expirou. */
    email: string | null;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const form = useForm({ password: '' });

    return (
        <>
            <Head title={t('account.activate_title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-md flex-col gap-4 px-4 py-16">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('account.activate_title')}
                </h1>
                {email === null ? (
                    <>
                        <p className="text-muted-foreground">
                            {t('account.activate_invalid')}
                        </p>
                        <div className="flex flex-wrap gap-3">
                            <Button asChild>
                                <Link href={url('/entrar')}>
                                    {t('account.enter')}
                                </Link>
                            </Button>
                            <Button asChild variant="outline">
                                <Link href={url('/criar-conta')}>
                                    {t('account.register_link')}
                                </Link>
                            </Button>
                        </div>
                    </>
                ) : (
                    <form
                        className="flex flex-col gap-3"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(url(`/criar-conta/${token}/ativar`), {
                                onFinish: () => form.reset('password'),
                            });
                        }}
                    >
                        <p className="text-muted-foreground">
                            {t('account.activate_text', { email })}
                        </p>
                        <Label htmlFor="activate-password">
                            {t('account.password')}
                        </Label>
                        <Input
                            id="activate-password"
                            type="password"
                            autoComplete="current-password"
                            required
                            value={form.data.password}
                            onChange={(event) =>
                                form.setData('password', event.target.value)
                            }
                        />
                        <InputError message={form.errors.password} />
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="self-start"
                        >
                            {form.processing ? (
                                <Spinner />
                            ) : (
                                <LogIn aria-hidden="true" />
                            )}
                            {t('account.activate_button')}
                        </Button>
                    </form>
                )}
            </div>
        </>
    );
}
