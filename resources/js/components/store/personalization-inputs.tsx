import InputError from '@/components/input-error';
import { ColorPaletteInputs } from '@/components/store/color-palette-inputs';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
import { groupFields, isPalette, MAX_CHIPS } from '@/lib/personalization';
import { cn } from '@/lib/utils';
import type { PersonalizationField } from '@/types/shop';

type Props = {
    fields: PersonalizationField[];
    /** O que o cliente escreveu ou escolheu, por chave do campo. */
    values: Record<string, string>;
    onChange: (values: Record<string, string>) => void;
    /** Os erros do servidor, com a chave `<errorPrefix><chave do campo>`. */
    errors?: Record<string, string>;
    errorPrefix?: string;
    /** Evita ids repetidos quando há mais do que um bloco na página. */
    idPrefix: string;
};

/**
 * Os campos de personalização de um produto (montra, brinde e conversa):
 * texto e número num `Input`, escolha em botões (ou num `select` nativo,
 * quando são muitas), cores na paleta e nota numa `textarea`. Os textos com limite dizem
 * quantos caracteres restam. Não desenha o `fieldset`: isso é de quem o usa.
 */
export function PersonalizationInputs({
    fields,
    values,
    onChange,
    errors = {},
    errorPrefix = 'personalization.',
    idPrefix,
}: Props) {
    const t = useT();

    return (
        <>
            {groupFields(fields).map((group) => {
                const field = group[0];

                if (isPalette(group)) {
                    return (
                        <ColorPaletteInputs
                            key={field.key}
                            fields={group}
                            values={values}
                            onChange={onChange}
                            errors={errors}
                            errorPrefix={errorPrefix}
                            idPrefix={idPrefix}
                        />
                    );
                }

                const id = `${idPrefix}-${field.key}`;
                const hintId = `${id}-hint`;
                const value = values[field.key] ?? '';
                const error = errors[`${errorPrefix}${field.key}`];
                const errorId = `${id}-error`;
                const hasHint = field.type !== 'choice' && !!field.maxLength;
                const describedBy =
                    [hasHint && hintId, error && errorId]
                        .filter(Boolean)
                        .join(' ') || undefined;
                const set = (next: string) =>
                    onChange({ ...values, [field.key]: next });

                if (
                    field.type === 'choice' &&
                    (field.options ?? []).length <= MAX_CHIPS
                ) {
                    return (
                        <ChoiceChips
                            key={field.key}
                            field={field}
                            id={id}
                            value={value}
                            onChange={set}
                            error={error}
                            errorId={errorId}
                        />
                    );
                }

                return (
                    <div key={field.key} className="grid gap-1.5">
                        <Label htmlFor={id}>
                            {field.label}
                            {field.required && (
                                <span className="font-normal text-muted-foreground">
                                    {' '}
                                    ({t('cart.required')})
                                </span>
                            )}
                        </Label>

                        {field.type === 'choice' ? (
                            <select
                                id={id}
                                required={field.required}
                                aria-invalid={error ? true : undefined}
                                aria-describedby={describedBy}
                                className="h-11 w-full rounded-md border border-input bg-background px-3 text-sm aria-invalid:border-destructive"
                                value={value}
                                onChange={(event) => set(event.target.value)}
                            >
                                <option value="">{t('cart.choose')}</option>
                                {(field.options ?? []).map((option) => (
                                    <option
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </option>
                                ))}
                            </select>
                        ) : field.type === 'note' ? (
                            <Textarea
                                id={id}
                                required={field.required}
                                maxLength={field.maxLength ?? undefined}
                                aria-invalid={error ? true : undefined}
                                aria-describedby={describedBy}
                                rows={3}
                                value={value}
                                onChange={(event) => set(event.target.value)}
                            />
                        ) : (
                            <Input
                                id={id}
                                type={
                                    field.type === 'number' ? 'number' : 'text'
                                }
                                inputMode={
                                    field.type === 'number'
                                        ? 'numeric'
                                        : undefined
                                }
                                required={field.required}
                                maxLength={field.maxLength ?? undefined}
                                aria-invalid={error ? true : undefined}
                                aria-describedby={describedBy}
                                autoComplete="off"
                                spellCheck={false}
                                className="h-11"
                                value={value}
                                onChange={(event) => set(event.target.value)}
                            />
                        )}

                        {hasHint && field.maxLength && (
                            <p
                                id={hintId}
                                className="text-xs text-muted-foreground"
                            >
                                {field.type === 'note' || value !== ''
                                    ? t.choice(
                                          'cart.chars_left',
                                          Math.max(
                                              0,
                                              field.maxLength - value.length,
                                          ),
                                      )
                                    : t('cart.max_length', {
                                          max: field.maxLength,
                                      })}
                            </p>
                        )}
                        <InputError id={errorId} message={error} />
                    </div>
                );
            })}
        </>
    );
}

/**
 * A escolha à vista, como as cores e os tamanhos da peça. São radios
 * nativos (setas, leitor de ecrã e "obrigatório" de graça) com o aspeto de
 * botões; um campo opcional leva um "Não escolher" para se poder voltar atrás.
 */
function ChoiceChips({
    field,
    id,
    value,
    onChange,
    error,
    errorId,
}: {
    field: PersonalizationField;
    id: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    errorId: string;
}) {
    const t = useT();
    const options = [
        ...(field.options ?? []),
        ...(field.required
            ? []
            : [{ value: '', label: t('cart.no_choice'), hex: null }]),
    ];

    return (
        <fieldset
            role="radiogroup"
            aria-required={field.required || undefined}
            aria-invalid={error ? true : undefined}
            aria-describedby={error ? errorId : undefined}
            className="grid gap-1.5"
        >
            <legend className="mb-1.5 text-sm leading-none font-medium">
                {field.label}
                {field.required && (
                    <span className="font-normal text-muted-foreground">
                        {' '}
                        ({t('cart.required')})
                    </span>
                )}
            </legend>
            <div className="flex flex-wrap gap-2">
                {options.map((option, index) => (
                    <label
                        key={option.value}
                        className={cn(
                            'relative inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-md border px-3.5 py-2 text-sm transition-colors',
                            'has-focus-visible:ring-2 has-focus-visible:ring-ring has-focus-visible:ring-offset-2 has-focus-visible:ring-offset-background',
                            value === option.value
                                ? 'border-foreground bg-foreground text-background'
                                : 'border-border hover:border-foreground/50',
                            error &&
                                value !== option.value &&
                                'border-destructive',
                        )}
                    >
                        <input
                            type="radio"
                            id={index === 0 ? id : `${id}-${index}`}
                            name={id}
                            value={option.value}
                            required={field.required}
                            checked={value === option.value}
                            onChange={() => onChange(option.value)}
                            className="absolute inset-0 size-full cursor-pointer opacity-0"
                        />
                        {option.hex && (
                            <span
                                aria-hidden="true"
                                className="size-4 shrink-0 rounded-full border border-foreground/20"
                                style={{ backgroundColor: option.hex }}
                            />
                        )}
                        <span className="min-w-0 break-words">
                            {option.label}
                        </span>
                    </label>
                ))}
            </div>
            <InputError id={errorId} message={error} />
        </fieldset>
    );
}
