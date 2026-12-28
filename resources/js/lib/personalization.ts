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
