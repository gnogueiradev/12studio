import { describe, expect, it } from 'vitest';
import { coversPostalCode } from '@/lib/hand-delivery';

// A mesma regra do HandDelivery::covers (PHP): 4 digitos cobrem o prefixo,
// 7 so a si proprios, e so um codigo completo conta.
describe('coversPostalCode', () => {
    const list = ['4400', '4405', '4430-001'];

    it('covers every address under a 4-digit prefix', () => {
        expect(coversPostalCode('4400-123', list)).toBe(true);
        expect(coversPostalCode('4405-999', list)).toBe(true);
    });

    it('covers a 7-digit code only exactly', () => {
        expect(coversPostalCode('4430-001', list)).toBe(true);
        expect(coversPostalCode('4430-002', list)).toBe(false);
    });

    it('ignores surrounding spaces', () => {
        expect(coversPostalCode('  4400-123 ', list)).toBe(true);
    });

    it('needs a complete code', () => {
        expect(coversPostalCode('4400', list)).toBe(false);
        expect(coversPostalCode('4400-12', list)).toBe(false);
        expect(coversPostalCode('4400123', list)).toBe(false);
        expect(coversPostalCode('', list)).toBe(false);
    });

    it('does not let a prefix match a longer one', () => {
        expect(coversPostalCode('4401-123', ['440'])).toBe(false);
        expect(coversPostalCode('1000-100', list)).toBe(false);
    });
});
