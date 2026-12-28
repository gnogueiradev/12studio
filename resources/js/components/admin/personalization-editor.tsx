import { ArrowDown, ArrowUp, Plus, Trash2 } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { sizeKey } from '@/lib/production';
import type { PersonalizationFieldInput } from '@/types/catalog';

/** O mesmo teto do servidor: PersonalizationSchema::MAX_FIELDS. */
const MAX_FIELDS = 5;
const MAX_OPTIONS = 20;

const TYPE_LABELS: Record<PersonalizationFieldInput['type'], string> = {
    text: 'Texto curto',
    number: 'Número',
    choice: 'Escolha',
    note: 'Nota (só informa)',
};

/** `onSale` falso: só há variantes arquivadas com este tamanho. */
export type FieldSize = { label: string; onSale: boolean };

type Props = {
    fields: PersonalizationFieldInput[];
    surcharge: string;
    /** Os tamanhos das variantes do produto (vazio ao criar). */
    sizes?: FieldSize[];
    onChange: (fields: PersonalizationFieldInput[], surcharge: string) => void;
    /** Erros do Inertia, com chaves como `personalization_fields.0.label`. */
    errors: Record<string, string | undefined>;
};

/** Sem campos que cobrem sobretaxa (so notas, ou nenhum), a sobretaxa limpa-se. */
function keepSurcharge(
    fields: PersonalizationFieldInput[],
    surcharge: string,
): string {
    return fields.some((field) => field.type !== 'note') ? surcharge : '';
}

function emptyField(): PersonalizationFieldInput {
    return {
        label: '',
        type: 'text',
        required: false,
        maxLength: null,
        options: [],
        sizes: [],
    };
}

/**
 * Os campos que o cliente preenche na página do produto (nome gravado, letra,
 * nota...). Uma chave que já existe nunca se mostra nem se edita: é ela que
 * liga as traduções e as encomendas antigas ao campo.
 */
