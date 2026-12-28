import type * as inertia from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { useState } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ProductMainBlock } from '@/blocks/product-main';
import { BuyBox } from '@/components/store/buy-box';
import { PersonalizationInputs } from '@/components/store/personalization-inputs';
import type { PersonalizationField } from '@/types/shop';
import type {
    ProductDetailData,
    ProductVariantData,
    StoreBlock,
} from '@/types/store';

const page = vi.hoisted(() => ({ product: null as unknown }));

vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({
            url: '/produtos/rena',
            props: {
                i18n: {
                    cart: {
                        add: 'Adicionar ao carrinho',
                        personalization: 'Personalização',
                        required: 'obrigatório',
                        palette: {
                            title: 'Escolhe as cores',
                            empty: 'Por escolher',
                            clear: 'Tirar a cor',
                        },
                        errors: { choice: 'Escolhe :label' },
                    },
                    detail: {
                        color: 'Cor',
                        size: 'Tamanho',
                        unavailable: 'indisponível',
                    },
                },
                currency: 'EUR',
                storefront: { maxQty: 10, shop: true, form: { started: '' } },
                product: page.product,
            },
        }),
        Link: ({ href, children }: { href: string; children: ReactNode }) => (
            <a href={href}>{children}</a>
        ),
    };
});

const options = [
    { value: 'Verde', label: 'Verde', hex: '#46573D' },
    { value: 'Bege', label: 'Bege', hex: '#C6A77B' },
    { value: 'Vermelho', label: 'Vermelho', hex: '#FF0000' },
];

const colour = (
    n: number,
    extra: Partial<PersonalizationField> = {},
): PersonalizationField => ({
    key: `cor_${n}`,
    label: `${n}.ª rena`,
    type: 'choice',
    required: false,
    maxLength: null,
    options,
    ...extra,
});

const three = [colour(1), colour(2), colour(3)];

function Inputs({
    fields = three,
    initial = {},
    errors,
}: {
    fields?: PersonalizationField[];
    initial?: Record<string, string>;
    errors?: Record<string, string>;
}) {
    const [values, setValues] = useState(initial);

    return (
        <>
            <PersonalizationInputs
                fields={fields}
                values={values}
                onChange={setValues}
                errors={errors}
                idPrefix="p"
            />
            <button type="button" onClick={() => setValues({})}>
                limpar tudo
            </button>
            <output>{JSON.stringify(values)}</output>
        </>
    );
}

const slot = (n: number) =>
    screen.getByRole('button', { name: new RegExp(`^${n}\\.ª rena`) });
const pick = (name: string) =>
    userEvent.click(
        within(screen.getByRole('group', { name: /^\d\.ª rena/ })).getByRole(
            'button',
            { name },
        ),
    );
const saved = () =>
    JSON.parse(document.querySelector('output')?.textContent ?? '{}');

beforeEach(() => {
    vi.restoreAllMocks();
    Element.prototype.scrollIntoView = vi.fn();
    window.history.replaceState({}, '', '/');
});

describe('a paleta de um conjunto', () => {
    it('enche os três lugares com três toques, com cores repetidas', async () => {
        render(<Inputs />);
        expect(slot(1)).toHaveAttribute('aria-pressed', 'true');

        await pick('Bege');
        expect(slot(2)).toHaveAttribute('aria-pressed', 'true');
        await pick('Bege');
        await pick('Verde');

        expect(saved()).toEqual({
            cor_1: 'Bege',
            cor_2: 'Bege',
            cor_3: 'Verde',
        });
        expect(slot(3)).toHaveTextContent('Verde');
        // Um duplo toque na última cor não a tira nem mexe nas outras.
        await pick('Verde');
        expect(saved().cor_3).toBe('Verde');
    });

    it('corrige só o lugar em que se toca', async () => {
        render(<Inputs />);
        await pick('Bege');
        await pick('Bege');
        await pick('Verde');

        await userEvent.click(slot(2));
        await pick('Vermelho');

        expect(saved()).toEqual({
            cor_1: 'Bege',
            cor_2: 'Vermelho',
            cor_3: 'Verde',
        });
    });

    it('tira a cor de um lugar opcional e recomeça quando tudo se limpa', async () => {
        render(<Inputs />);
        await pick('Bege');
        await userEvent.click(slot(1));
        await userEvent.click(
            screen.getByRole('button', { name: 'Tirar a cor' }),
        );
        expect(slot(1)).toHaveTextContent('Por escolher');

        await pick('Verde');
        await pick('Verde');
        await pick('Verde');
        await userEvent.click(
            screen.getByRole('button', { name: 'limpar tudo' }),
        );
        expect(slot(1)).toHaveAttribute('aria-pressed', 'true');
    });

    it('depois de um erro em todos, cada cor segue para o lugar seguinte', async () => {
        const errors = Object.fromEntries(
            three.map(({ key }) => [`personalization.${key}`, `Falta ${key}`]),
        );
        const { rerender } = render(<Inputs />);
        await userEvent.click(slot(3));
        // O erro manda para o que falta, e não para onde se tinha tocado.
        rerender(<Inputs errors={errors} />);
        expect(slot(1)).toHaveAttribute('aria-pressed', 'true');

        // Quem usa a paleta pode não limpar os erros: não fica presa no 1.
        await pick('Bege');
        await pick('Verde');
        await pick('Vermelho');
        expect(saved()).toEqual({
            cor_1: 'Bege',
            cor_2: 'Verde',
            cor_3: 'Vermelho',
        });
    });

    it('tocar num lugar sem escolher não sobrevive à limpeza, e tirar a cor guarda o foco', async () => {
        render(<Inputs />);
        await pick('Bege');
        await userEvent.click(slot(3));
        await userEvent.click(
            screen.getByRole('button', { name: 'limpar tudo' }),
        );
        expect(slot(1)).toHaveAttribute('aria-pressed', 'true');

        await pick('Bege');
        await userEvent.click(slot(1));
        await userEvent.click(
            screen.getByRole('button', { name: 'Tirar a cor' }),
        );
        expect(slot(1)).toHaveFocus();
        expect(slot(1)).toHaveAttribute('aria-pressed', 'true');
    });

    it('deixa limpar uma cor que já não se vende', async () => {
        render(<Inputs initial={{ cor_1: 'Dourado' }} />);
        expect(slot(1)).toHaveTextContent('Por escolher');

        await userEvent.click(
            screen.getByRole('button', { name: 'Tirar a cor' }),
        );
        expect(saved().cor_1).toBe('');
    });

    it('não deixa tirar a cor de um campo obrigatório', async () => {
        render(
            <Inputs fields={three.map((f) => ({ ...f, required: true }))} />,
        );
        await pick('Bege');
        await userEvent.click(slot(1));

        expect(
            screen.queryByRole('button', { name: 'Tirar a cor' }),
        ).not.toBeInTheDocument();
    });

    it('um campo só com muitas cores usa a paleta, sem lugares', async () => {
        const many = Array.from({ length: 13 }, (_, i) => ({
            value: `Cor ${i}`,
            label: `Cor ${i}`,
            hex: '#123456',
        }));
        render(<Inputs fields={[colour(1, { options: many })]} />);

        expect(screen.queryByRole('combobox')).not.toBeInTheDocument();
        await pick('Cor 12');
        expect(saved()).toEqual({ cor_1: 'Cor 12' });
    });

    it('sem a cor de uma opção, ou com opções diferentes, fica como estava', () => {
        const unknown = [
            ...options,
            { value: 'À escolha', label: 'À escolha' },
        ];
        const { unmount } = render(
            <Inputs fields={three.map((f) => ({ ...f, options: unknown }))} />,
        );
        expect(screen.getAllByRole('radiogroup')).toHaveLength(3);
        unmount();

        render(
            <Inputs
                fields={[colour(1), colour(2, { options: options.slice(1) })]}
            />,
        );
        expect(screen.getAllByRole('radiogroup')).toHaveLength(2);
    });
});

