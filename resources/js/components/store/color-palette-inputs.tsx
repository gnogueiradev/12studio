import { useState } from 'react';
import InputError from '@/components/input-error';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { PersonalizationField } from '@/types/shop';

type Props = {
    /** Campos de escolha com as mesmas opções, todas com cor (`isPalette`). */
    fields: PersonalizationField[];
    values: Record<string, string>;
    onChange: (values: Record<string, string>) => void;
    errors: Record<string, string>;
    errorPrefix: string;
    idPrefix: string;
};

/**
 * As cores de um conjunto: um lugar por peça e uma paleta só. Tocar numa cor
 * enche o lugar ativo e passa ao seguinte por escolher; tocar num lugar
 * torna-o ativo, para o corrigir. Com um campo só, é a paleta sem lugares.
 *
 * Tirar a cor é um botão à parte: tocar outra vez na mesma cor não a tira,
 * porque um duplo toque na última apagava-a.
 */
export function ColorPaletteInputs({
    fields,
    values,
    onChange,
    errors,
    errorPrefix,
    idPrefix,
}: Props) {
    const t = useT();
    // Só o que o cliente fez: tocou num lugar, ou acabou de o encher. O resto
    // deduz-se, e assim volta ao primeiro lugar quando os valores se limpam.
    const [last, setLast] = useState<
        | { key: string; filled: true }
        | { key: string; filled: false; errors: string; started: boolean }
        | null
    >(null);

    const valueOf = (field: PersonalizationField) => values[field.key] ?? '';
    const optionOf = (field: PersonalizationField) =>
        field.options?.find((option) => option.value === valueOf(field));
    const errorOf = (field: PersonalizationField) =>
        errors[`${errorPrefix}${field.key}`];
    const idOf = (field: PersonalizationField) => `${idPrefix}-${field.key}`;

    // Uma cor que saiu das opções conta como por escolher.
    const isEmpty = (field: PersonalizationField) => !optionOf(field);
    const errorKeys = fields
        .filter((field) => errorOf(field))
        .map((field) => field.key)
        .join();
    const started = !fields.every(isEmpty);

    // O lugar em que se tocou vale até chegarem erros novos (que mandam para
    // o que falta) ou até tudo se limpar (a peça foi para o carrinho).
    const touched = fields.find(
        (field) =>
            field.key === last?.key &&
            (last.filled
                ? !isEmpty(field)
                : last.errors === errorKeys && (started || !last.started)),
    );
    const active =
        touched ??
        fields.find((field) => errorOf(field) && isEmpty(field)) ??
        fields.find(isEmpty) ??
        fields[0];
    const activeOption = optionOf(active);
    const single = fields.length === 1;
    const activeError = errorOf(active) ? `${idOf(active)}-error` : undefined;

    const pick = (value: string) => {
        const pending = fields.some(
            (field) => field !== active && isEmpty(field),
        );

        // Com lugares por encher segue para o primeiro; senão fica neste.
        setLast(pending ? null : { key: active.key, filled: true });
        onChange({ ...values, [active.key]: value });
    };

    const activate = (field: PersonalizationField) =>
        setLast({ key: field.key, filled: false, errors: errorKeys, started });

    const clear = () => {
        setLast({
            key: active.key,
            filled: false,
            errors: errorKeys,
            started: false,
        });
        onChange({ ...values, [active.key]: '' });
        // O botão desaparece: sem isto, quem usa o teclado perdia o lugar.
        document.getElementById(idOf(active))?.focus({ preventScroll: true });
    };

    const required = (field: PersonalizationField) =>
        field.required && (
            <span className="font-normal text-muted-foreground">
                {' '}
                ({t('cart.required')})
            </span>
        );

    return (
        <fieldset
            aria-describedby={single ? activeError : undefined}
            className="grid min-w-0 gap-4"
        >
            <legend className="mb-3 text-sm leading-none font-medium">
                {single ? active.label : t('cart.palette.title')}
                {single && required(active)}
            </legend>

            {!single && (
                <ul className="grid max-w-80 grid-cols-3 gap-x-2 gap-y-3">
                    {fields.map((field, index) => {
                        const option = optionOf(field);
                        const isActive = field === active;
                        const error = errorOf(field);

                        return (
                            <li key={field.key} className="min-w-0">
                                <button
                                    type="button"
                                    id={idOf(field)}
                                    aria-pressed={isActive}
                                    aria-describedby={
                                        error
                                            ? `${idOf(field)}-error`
                                            : undefined
                                    }
                                    onClick={() => activate(field)}
                                    className={cn(
                                        'flex w-full flex-col items-center gap-1.5 rounded-lg border px-1 py-3 text-center text-xs transition-colors',
                                        isActive
                                            ? 'border-foreground'
                                            : 'border-transparent hover:border-border',
                                        error && 'border-destructive',
                                    )}
                                >
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            'flex size-12 items-center justify-center rounded-full border text-sm text-muted-foreground',
                                            option
                                                ? 'border-foreground/20'
                                                : 'border-dashed border-foreground/50',
                                        )}
                                        style={
                                            option?.hex
                                                ? {
                                                      backgroundColor:
                                                          option.hex,
                                                  }
                                                : undefined
                                        }
                                    >
                                        {!option && index + 1}
                                    </span>
                                    <span className="font-medium break-words">
                                        {field.label}
                                        {required(field)}
                                    </span>
                                    <span className="break-words text-muted-foreground">
                                        {option?.label ??
                                            t('cart.palette.empty')}
                                    </span>
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}

            <div className="grid gap-1">
                <p className="flex min-h-6 flex-wrap items-center gap-x-3 text-sm text-muted-foreground">
                    {/* Diz a um leitor de ecrã que lugar as cores enchem
                        agora: ele muda sozinho a cada escolha. */}
                    <span role="status">
                        {single ? '' : `${active.label}: `}
                        {activeOption?.label ?? t('cart.palette.empty')}
                    </span>
                    {valueOf(active) !== '' && !active.required && (
                        <button
                            type="button"
                            onClick={clear}
                            className="py-1 text-foreground underline underline-offset-4"
                        >
                            {t('cart.palette.clear')}
                        </button>
                    )}
                </p>
                <div
                    // Com um campo só, o grupo é o próprio fieldset.
                    role={single ? undefined : 'group'}
                    aria-label={single ? undefined : active.label}
                    className="-mx-1 flex flex-wrap"
                >
                    {(active.options ?? []).map((option, index) => (
                        <button
                            key={option.value}
                            type="button"
                            id={
                                single && index === 0 ? idOf(active) : undefined
                            }
                            aria-describedby={
                                single && index === 0 ? activeError : undefined
                            }
                            aria-pressed={valueOf(active) === option.value}
                            title={option.label}
                            onClick={() => pick(option.value)}
                            className="group flex size-11 items-center justify-center rounded-full"
                        >
                            <span
                                aria-hidden="true"
                                className={cn(
                                    'size-8 rounded-full border border-foreground/20 ring-offset-2 ring-offset-background transition-shadow group-hover:ring-1 group-hover:ring-foreground/50',
                                    valueOf(active) === option.value &&
                                        'ring-2 ring-foreground group-hover:ring-2 group-hover:ring-foreground',
                                )}
                                style={{
                                    backgroundColor: option.hex ?? undefined,
                                }}
                            />
                            <span className="sr-only">{option.label}</span>
                        </button>
                    ))}
                </div>
            </div>

            {fields.map((field) => (
                <InputError
                    key={field.key}
                    id={`${idOf(field)}-error`}
                    message={errorOf(field)}
                />
            ))}
        </fieldset>
    );
}