export function PersonalizationEditor({
    fields,
    surcharge,
    sizes = [],
    onChange: emit,
    errors,
}: Props) {
    const onChange = (next: PersonalizationFieldInput[], value: string) =>
        emit(next, keepSurcharge(next, value));

    const update = (index: number, patch: Partial<PersonalizationFieldInput>) =>
        onChange(
            fields.map((field, i) =>
                i === index ? { ...field, ...patch } : field,
            ),
            surcharge,
        );

    const move = (index: number, by: -1 | 1) => {
        const target = index + by;

        if (target < 0 || target >= fields.length) {
            return;
        }

        const next = [...fields];
        [next[index], next[target]] = [next[target], next[index]];
        onChange(next, surcharge);
    };

    const remove = (index: number) =>
        onChange(
            fields.filter((_, i) => i !== index),
            surcharge,
        );

    const hasChargeable = fields.some((field) => field.type !== 'note');

    return (
        <div className="flex flex-col gap-4">
            <p className="text-sm text-muted-foreground">
                Campos que o cliente preenche antes de pôr o produto no
                carrinho, por exemplo o nome a gravar. Sem campos, o produto não
                é personalizável.
            </p>

            <InputError message={errors.personalization_fields} />

            {fields.map((field, index) => {
                const base = `personalization_fields.${index}`;
                const id = `pers-${index}`;
                const showLength =
                    field.type === 'text' || field.type === 'note';

                return (
                    <fieldset
                        key={index}
                        className="grid gap-3 rounded-xl border border-border/60 p-4"
                    >
                        <legend className="px-1 text-xs font-semibold text-muted-foreground">
                            Campo {index + 1}
                        </legend>

                        <div className="grid gap-3 sm:grid-cols-[minmax(0,1fr)_minmax(0,12rem)]">
                            <div className="grid gap-2">
                                <Label htmlFor={`${id}-label`}>Rótulo</Label>
                                <Input
                                    id={`${id}-label`}
                                    maxLength={60}
                                    placeholder="ex.: Nome a gravar"
                                    value={field.label}
                                    onChange={(event) =>
                                        update(index, {
                                            label: event.target.value,
                                        })
                                    }
                                />
                                <InputError message={errors[`${base}.label`]} />
                            </div>

                            <div className="grid gap-2">
                                <Label htmlFor={`${id}-type`}>Tipo</Label>
                                <Select
                                    value={field.type}
                                    onValueChange={(value) =>
                                        update(index, {
                                            type: value as PersonalizationFieldInput['type'],
                                        })
                                    }
                                >
                                    <SelectTrigger
                                        id={`${id}-type`}
                                        className="w-full"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {Object.entries(TYPE_LABELS).map(
                                            ([value, label]) => (
                                                <SelectItem
                                                    key={value}
                                                    value={value}
                                                >
                                                    {label}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors[`${base}.type`]} />
                            </div>
                        </div>

                        <div className="flex flex-wrap items-end gap-x-6 gap-y-3">
                            <label className="flex items-center gap-2 text-sm">
                                <Checkbox
                                    checked={field.required}
                                    onCheckedChange={(checked) =>
                                        update(index, {
                                            required: checked === true,
                                        })
                                    }
                                />
                                Obrigatório
                            </label>

                            {showLength && (
                                <div className="grid gap-2">
                                    <Label htmlFor={`${id}-max`}>
                                        Máximo de caracteres
                                    </Label>
                                    <Input
                                        id={`${id}-max`}
                                        type="number"
                                        min={1}
                                        max={200}
                                        placeholder={
                                            field.type === 'note' ? '200' : '40'
                                        }
                                        value={field.maxLength ?? ''}
                                        onChange={(event) =>
                                            update(index, {
                                                maxLength:
                                                    event.target.value === ''
                                                        ? null
                                                        : Number(
                                                              event.target
                                                                  .value,
                                                          ),
                                            })
                                        }
                                        className="w-32 tabular-nums"
                                    />
                                    <InputError
                                        message={errors[`${base}.maxLength`]}
                                    />
                                </div>
                            )}
                        </div>

                        {field.type === 'choice' && (
                            <div className="grid gap-2">
                                <span className="text-sm font-medium">
                                    Opções (2 a {MAX_OPTIONS})
                                </span>

                                {field.options.map((option, optionIndex) => (
                                    <div
                                        key={optionIndex}
                                        className="grid gap-1"
                                    >
                                        <div className="flex items-center gap-2">
                                            <Input
                                                aria-label={`Opção ${optionIndex + 1} do campo ${index + 1}`}
                                                maxLength={60}
                                                readOnly={option.locked}
                                                value={option.value}
                                                onChange={(event) =>
                                                    update(index, {
                                                        options:
                                                            field.options.map(
                                                                (o, j) =>
                                                                    j ===
                                                                    optionIndex
                                                                        ? {
                                                                              ...o,
                                                                              value: event
                                                                                  .target
                                                                                  .value,
                                                                          }
                                                                        : o,
                                                            ),
                                                    })
                                                }
                                            />
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="icon"
                                                aria-label={`Remover a opção ${option.value || optionIndex + 1}`}
                                                onClick={() =>
                                                    update(index, {
                                                        options:
                                                            field.options.filter(
                                                                (_, j) =>
                                                                    j !==
                                                                    optionIndex,
                                                            ),
                                                    })
                                                }
                                            >
                                                <Trash2 aria-hidden="true" />
                                            </Button>
                                        </div>
                                        {option.locked && (
                                            <span className="text-xs text-muted-foreground">
                                                Para mudar o nome, remove e
                                                acrescenta outra.
                                            </span>
                                        )}
                                        <InputError
                                            message={
                                                errors[
                                                    `${base}.options.${optionIndex}.value`
                                                ]
                                            }
                                        />
                                    </div>
                                ))}

                                <InputError
                                    message={errors[`${base}.options`]}
                                />

                                <div>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        disabled={
                                            field.options.length >= MAX_OPTIONS
                                        }
                                        onClick={() =>
                                            update(index, {
                                                options: [
                                                    ...field.options,
                                                    {
                                                        value: '',
                                                        locked: false,
                                                    },
                                                ],
                                            })
                                        }
                                    >
                                        <Plus aria-hidden="true" />
                                        Acrescentar opção
                                    </Button>
                                </div>
                            </div>
                        )}

                        <FieldSizes
                            sizes={sizes}
                            selected={field.sizes}
                            onChange={(next) => update(index, { sizes: next })}
                            error={
                                Object.entries(errors).find(([key]) =>
                                    key.startsWith(`${base}.sizes`),
                                )?.[1]
                            }
                        />

                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={index === 0}
                                aria-label={`Subir o campo ${index + 1}`}
                                onClick={() => move(index, -1)}
                            >
                                <ArrowUp aria-hidden="true" />
                                Subir
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                disabled={index === fields.length - 1}
                                aria-label={`Descer o campo ${index + 1}`}
                                onClick={() => move(index, 1)}
                            >
                                <ArrowDown aria-hidden="true" />
                                Descer
                            </Button>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                aria-label={`Remover o campo ${index + 1}`}
                                onClick={() => remove(index)}
                            >
                                <Trash2 aria-hidden="true" />
                                Remover
                            </Button>
                        </div>
                    </fieldset>
                );
            })}

            <div>
                <Button
                    type="button"
                    variant="outline"
                    disabled={fields.length >= MAX_FIELDS}
                    onClick={() =>
                        onChange([...fields, emptyField()], surcharge)
                    }
                >
                    <Plus aria-hidden="true" />
                    Acrescentar campo
                </Button>
                {fields.length >= MAX_FIELDS && (
                    <span className="ml-3 text-xs text-muted-foreground">
                        No máximo {MAX_FIELDS} campos.
                    </span>
                )}
            </div>

            {!hasChargeable && errors.personalization_surcharge && (
                <InputError message={errors.personalization_surcharge} />
            )}

            {hasChargeable && (
                <div className="grid max-w-56 gap-2">
                    <Label htmlFor="product-personalization-surcharge">
                        Sobretaxa (com IVA, em euros)
                    </Label>
                    <Input
                        id="product-personalization-surcharge"
                        type="number"
                        step="0.01"
                        min={0}
                        max={50}
                        placeholder="opcional"
                        value={surcharge}
                        onChange={(event) =>
                            onChange(fields, event.target.value)
                        }
                        className="tabular-nums"
                    />
                    <span className="text-xs text-muted-foreground">
                        Soma-se ao preço quando o cliente preenche algum campo
                        (as notas não contam). Entre 0 e 50 euros.
                    </span>
                    <InputError message={errors.personalization_surcharge} />
                </div>
            )}
        </div>
    );
}

/**
 * "Só nestes tamanhos": as cores de um conjunto não se perguntam a quem
 * compra a peça sozinha. Só aparece quando há por onde escolher, ou quando o
 * campo ficou ligado a um tamanho que entretanto mudou de nome (para se poder
 * desligar: enquanto nenhum existir, a loja mostra o campo em todos).
 */
function FieldSizes({
    sizes,
    selected,
    onChange,
    error,
}: {
    sizes: FieldSize[];
    selected: string[];
    onChange: (sizes: string[]) => void;
    error?: string;
}) {
    const keys = sizes.map(({ label }) => sizeKey(label));
    const gone = selected.filter((size) => !keys.includes(sizeKey(size)));

    // Um tamanho só com variantes arquivadas continua a contar: o campo fica
    // escondido em vez de passar para a peça sozinha. Quem trocou o conjunto
    // por outro com outro nome tem de o ver aqui.
    const note = (size: string) => {
        if (gone.includes(size)) {
            return 'já não existe';
        }

        return sizes.some(({ label, onSale }) => label === size && !onSale)
            ? 'arquivado'
            : null;
    };

    if (sizes.length < 2 && selected.length === 0) {
        return null;
    }

    return (
        <fieldset className="grid gap-2">
            <legend className="mb-2 text-sm font-medium">
                Só nestes tamanhos
            </legend>
            <div className="flex flex-wrap gap-x-6 gap-y-2">
                {[...sizes.map(({ label }) => label), ...gone].map((size) => {
                    const key = sizeKey(size);
                    const checked = selected.some(
                        (item) => sizeKey(item) === key,
                    );

                    return (
                        <label
                            key={key}
                            className="flex items-center gap-2 text-sm"
                        >
                            <Checkbox
                                checked={checked}
                                onCheckedChange={(next) =>
                                    onChange(
                                        next === true
                                            ? [...selected, size]
                                            : selected.filter(
                                                  (item) =>
                                                      sizeKey(item) !== key,
                                              ),
                                    )
                                }
                            />
                            {size}
                            {note(size) && (
                                <span className="text-muted-foreground">
                                    ({note(size)})
                                </span>
                            )}
                        </label>
                    );
                })}
            </div>
            <span className="text-xs text-muted-foreground">
                Sem nenhum marcado, o campo aparece em todos.
            </span>
            <InputError message={error} />
        </fieldset>
    );
}
