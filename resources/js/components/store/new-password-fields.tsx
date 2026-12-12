import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useT } from '@/lib/i18n';

/**
 * A palavra-passe nova e a repetição, com a ajuda das regras. Também no
 * "Criar conta" e no "Mudar a palavra-passe" da conta.
 */
export default function NewPasswordFields({
    form,
    idPrefix = 'new',
    label,
}: {
    form: {
        data: { password: string; password_confirmation: string };
        errors: Partial<Record<'password' | 'password_confirmation', string>>;
        setData: (
            key: 'password' | 'password_confirmation',
            value: string,
        ) => void;
    };
    idPrefix?: string;
    /** A etiqueta do primeiro campo; por omissão, "Palavra-passe nova". */
    label?: string;
}) {
    const t = useT();

    return (
        <>
            <div className="flex flex-col gap-2">
                <Label htmlFor={`${idPrefix}-password`}>
                    {label ?? t('account.new_password')}
                </Label>
                <Input
                    id={`${idPrefix}-password`}
                    type="password"
                    autoComplete="new-password"
                    required
                    value={form.data.password}
                    onChange={(event) =>
                        form.setData('password', event.target.value)
                    }
                    aria-describedby={`${idPrefix}-password-hint`}
                />
                <p
                    id={`${idPrefix}-password-hint`}
                    className="text-sm text-muted-foreground"
                >
                    {t('account.password_hint')}
                </p>
                <InputError message={form.errors.password} />
            </div>
            <div className="flex flex-col gap-2">
                <Label htmlFor={`${idPrefix}-password-confirmation`}>
                    {t('account.password_confirmation')}
                </Label>
                <Input
                    id={`${idPrefix}-password-confirmation`}
                    type="password"
                    autoComplete="new-password"
                    required
                    value={form.data.password_confirmation}
                    onChange={(event) =>
                        form.setData(
                            'password_confirmation',
                            event.target.value,
                        )
                    }
                />
                <InputError message={form.errors.password_confirmation} />
            </div>
        </>
    );
}
