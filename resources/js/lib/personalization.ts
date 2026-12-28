import type { PersonalizationField } from '@/types/shop';

const filled = (value: string | undefined) => (value ?? '').trim() !== '';

/**
 * Se o que está escrito paga a sobretaxa: a mesma regra do servidor
 * (PersonalizationSchema::chargesSurcharge), em que as notas nunca pagam.
 * Só serve para mostrar o total; o preço cobrado é sempre o do servidor.
 */
export function chargesSurcharge(
    fields: PersonalizationField[],
    values: Record<string, string>,
): boolean {
    return fields.some(
        (field) => field.type !== 'note' && filled(values[field.key]),
    );
}

/**
 * Se a peça é feita com o que o cliente escreve (um nome, um número). Escolher
 * entre opções da loja (uma cor) não é personalizar: não tira o direito de
 * livre resolução.
 */
export function isPersonalized(fields: PersonalizationField[]): boolean {
    return fields.some(
        (field) => field.type === 'text' || field.type === 'number',
    );
}

/** Os campos obrigatórios por preencher, pela ordem da página. */
export function missingFields(
    fields: PersonalizationField[],
    values: Record<string, string>,
): PersonalizationField[] {
    return fields.filter(
        (field) => field.required && !filled(values[field.key]),
    );
}

/** O primeiro campo que está diferente do que se guardou, se houver. */
export function changedField(
    fields: PersonalizationField[],
    saved: Record<string, string>,
    values: Record<string, string>,
): PersonalizationField | undefined {
    return fields.find(({ key }) => (values[key] ?? '') !== (saved[key] ?? ''));
}

/** Põe o cliente num campo, ao centro do ecrã. */
export function focusField(id: string): boolean {
    const input = document.getElementById(id);

    if (!input) {
        return false;
    }

    input.focus({ preventScroll: true });
    input.scrollIntoView({ block: 'center', behavior: 'smooth' });

    return true;
}

/**
 * Leva o cliente ao primeiro campo com erro. Num telemóvel com a barra fixa,
 * o erro podia ficar fora do ecrã e o botão parecia não fazer nada.
 */
export function focusFirstError(
    fields: PersonalizationField[],
    errors: Record<string, string>,
    idPrefix: string,
): boolean {
    const field = fields.find((item) => errors[`personalization.${item.key}`]);

    return field !== undefined && focusField(`${idPrefix}-${field.key}`);
}

/** Acima disto os botões enchiam o ecrã do telemóvel: volta a lista nativa. */
export const MAX_CHIPS = 12;

/** Os campos que esta variante pede (o servidor faz a mesma escolha). */
export function fieldsForVariant(
    fields: PersonalizationField[],
    variantId: number | null,
): PersonalizationField[] {
    return fields.filter(
        ({ variantIds }) =>
            !variantIds || variantId === null || variantIds.includes(variantId),
    );
}

const allColours = ({ type, options = [] }: PersonalizationField) =>
    type === 'choice' &&
    options.length > 0 &&
    options.every((option) => !!option.hex);

const sameOptions = (a: PersonalizationField, b: PersonalizationField) =>
    a.options?.length === b.options?.length &&
    !!a.options?.every(({ value }, i) => value === b.options?.[i].value);

/**
 * Campos seguidos que perguntam a mesma cor (as três renas do conjunto)
 * juntam-se num grupo; os outros ficam cada um no seu.
 */
export function groupFields(
    fields: PersonalizationField[],
): PersonalizationField[][] {
    const groups: PersonalizationField[][] = [];

    for (const field of fields) {
        const group = groups.at(-1);

        if (group && allColours(field) && sameOptions(group[0], field)) {
            group.push(field);
        } else {
            groups.push([field]);
        }
    }

    return groups;
}

/** Um grupo que se escolhe na paleta: vários campos, ou um com muitas cores. */
export function isPalette(group: PersonalizationField[]): boolean {
    return (
        allColours(group[0]) &&
        (group.length > 1 || (group[0].options ?? []).length > MAX_CHIPS)
    );
}

/** Os erros sem os dos campos em que se acabou de mexer. */
export function errorsAfterChange(
    errors: Record<string, string>,
    values: Record<string, string>,
    next: Record<string, string>,
): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors).filter(([key]) => {
            const field = key.replace(/^personalization\./, '');

            return field === key || next[field] === values[field];
        }),
    );
}
