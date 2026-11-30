import { Head, Link, useForm } from '@inertiajs/react';
import { LogIn } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';

/**
 * O /entrar/{token}, aberto a partir do email. Abrir não entra: os leitores de
 * email abrem os links sozinhos e gastavam-no. Quem entra é o botão, com o
 * email mascarado para o cliente ver que é o dele. Link gasto ou expirado:
 * pede-se outro.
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
    // A caixa nunca vem marcada: é um consentimento, e só vale se for marcada.
    const form = useForm({ email: '', newsletter: false });

    return (
        <>
            <Head title={t('account.login_title')}>
                <meta name="robots" content="noindex" />
            </Head>
            <div className="mx-auto flex w-full max-w-md flex-col gap-4 px-4 py-16">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {t('account.login_title')}
                </h1>
                {email === null ? (
                    <>
                        <p className="text-muted-foreground">
                            {t('account.link_invalid')}
                        </p>
                        <Button asChild className="self-start">
                            <Link href={url('/entrar')}>
                                {t('account.ask_again')}
                            </Link>
                        </Button>
                    </>
                ) : (
                    <form
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.post(url(`/entrar/${token}/confirmar`));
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
                        <div className="flex items-start gap-3">
                            <Checkbox
                                id="login-newsletter"
                                checked={form.data.newsletter}
                                onCheckedChange={(checked) =>
                                    form.setData('newsletter', checked === true)
                                }
                                className="mt-0.5"
                            />
                            <Label
                                htmlFor="login-newsletter"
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
                                <LogIn aria-hidden="true" />
                            )}
                            {t('account.enter')}
                        </Button>
                    </form>
                )}
            </div>
        </>
    );
}
