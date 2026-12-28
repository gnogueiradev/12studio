import type * as inertia from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { BuyBox } from '@/components/store/buy-box';
import { CartLines } from '@/components/store/cart-lines';
import { PersonalizationInputs } from '@/components/store/personalization-inputs';
import { chargesSurcharge } from '@/lib/personalization';
import type { CartLine, PersonalizationField } from '@/types/shop';
import type { ProductDetailData, ProductVariantData } from '@/types/store';

vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({
            props: {
                i18n: {
                    cart: {
                        add: 'Adicionar ao carrinho',
                        no_choice: 'Nenhuma',
                        chars_left: '{1} Resta 1|[0,*] Restam :count',
                        max_length: 'Até :max',
                        edit_line: 'Corrigir :name',
                        save: 'Guardar',
                        errors: {
                            required: 'Preenche :label',
                            choice: 'Escolhe :label',
                        },
                    },
                },
                currency: 'EUR',
                storefront: { maxQty: 10 },
            },
        }),
        Link: ({ href, children }: { href: string; children: ReactNode }) => (
            <a href={href}>{children}</a>
        ),
    };
});

const name: PersonalizationField = {
    key: 'nome',
    label: 'Nome',
    type: 'text',
    required: true,
    maxLength: 10,
};

const letters: PersonalizationField = {
    key: 'letras',
    label: 'Cor das letras',
    type: 'choice',
    required: true,
    maxLength: null,
    options: [
        { value: 'Rosa', label: 'Rosa', hex: '#ffaacc' },
        { value: 'Branco', label: 'Branco', hex: '#ffffff' },
    ],
};

function Inputs({ fields }: { fields: PersonalizationField[] }) {
    const [values, setValues] = useState<Record<string, string>>({});

    return (
        <PersonalizationInputs
            fields={fields}
            values={values}
            onChange={setValues}
            idPrefix="p"
        />
    );
}

beforeEach(() => {
    vi.restoreAllMocks();
    Element.prototype.scrollIntoView = vi.fn();
});

describe('os campos de personalização', () => {
    it('mostra as opções à vista e deixa voltar atrás num campo opcional', async () => {
        render(<Inputs fields={[{ ...letters, required: false }]} />);

        await userEvent.click(screen.getByRole('radio', { name: 'Rosa' }));
        expect(screen.getByRole('radio', { name: 'Rosa' })).toBeChecked();

        await userEvent.click(screen.getByRole('radio', { name: 'Nenhuma' }));
        expect(screen.getByRole('radio', { name: 'Rosa' })).not.toBeChecked();
    });

    it('volta à lista quando as opções são muitas', () => {
        const options = Array.from({ length: 13 }, (_, index) => ({
            value: `Cor ${index}`,
            label: `Cor ${index}`,
        }));

        render(<Inputs fields={[{ ...letters, options }]} />);

        expect(screen.getByRole('combobox')).toBeInTheDocument();
        expect(screen.queryByRole('radio')).not.toBeInTheDocument();
    });

    it('conta os caracteres que restam depois de começar a escrever', async () => {
        render(<Inputs fields={[name]} />);
        expect(screen.getByText('Até 10')).toBeInTheDocument();

        await userEvent.type(screen.getByRole('textbox'), 'Maria');
        expect(screen.getByText('Restam 5')).toBeInTheDocument();
    });

    it('as notas não pagam sobretaxa', () => {
        const note: PersonalizationField = { ...name, key: 'n', type: 'note' };

        expect(chargesSurcharge([note], { n: 'olá' })).toBe(false);
        expect(chargesSurcharge([name], { nome: '  ' })).toBe(false);
        expect(chargesSurcharge([name], { nome: 'Ana' })).toBe(true);
    });
});

describe('a caixa de compra', () => {
    const product = {
        id: 1,
        name: 'Porta-chaves',
        leadDays: null,
        orderLeadDays: null,
        personalization: { fields: [name, letters], surcharge: 100 },
    } as unknown as ProductDetailData;
    const variant = {
        id: 7,
        price: 349,
        leadByQty: null,
        buy: { ok: true, mode: 'made_to_order', maxQty: null, ready: 0 },
    } as unknown as ProductVariantData;

    it('diz o que falta, sem pedido, e leva ao primeiro campo', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        render(<BuyBox product={product} variant={variant} barInfo={null} />);

        await userEvent.click(
            screen.getByRole('button', { name: 'Adicionar ao carrinho' }),
        );

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByText('Preenche Nome')).toBeInTheDocument();
        expect(screen.getByText('Escolhe Cor das letras')).toBeInTheDocument();
        expect(screen.getByRole('textbox')).toHaveFocus();

        await userEvent.type(screen.getByRole('textbox'), 'A');
        expect(screen.queryByText('Preenche Nome')).not.toBeInTheDocument();
        expect(screen.getByText('Escolhe Cor das letras')).toBeInTheDocument();
    });

    it('soma a sobretaxa ao total e envia o que se escolheu', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        render(<BuyBox product={product} variant={variant} barInfo={null} />);

        await userEvent.type(screen.getByRole('textbox'), 'Ana');
        await userEvent.click(screen.getByRole('radio', { name: 'Rosa' }));
        await userEvent.click(
            screen.getByRole('button', { name: /ao carrinho · 4,49/ }),
        );

        expect(post.mock.calls[0][1]).toEqual({
            variant_id: 7,
            qty: 1,
            personalization: { nome: 'Ana', letras: 'Rosa' },
        });
    });
});

describe('corrigir no carrinho', () => {
    const line: CartLine = {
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
        personalizationEdit: { fields: [name], values: { nome: 'Mria' } },
        mode: 'made_to_order',
        leadDays: null,
        problem: null,
        isGift: false,
    };

    it('abre com o que estava escrito e guarda na mesma linha', async () => {
        const patch = vi.spyOn(router, 'patch').mockImplementation(() => {});
        render(<CartLines lines={[line]} />);

        await userEvent.click(
            screen.getByRole('button', { name: 'Corrigir Porta-chaves' }),
        );
        const input = screen.getByRole('textbox');
        expect(input).toHaveValue('Mria');

        await userEvent.clear(input);
        await userEvent.type(input, 'Maria');
        await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));

        expect(patch.mock.calls[0][0]).toBe('/carrinho/itens/5/personalizacao');
        expect(patch.mock.calls[0][1]).toEqual({
            personalization: { nome: 'Maria' },
        });
    });

    it('volta a mostrar o nome guardado se a linha ficar sem stock a meio', async () => {
        const { rerender } = render(<CartLines lines={[line]} />);

        await userEvent.click(
            screen.getByRole('button', { name: 'Corrigir Porta-chaves' }),
        );
        expect(screen.queryByText('Mria')).not.toBeInTheDocument();

        rerender(
            <CartLines
                lines={[
                    {
                        ...line,
                        personalizationEdit: null,
                        problem: 'over_stock',
                    },
                ]}
            />,
        );

        expect(screen.queryByRole('textbox')).not.toBeInTheDocument();
        expect(screen.getByText('Mria')).toBeInTheDocument();
    });

    it('não oferece a correção sem campos', () => {
        render(<CartLines lines={[{ ...line, personalizationEdit: null }]} />);

        expect(
            screen.queryByRole('button', { name: 'Corrigir Porta-chaves' }),
        ).not.toBeInTheDocument();
    });
});
