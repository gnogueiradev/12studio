/**
 * O codigo postal portugues na forma 1234-567, enquanto se escreve. O teclado
 * numerico do iPhone (inputMode="numeric") nao tem o "-", e o servidor so
 * aceita 1234-567: os digitos ganham o hifen depois do quarto, e o que nao e
 * digito sai. O servidor normaliza o mesmo (PostalCode::normalize, em PHP).
 */
export function formatPostalCode(value: string): string {
    const digits = value.replace(/\D/g, '').slice(0, 7);

    return digits.length > 4
        ? `${digits.slice(0, 4)}-${digits.slice(4)}`
        : digits;
}
