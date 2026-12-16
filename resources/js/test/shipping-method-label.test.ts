import { describe, expect, it } from 'vitest';
import { shippingMethodLabel } from '@/lib/shipping-method-label';

// A montra so grava o nome do metodo na entrega em mao; no correio a escolha
// fica so em deliveryMethod e o ecra da encomenda tem de a mostrar na mesma.
describe('shippingMethodLabel', () => {
    it('keeps a name written on the order', () => {
        expect(
            shippingMethodLabel({
                shippingMethodName: 'CTT Expresso',
                deliveryMethod: 'post',
                salesChannel: 'website',
            }),
        ).toBe('CTT Expresso');
    });

    it('names the post when the store left it empty', () => {
        expect(
            shippingMethodLabel({
                shippingMethodName: null,
                deliveryMethod: 'post',
                salesChannel: 'website',
            }),
        ).toBe('Envio por correio');
    });

    it('treats a blank name as empty', () => {
        expect(
            shippingMethodLabel({
                shippingMethodName: '  ',
                deliveryMethod: 'post',
                salesChannel: 'website',
            }),
        ).toBe('Envio por correio');
    });

    it('does not guess for orders from other channels', () => {
        for (const salesChannel of ['manual', 'vinted', 'instagram', 'etsy']) {
            expect(
                shippingMethodLabel({
                    shippingMethodName: null,
                    deliveryMethod: 'post',
                    salesChannel,
                }),
            ).toBeNull();
        }
    });
});
