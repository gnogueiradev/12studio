import InputError from '@/components/input-error';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { useT } from '@/lib/i18n';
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
 * texto e número num `Input`, escolha num `select` nativo e nota numa
 * `textarea` com contador. Não desenha o `fieldset`: isso é de quem o usa.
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
            {fields.map((field) => {
                const id = `${idPrefix}-${field.key}`;
                const hintId = `${id}-hint`;
                const value = values[field.key] ?? '';
                const error = errors[`${errorPrefix}${field.key}`];
                const set = (next: string) =>
                    onChange({ ...values, [field.key]: next });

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
                                aria-describedby={
                                    field.maxLength ? hintId : undefined
                                }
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
                                aria-describedby={
                                    field.maxLength ? hintId : undefined
                                }
                                className="h-11"
                                value={value}
                                onChange={(event) => set(event.target.value)}
                            />
                        )}

                        {field.type !== 'choice' && field.maxLength && (
                            <p
                                id={hintId}
                                className="text-xs text-muted-foreground"
                            >
                                {field.type === 'note'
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
                        <InputError message={error} />
                    </div>
                );
            })}
        </>
    );
}
