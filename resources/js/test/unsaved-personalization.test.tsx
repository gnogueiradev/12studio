import type * as inertia from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import type { MockInstance } from 'vitest';
import { CartDrawer } from '@/components/store/cart-drawer';
import CartPage from '@/pages/store/cart';
import type { CartData } from '@/types/shop';

// O Link é o verdadeiro: é ele que tem de respeitar o clique travado.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({
            props: {
                i18n: {
                    cart: {
                        checkout: 'Finalizar compra',
                        edit_line: 'Corrigir :name',
                        cancel: 'Cancelar',
                        unsaved: 'Guarda ou cancela',
                    },
                },
                currency: 'EUR',
                storefront: { maxQty: 10 },
            },
        }),
        Head: () => null,
    };
});

const cart: CartData = {
    lines: [
        {
            id: 5,
            variantId: 7,
            name: 'Porta-chaves',
            label: null,
            href: '/produtos/porta-chaves',
            image: null,
            qty: 1,
            maxQty: null,
            unitCents: 349,
            surchargeCents: 0,
            lineCents: 349,
            personalization: [{ label: 'Nome', value: 'Mria' }],
            personalizationEdit: {
                fields: [
                    {
                        key: 'nome',
                        label: 'Nome',
                        type: 'text',
                        required: true,
                        maxLength: 10,
                    },
                ],
                values: { nome: 'Mria' },
            },
            mode: 'made_to_order',
            leadDays: null,
            problem: null,
            isGift: false,
        },
    ],
    count: 1,
    subtotalCents: 349,
    discountCents: 0,
    shippingCents: 450,
    totalCents: 799,
    freeShippingLeftCents: 2151,
    promo: null,
    belowMinimum: false,
    canCheckout: true,
    gift: null,
};

let visit: MockInstance<typeof router.visit>;
const checkoutLinks = () =>
    screen.getAllByRole('link', { name: 'Finalizar compra' });
const openEdit = () =>
    userEvent.click(
        screen.getByRole('button', { name: 'Corrigir Porta-chaves' }),
    );

beforeEach(() => {
    // Por teste: o setup.ts repõe os espiões no fim de cada um.
    visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
});

describe('correção por guardar', () => {
    it('trava os dois botões da página e leva o cliente ao campo', async () => {
        render(<CartPage cart={cart} handDeliveryOn={false} />);
        await openEdit();
        await userEvent.type(screen.getByLabelText(/^Nome/), 'a');

        const links = checkoutLinks();
        expect(links).toHaveLength(2);

        for (const link of links) {
            await userEvent.click(link);

            expect(visit).not.toHaveBeenCalled();
            expect(screen.getByRole('alert')).toHaveTextContent(
                'Guarda ou cancela',
            );
            expect(screen.getByLabelText(/^Nome/)).toHaveFocus();
        }
    });

    it('trava também no painel', async () => {
        render(
            <CartDrawer
                open
                onOpenChange={() => {}}
                cart={cart}
                onCart={() => {}}
            />,
        );
        await openEdit();
        await userEvent.type(screen.getByLabelText(/^Nome/), 'a');
        await userEvent.click(checkoutLinks()[0]);

        expect(visit).not.toHaveBeenCalled();
        expect(screen.getByRole('alert')).toBeInTheDocument();
        expect(screen.getByLabelText(/^Nome/)).toHaveFocus();
    });

    it('deixa finalizar sem alterações, ou depois de cancelar', async () => {
        render(<CartPage cart={cart} handDeliveryOn={false} />);

        // Aberta mas igual ao que está guardado: não há nada a perder.
        await openEdit();
        await userEvent.click(checkoutLinks()[0]);
        expect(visit).toHaveBeenCalledTimes(1);

        await userEvent.type(screen.getByLabelText(/^Nome/), 'a');
        await userEvent.click(checkoutLinks()[0]);
        expect(visit).toHaveBeenCalledTimes(1);

        await userEvent.click(screen.getByRole('button', { name: 'Cancelar' }));
        await userEvent.click(checkoutLinks()[0]);
        expect(visit).toHaveBeenCalledTimes(2);
        expect(screen.queryByRole('alert')).not.toBeInTheDocument();
    });
});
