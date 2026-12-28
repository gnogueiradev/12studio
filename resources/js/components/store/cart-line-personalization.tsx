import { router } from '@inertiajs/react';
import { useEffect, useId, useState } from 'react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { PersonalizationInputs } from '@/components/store/personalization-inputs';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useLocalizedUrl, useT } from '@/lib/i18n';
import {
    changedField,
    errorsAfterChange,
    focusField,
    focusFirstError,
} from '@/lib/personalization';
import { useUnsavedEdits } from '@/lib/unsaved-edits';
import type { CartData, CartLine } from '@/types/shop';

/**
 * Corrigir o nome (ou outro campo) de uma linha do carrinho sem a remover e
 * começar de novo. O servidor confere tudo com as regras do "Adicionar".
 *
 * Com alterações por guardar, o "Finalizar compra" não segue: traz o cliente
 * de volta a este formulário e o aviso diz porquê.
 */
export function CartLinePersonalization({
    line,
    edit,
    onClose,
    onCart,
}: {
    line: CartLine;
    edit: NonNullable<CartLine['personalizationEdit']>;
    onClose: () => void;
    onCart?: (cart: CartData) => void;
}) {
    const t = useT();
    const url = useLocalizedUrl();
    const idPrefix = useId();
    const [values, setValues] = useState(edit.values);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [warned, setWarned] = useState(false);
    const unsaved = useUnsavedEdits();
    const changed = changedField(edit.fields, edit.values, values)?.key;

    useEffect(() => {
        if (changed === undefined) {
            return;
        }

        return unsaved?.add(() => {
            setWarned(true);
            focusField(`${idPrefix}-${changed}`);
        });
    }, [changed, idPrefix, unsaved]);

    const submit = (event: FormEvent) => {
        event.preventDefault();

        if (busy) {
            return;
        }

        setBusy(true);
        router.patch(
            url(`/carrinho/itens/${line.id}/personalizacao`),
            { personalization: values },
            {
                preserveScroll: true,
                onStart: () => setErrors({}),
                onFinish: () => setBusy(false),
                onError: (next) => {
                    setErrors(next);
                    focusFirstError(edit.fields, next, idPrefix);
                },
                onSuccess: (page) => {
                    const flash = page.flash as { cart?: CartData };

                    onClose();

                    if (flash.cart) {
                        onCart?.(flash.cart);
                    }
                },
            },
        );
    };

    return (
        <form
            onSubmit={submit}
            noValidate
            aria-label={t('cart.edit_line', { name: line.name })}
            className="flex flex-col gap-4 rounded-lg border border-border/60 p-3"
        >
            <PersonalizationInputs
                fields={edit.fields}
                values={values}
                onChange={(next) => {
                    setErrors((current) =>
                        errorsAfterChange(current, values, next),
                    );
                    setValues(next);
                }}
                errors={errors}
                idPrefix={idPrefix}
            />
            <InputError message={errors.qty ?? errors.cart} />
            {warned && changed !== undefined && (
                <InputError role="alert" message={t('cart.unsaved')} />
            )}
            <div className="flex flex-wrap gap-2">
                <Button type="submit" size="sm" disabled={busy}>
                    {busy && <Spinner aria-hidden="true" />}
                    {t('cart.save')}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    onClick={onClose}
                >
                    {t('cart.cancel')}
                </Button>
            </div>
        </form>
    );
}
