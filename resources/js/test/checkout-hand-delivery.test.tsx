import type * as inertia from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import CheckoutPage from '@/pages/store/checkout';
import type {
    CartData,
    CheckoutFormData,
    HandDeliveryData,
} from '@/types/shop';

// A pagina verdadeira com o useForm verdadeiro do Inertia: so se trocam o
// usePage (as props partilhadas que o Laravel mandaria), o Head e o Link, e
// o pedido ao servidor e apanhado no router.post para ver o que seguiria.
vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({
            props: {
                // So o texto do "Pagar", para ver o total; o resto mostra a chave.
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

const HAND: NonNullable<HandDeliveryData> = {
    postalCodes: ['4400', '4405', '4410'],
    shippingCents: 450,
    minimumCents: 50,
    freeAboveCents: 2500,
};

// O /finalizar guarda o que se escreveu num rascunho em memória, pelo
// carrinho: cada teste leva um carrinho novo para não herdar o do anterior.
let nextLineId = 1;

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

type Sent = {
    url: string;
    data: CheckoutFormData;
    options: { onError?: (errors: Record<string, string>) => void };
};

function renderCheckout({
    shown = cart(),
    postalCode = '',
    handDelivery = HAND,
}: {
    shown?: CartData;
    postalCode?: string;
    handDelivery?: HandDeliveryData;
} = {}) {
    const sent: Sent[] = [];
    vi.spyOn(router, 'post').mockImplementation(((
        url: string,
        data: CheckoutFormData,
        options: Sent['options'],
    ) => {
        sent.push({ url, data, options });
    }) as unknown as typeof router.post);

    render(
        <CheckoutPage
            cart={shown}
            customer={
                postalCode === ''
                    ? null
                    : {
                          name: 'Ana',
                          email: 'ana@example.test',
                          phone: '912345678',
                          nif: '',
                          line1: 'Rua de cima, 1',
                          line2: '',
                          postal_code: postalCode,
                          city: 'Gaia',
                          delivery: 'post',
                          contact_preference: '',
                          expected_gift_variant_id: 0,
                      }
            }
            account={null}
            email_given="ana@example.test"
            reminder={{ offered: false, mode: 'opt_in', checked: false }}
            marketing_opt_out={false}
            multibanco_notice={null}
            countries={[]}
            handDelivery={handDelivery}
        />,
    );

    return { sent, user: userEvent.setup() };
}

const handRadio = () =>
    screen.queryByRole('radio', { name: /^checkout\.delivery\.hand/ });
const postRadio = () =>
    screen.getByRole('radio', { name: /^checkout\.delivery\.post/ });
const contactRadio = (option: string) =>
    screen.getByRole('radio', { name: `checkout.delivery.contact.${option}` });
const payButton = () => screen.getAllByRole('button', { name: /^Pagar/ })[0];
const continueButton = () =>
    screen.getAllByRole('button', { name: /^checkout\.continue/ })[0];

/** Do 2.º passo (a entrega) para o 3.º (o pagamento). */
async function toPayment(user: ReturnType<typeof userEvent.setup>) {
    await user.click(continueButton());
}

// Com o email já dado, a página abre no 2.º passo, o da entrega.
beforeEach(() => {
    window.history.replaceState(null, '', '/finalizar');
});

async function typePostalCode(
    user: ReturnType<typeof userEvent.setup>,
    code: string,
) {
    const field = screen.getByLabelText('checkout.postal_code');
    await user.clear(field);
    await user.type(field, code);
}

describe('checkout: hand delivery in Gaia', () => {
    it('offers the choice only inside the zone, with hand delivery marked', async () => {
        const { user } = renderCheckout();

        expect(handRadio()).toBeNull();

        await typePostalCode(user, '4400-123');
        expect(handRadio()).toBeChecked();
        expect(contactRadio('whatsapp')).not.toBeChecked();

        await typePostalCode(user, '1000-100');
        expect(handRadio()).toBeNull();
    });

    it('starts with hand delivery marked when the saved address is in the zone', () => {
        renderCheckout({ postalCode: '4405-001' });

        expect(handRadio()).toBeChecked();
    });

    it('stays hidden when hand delivery is switched off', async () => {
        const { user } = renderCheckout({ handDelivery: null });

        await typePostalCode(user, '4400-123');

        expect(handRadio()).toBeNull();
    });

    it('shows the total without postage while hand delivery is chosen', async () => {
        const { user } = renderCheckout({ postalCode: '4400-123' });

        await user.click(contactRadio('whatsapp'));
        await toPayment(user);
        expect(payButton()).toHaveAccessibleName(/20,00/);
    });

    it('shows the total with postage when post is chosen', async () => {
        const { user } = renderCheckout({ postalCode: '4400-123' });

        await user.click(postRadio());
        await toPayment(user);
        expect(payButton()).toHaveAccessibleName(/24,50/);
    });

    it('does not pay with hand delivery until a contact is chosen', async () => {
        const { sent, user } = renderCheckout({ postalCode: '4400-123' });

        await toPayment(user);

        expect(screen.queryByRole('button', { name: /^Pagar/ })).toBeNull();
        expect(sent).toHaveLength(0);
        expect(
            screen.getByText('checkout.delivery.contact_required'),
        ).toBeInTheDocument();
    });

    it('sends hand delivery, the contact and the total without postage', async () => {
        const { sent, user } = renderCheckout({ postalCode: '4400-123' });

        await user.click(contactRadio('whatsapp'));
        await toPayment(user);
        await user.click(payButton());

        expect(sent).toHaveLength(1);
        expect(sent[0].url).toContain('/finalizar/pagar');
        expect(sent[0].data).toMatchObject({
            delivery: 'hand',
            contact_preference: 'whatsapp',
            expected_total_cents: 2000,
        });
    });

    it('sends post without a contact and with postage when post is chosen', async () => {
        const { sent, user } = renderCheckout({ postalCode: '4400-123' });

        await user.click(contactRadio('phone'));
        await user.click(postRadio());
        await toPayment(user);
        await user.click(payButton());

        expect(sent).toHaveLength(1);
        expect(sent[0].data).toMatchObject({
            delivery: 'post',
            contact_preference: '',
            expected_total_cents: 2450,
        });
    });

    it('below the Stripe minimum, disables hand delivery and sends post', async () => {
        // Um codigo de 19,80 €: sem os portes ficavam 0,20 €.
        const { sent, user } = renderCheckout({
            postalCode: '4400-123',
            shown: cart({ discountCents: 1980, totalCents: 470 }),
        });

        expect(handRadio()).toBeDisabled();
        expect(handRadio()).not.toBeChecked();
        expect(postRadio()).toBeChecked();

        await toPayment(user);
        await user.click(payButton());

        expect(sent).toHaveLength(1);
        expect(sent[0].data).toMatchObject({
            delivery: 'post',
            contact_preference: '',
            expected_total_cents: 470,
        });
    });

    it('shows a delivery error next to Pay when the choice is not on the page', async () => {
        const { sent, user } = renderCheckout({ postalCode: '1000-100' });

        await toPayment(user);
        await user.click(payButton());
        sent[0].options.onError?.({
            delivery: 'A entrega em mão já não está disponível.',
        });

        const alert = await screen.findByText(
            'A entrega em mão já não está disponível.',
        );
        expect(alert).toHaveAttribute('id', 'checkout-pay-error');
    });

    it('shows a delivery error inside the choice while it is on the page', async () => {
        const { sent, user } = renderCheckout({ postalCode: '4400-123' });

        await user.click(contactRadio('email'));
        await toPayment(user);
        await user.click(payButton());
        sent[0].options.onError?.({ delivery: 'Fora da zona.' });

        // Um erro de um campo do 2.º passo leva de volta à escolha.
        const group = await screen.findByRole('group', {
            name: 'checkout.delivery.title',
        });
        expect(
            await within(group).findByText('Fora da zona.'),
        ).toBeInTheDocument();
    });
});
