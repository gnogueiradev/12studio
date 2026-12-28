import type * as inertia from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import CheckoutPage from '@/pages/store/checkout';
import type { CartData } from '@/types/shop';

// A pagina verdadeira com o useForm verdadeiro do Inertia: so se trocam o
// usePage (as props partilhadas que o Laravel mandaria), o Head e o Link, e
// o pedido ao servidor e apanhado no router.post para ver o que seguiria.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({
            props: {
                // So o texto do "Pagar"; o resto mostra a chave.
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

// O /finalizar guarda o que se escreveu num rascunho em memória, pelo
// carrinho: cada teste leva um carrinho novo para não herdar o do anterior.
let nextLineId = 1000;

function cart(): CartData {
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
                personalizationEdit: null,
                lineCents: 2000,
                personalization: [],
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
    };
}

type Sent = { url: string; data: Record<string, unknown> };

/**
 * Sem `emailGiven`, a página abre no 1.º passo; com ele e uma morada, no
 * 2.º, de onde o "Continuar" leva ao pagamento.
 */
function renderCheckout({
    emailGiven = null,
    signedIn = false,
    reminder = { offered: true, checked: false },
}: {
    emailGiven?: string | null;
    signedIn?: boolean;
    reminder?: { offered: boolean; checked: boolean };
} = {}) {
    const sent: Sent[] = [];
    vi.spyOn(router, 'post').mockImplementation(((
        url: string,
        data: Record<string, unknown>,
    ) => {
        sent.push({ url, data });
    }) as unknown as typeof router.post);

    render(
        <CheckoutPage
            cart={cart()}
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
            account={
                signedIn && emailGiven !== null ? { email: emailGiven } : null
            }
            email_given={emailGiven}
            reminder={reminder}
            multibanco_notice={null}
            countries={[]}
            handDelivery={null}
        />,
    );

    return { sent, user: userEvent.setup() };
}

const continueButton = () =>
    screen.getAllByRole('button', { name: /^checkout\.continue/ })[0];

beforeEach(() => {
    window.history.replaceState(null, '', '/finalizar');
});

describe('checkout: the news, offers and reminders box', () => {
    it('shows only the email field and the unticked box on step 1', () => {
        renderCheckout();

        const boxes = screen.getAllByRole('checkbox');
        expect(boxes).toHaveLength(1);
        expect(boxes[0]).toHaveAccessibleName('checkout.reminder.opt_in');
        expect(boxes[0]).not.toBeChecked();
        expect(screen.getByLabelText('checkout.email')).toBeInTheDocument();
        expect(screen.queryByText(/checkout\.email_help/)).toBeNull();
        expect(
            screen.queryByText(/checkout\.reminder\.opt_in_note/),
        ).toBeNull();
    });

    it('continues with the box unticked', async () => {
        const { sent, user } = renderCheckout();

        await user.type(
            screen.getByLabelText('checkout.email'),
            'ana@example.test',
        );
        await user.click(continueButton());

        expect(sent).toHaveLength(1);
        expect(sent[0].url).toContain('/finalizar/email');
        expect(sent[0].data).toEqual({
            email: 'ana@example.test',
            reminder: false,
        });
        expect(sent[0].data).not.toHaveProperty('reminder_mode');
    });

    it('sends reminder true without a mode when ticked', async () => {
        const { sent, user } = renderCheckout();

        await user.type(
            screen.getByLabelText('checkout.email'),
            'ana@example.test',
        );
        await user.click(
            screen.getByRole('checkbox', { name: 'checkout.reminder.opt_in' }),
        );
        await user.click(continueButton());

        expect(sent).toHaveLength(1);
        expect(sent[0].data).toEqual({
            email: 'ana@example.test',
            reminder: true,
        });
        expect(sent[0].data).not.toHaveProperty('reminder_mode');
    });

    it('has no offers box on the payment step', async () => {
        const { sent, user } = renderCheckout({
            emailGiven: 'ana@example.test',
        });

        await user.click(continueButton());

        expect(screen.queryByText('checkout.marketing_opt_out')).toBeNull();

        await user.click(screen.getByRole('checkbox'));
        await user.click(screen.getAllByRole('button', { name: /^Pagar/ })[0]);

        expect(sent).toHaveLength(1);
        expect(sent[0].url).toContain('/finalizar/pagar');
        expect(sent[0].data).not.toHaveProperty('marketing_opt_out');
        // O "Pagar" leva o estado da caixa do 1.º passo: por marcar.
        expect(sent[0].data).toHaveProperty('newsletter', false);
    });

    it('sends the ticked box with Pay', async () => {
        const { sent, user } = renderCheckout({
            emailGiven: 'ana@example.test',
            reminder: { offered: true, checked: true },
        });

        await user.click(continueButton());
        await user.click(screen.getByRole('checkbox'));
        await user.click(screen.getAllByRole('button', { name: /^Pagar/ })[0]);

        expect(sent).toHaveLength(1);
        expect(sent[0].url).toContain('/finalizar/pagar');
        expect(sent[0].data).toHaveProperty('newsletter', true);
    });

    it('sends newsletter false with Pay when the box is not offered', async () => {
        const { sent, user } = renderCheckout({
            emailGiven: 'ana@example.test',
            reminder: { offered: false, checked: true },
        });

        await user.click(continueButton());
        await user.click(screen.getByRole('checkbox'));
        await user.click(screen.getAllByRole('button', { name: /^Pagar/ })[0]);

        expect(sent).toHaveLength(1);
        expect(sent[0].data).toHaveProperty('newsletter', false);
    });

    it('opens on step 1 for a signed-in customer, with the box unticked', async () => {
        const { sent, user } = renderCheckout({
            emailGiven: 'ana@example.test',
            signedIn: true,
        });

        expect(
            screen.getByRole('heading', { name: 'checkout.steps.contact' }),
        ).toBeInTheDocument();
        const box = screen.getByRole('checkbox', {
            name: 'checkout.reminder.opt_in',
        });
        expect(box).not.toBeChecked();

        await user.click(box);
        await user.click(continueButton());

        expect(sent).toHaveLength(1);
        expect(sent[0].url).toContain('/finalizar/email');
        expect(sent[0].data).toEqual({
            email: 'ana@example.test',
            reminder: true,
        });
        expect(sent[0].data).not.toHaveProperty('reminder_mode');
    });
});
