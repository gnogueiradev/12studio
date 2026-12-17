import { describe, expect, it } from 'vitest';
import { formatPostalCode } from '@/lib/postal-code';

// O teclado numerico do iPhone nao tem o "-": o hifen entra sozinho.
describe('formatPostalCode', () => {
    it('adds the hyphen after the fourth digit', () => {
        expect(formatPostalCode('4400')).toBe('4400');
        expect(formatPostalCode('44001')).toBe('4400-1');
        expect(formatPostalCode('4400123')).toBe('4400-123');
    });

    it('keeps a code typed or pasted with the hyphen or spaces', () => {
        expect(formatPostalCode('4400-123')).toBe('4400-123');
        expect(formatPostalCode('4400 123')).toBe('4400-123');
        expect(formatPostalCode(' 4400-123 Gaia')).toBe('4400-123');
    });

    it('never grows past seven digits', () => {
        expect(formatPostalCode('44001234')).toBe('4400-123');
    });

    it('lets the customer delete back past the hyphen', () => {
        expect(formatPostalCode('4400-')).toBe('4400');
        expect(formatPostalCode('')).toBe('');
    });
});
