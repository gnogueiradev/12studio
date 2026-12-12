import { Head, Link, useForm } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import InputError from '@/components/input-error';
import NewPasswordFields from '@/components/store/new-password-fields';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';

/**
 * O /entrar/{token}, aberto a partir do email do "Esqueci-me": escolher uma
 * palavra-passe nova. Abrir não faz nada: os leitores de email abrem os links
 * sozinhos e gastavam-no. Quem grava é o botão, com o email mascarado para o
 * cliente ver que é o dele. Link gasto ou expirado: pede-se outro.
 *
 * Aberto noutro browser que não o que pediu o link (`needsEmail`), pede-se o
 * email completo: um link mandado por outra pessoa não a põe dentro da conta
 * dela (revisão de segurança de 2026-11-28).
 */
export default function AccountConfirm({
    token,
    email,
    needsEmail,
}: {
    token: string;
    email: string | null;
    needsEmail: boolean;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const form = useForm({
        email: '',
        password: '',
        password_confirmation: '',
    });

    return (
        <>
            <Head title={t('account.reset_title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-md flex-col gap-4 px-4 py-16">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('account.reset_title')}
                </h1>
                {email === null ? (
                    <>
                        <p className="text-muted-foreground">
                            {t('account.link_invalid')}
                        </p>
                        <Button asChild className="self-start">
                            <Link href={url('/entrar/recuperar')}>
                                {t('account.ask_again')}
                            </Link>
                        </Button>
                    </>
                ) : (
                    <form
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(url(`/entrar/${token}/confirmar`), {
                                onFinish: () =>
                                    form.reset(
                                        'password',
                                        'password_confirmation',
                                    ),
                            });
                        }}
                    >
                        <p className="text-muted-foreground">
                            {t('account.confirm_text', { email })}
                        </p>
                        {needsEmail ? (
                            <div className="flex flex-col gap-2">
                                <p className="text-sm text-muted-foreground">
                                    {t('account.confirm_email_help')}
                                </p>
                                <Label htmlFor="confirm-email">
                                    {t('account.confirm_email_label')}
                                </Label>
                                <Input
                                    id="confirm-email"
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
                        ) : (
                            <InputError message={form.errors.email} />
                        )}
                        <NewPasswordFields form={form} />
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="self-start"
                        >
                            {form.processing ? (
                                <Spinner />
                            ) : (
                                <KeyRound aria-hidden="true" />
                            )}
                            {t('account.save_password')}
                        </Button>
                    </form>
                )}
            </div>
        </>
    );
}
