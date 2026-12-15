/**
 * Um codigo de 4 digitos ("4400") cobre todas as moradas com esse prefixo; um
 * de 7 ("4400-123") so a si proprio. A mesma regra do HandDelivery::covers
 * (PHP); o servidor decide de verdade, isto so mostra ou esconde a escolha.
 */
export function coversPostalCode(postalCode: string, list: string[]): boolean {
    const code = postalCode.trim();

    if (!/^\d{4}-\d{3}$/.test(code)) {
        return false;
    }

    return list.some(
        (entry) =>
            entry === code ||
            (entry.length === 4 && code.startsWith(`${entry}-`)),
    );
}
