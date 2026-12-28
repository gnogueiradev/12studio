import type * as inertia from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import CheckoutPage from '@/pages/store/checkout';
import type { CartData } from '@/types/shop';

// A página verdadeira: só se trocam o usePage (as props partilhadas que o
// Laravel mandaria), o Head e o Link. As chaves de tradução aparecem tal e qual.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({
            props: {
                i18n: { checkout: { pay: 'Pagar :amount' } },
                currency: 'EUR',
                storefront: {},
            },
        }),
        Head: () => null,
        Link: ({ href, children }: { href: string; children: ReactNode }) => (
            <a href={href}>{children}</a>
        ),
    };
});

// O /finalizar guarda um rascunho em memória por carrinho: um carrinho novo
// por teste para não herdar o do anterior.
let nextLineId = 5000;

/** 20,00 € de artigos + 4,50 € de portes. */
function cart(overrides: Partial<CartData> = {}): CartData {
    return {
        lines: [
            {
                id: nextLineId++,
                variantId: 1,
                name: 'Vaso ondulado',
                label: null,
                href: '/produtos/vaso',
                image: null,
                qty: 1,
                maxQty: null,
                unitCents: 2000,
                surchargeCents: 0,
                lineCents: 2000,
                personalization: [],
                personalizationEdit: null,
                mode: 'in_stock',
                leadDays: null,
                problem: null,
                isGift: false,
            },
        ],
        count: 1,
        subtotalCents: 2000,
        discountCents: 0,
        shippingCents: 450,
        totalCents: 2450,
        freeShippingLeftCents: 500,
        promo: null,
        belowMinimum: false,
        canCheckout: true,
        gift: null,
        ...overrides,
    };
}

function renderCheckout(emailGiven: string | null, shown = cart()) {
    render(
        <CheckoutPage
            cart={shown}
            customer={
                emailGiven === null
                    ? null
                    : {
                          name: 'Ana',
                          email: emailGiven,
                          phone: '912345678',
                          nif: '',
                          line1: 'Rua de cima, 1',
                          line2: '',
                          postal_code: '1000-100',
                          city: 'Lisboa',
                          delivery: 'post',
                          contact_preference: '',
                          expected_gift_variant_id: 0,
                      }
            }
            account={null}
            email_given={emailGiven}
            reminder={{ offered: true, checked: false }}
            multibanco_notice={null}
            countries={[]}
            handDelivery={null}
        />,
    );
}

const summary = () =>
    screen.getByRole('complementary', { name: 'cart.summary' });

beforeEach(() => {
    window.history.replaceState(null, '', '/finalizar');
});

describe('checkout: postage only after the email', () => {
    it('hides the postage and leaves it out of the total on step 1', () => {
        renderCheckout(null);

        expect(screen.getByLabelText('checkout.email')).toBeInTheDocument();
        expect(
            within(summary()).getByText('cart.shipping_next_step'),
        ).toBeInTheDocument();
        // Nem o valor dos portes nem um total que os leve, em lado nenhum.
        expect(screen.queryAllByText(/4,50/)).toHaveLength(0);
        expect(screen.queryAllByText(/24,50/)).toHaveLength(0);
        expect(screen.getAllByText(/20,00/).length).toBeGreaterThan(0);
    });

    it('still says free when the order already ships free', () => {
        renderCheckout(
            null,
            cart({
                shippingCents: 0,
                totalCents: 2000,
                freeShippingLeftCents: 0,
            }),
        );

        expect(within(summary()).getByText('cart.free')).toBeInTheDocument();
        expect(screen.queryByText('cart.shipping_next_step')).toBeNull();
    });

    it('shows the postage and the full total once the email was given', () => {
        renderCheckout('ana@example.test');

        expect(screen.queryByLabelText('checkout.email')).toBeNull();
        expect(within(summary()).getByText(/^4,50/)).toBeInTheDocument();
        expect(screen.getAllByText(/24,50/).length).toBeGreaterThan(0);
        expect(screen.queryByText('cart.shipping_next_step')).toBeNull();
    });
});