const buy = { ok: true, mode: 'made_to_order', maxQty: null, ready: 0 };
const variant = (id: number, size: string, colorId: number | null) =>
    ({
        id,
        size,
        colorId,
        materialId: 1,
        price: 599,
        compareAt: null,
        ready: false,
        specs: {},
        leadByQty: null,
        notifyWhenBack: false,
        buy,
    }) as unknown as ProductVariantData;

const product = (required = false) =>
    ({
        id: 56,
        name: 'Rena',
        category: null,
        description: '',
        price: { from: 599, to: 1350, compareAt: null, varies: true },
        availability: 'made_to_order',
        leadDays: null,
        orderLeadDays: null,
        isCustom: false,
        images: [],
        colors: [
            { id: 9, name: 'Verde', hex: '#46573D' },
            { id: 4, name: 'Bege', hex: '#C6A77B' },
        ],
        materials: [{ id: 1, name: 'PLA' }],
        sizes: ['1 rena', 'Conjunto de 3'],
        variants: [
            variant(1, '1 rena', 9),
            variant(2, '1 rena', 4),
            variant(3, 'Conjunto de 3', null),
        ],
        defaultVariantId: 1,
        personalization: {
            fields: three.map((f) => ({ ...f, required, variantIds: [3] })),
            surcharge: 100,
        },
        preview: false,
    }) as unknown as ProductDetailData;

const add = () =>
    userEvent.click(
        screen.getByRole('button', { name: /^Adicionar ao carrinho/ }),
    );

describe('a compra de um conjunto', () => {
    it('só pergunta as cores no conjunto e não as envia na peça sozinha', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        page.product = product();
        render(
            <ProductMainBlock
                block={
                    {
                        data: { thumbnails: 'bottom', show_specs: false },
                    } as unknown as StoreBlock
                }
            />,
        );
        const size = (name: string) => screen.getByRole('button', { name });

        expect(screen.queryByText('Escolhe as cores')).not.toBeInTheDocument();
        expect(screen.getByRole('group', { name: /^Cor/ })).toBeInTheDocument();
        expect(size('Conjunto de 3')).toHaveAttribute('title', 'Conjunto de 3');

        await userEvent.click(size('Conjunto de 3'));
        expect(
            screen.queryByRole('group', { name: /^Cor/ }),
        ).not.toBeInTheDocument();
        await pick('Bege');

        await userEvent.click(size('1 rena'));
        await add();
        expect(post.mock.calls[0][1]).toEqual({
            variant_id: 1,
            qty: 1,
            personalization: {},
        });

        // Quem volta ao conjunto encontra o que já tinha escolhido.
        await userEvent.click(size('Conjunto de 3'));
        expect(slot(1)).toHaveTextContent('Bege');
    });

    it('diz que cores faltam e leva ao primeiro lugar', async () => {
        const post = vi.spyOn(router, 'post').mockImplementation(() => {});
        const data = product(true);
        render(
            <BuyBox product={data} variant={data.variants[2]} barInfo={null} />,
        );

        await pick('Bege');
        await add();

        expect(post).not.toHaveBeenCalled();
        expect(screen.getByText('Escolhe 2.ª rena')).toBeInTheDocument();
        expect(slot(2)).toHaveFocus();

        await pick('Verde');
        expect(screen.queryByText('Escolhe 2.ª rena')).not.toBeInTheDocument();
        expect(slot(3)).toHaveAttribute('aria-pressed', 'true');
    });
});
