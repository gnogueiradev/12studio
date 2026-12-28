import type * as inertia from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import type { ReactNode } from 'react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { VariantPanel } from '@/components/admin/variant-panel';
import ProductForm from '@/pages/admin/produtos/form';
import type { ProductEditing, VariantRow } from '@/types/catalog';
import type { PricingBreakdown } from '@/types/pricing';

vi.mock('@inertiajs/react', async (importOriginal) => {
    const actual = await importOriginal<typeof inertia>();

    return {
        ...actual,
        usePage: () => ({ props: { currency: 'EUR' } }),
        Head: () => null,
        Link: ({ children }: { children: ReactNode }) => <a>{children}</a>,
    };
});

// Os paineis da conta so mostram numeros; aqui interessa o botao que levam.
vi.mock('@/components/admin/pricing-breakdown', () => ({
    PricingBreakdown: ({ action }: { action?: ReactNode }) => (
        <div>{action}</div>
    ),
}));
vi.mock('@/components/admin/variant-profit', () => ({
    VariantProfit: () => null,
}));

// O resto da pagina do produto nao entra nesta conta.
vi.mock('@/components/admin/rich-text-editor', () => ({
    RichTextEditor: () => null,
}));
vi.mock('@/components/admin/product-images', () => ({
    ProductImages: () => null,
}));
vi.mock('@/components/admin/product-form/sidebar', () => ({
    ProductSidebar: () => null,
}));
vi.mock('@/components/admin/personalization-editor', () => ({
    PersonalizationEditor: () => null,
}));
vi.mock('@/components/admin/variant-production-table', () => ({
    VariantProductionTable: () => null,
}));

function variant(normal: string, wholesale: string | null): VariantRow {
    return {
        id: 7,
        sku: 'COPO-MALHA',
        sizeLabel: null,
        colorId: null,
        color: null,
        materialId: null,
        material: null,
        priceCents: Math.round(Number(normal) * 100),
        compareAtCents: null,
        normalPrice: normal,
        salePrice: null,
        wholesalePrice: wholesale,
        wholesalePriceCents:
            wholesale === null ? null : Math.round(Number(wholesale) * 100),
        filamentWeightGrams: 60,
        printingTimeMinutes: 120,
        piecesPerPlate: null,
        printerProfileId: null,
        packagingCost: null,
        componentsCost: null,
        activeLaborMinutes: null,
        stock: 0,
        reservedStock: 0,
        lowStockThreshold: 3,
        isDefault: true,
        active: true,
    } as VariantRow;
}

function panel(
    saved: VariantRow | null,
    suggested: { normal: number; wholesale: number },
) {
    return (
        <VariantPanel
            productId={1}
            productName="Copo"
            variant={saved}
            suggestedSku="COPO-NOVO"
            production={{
                filamentWeightGrams: 60,
                printingTimeMinutes: 120,
                piecesPerPlate: null,
            }}
            colors={[]}
            materials={[]}
            printers={[]}
            pricing={{
                result: {
                    retailPriceCents: suggested.normal,
                    wholesalePriceCents: suggested.wholesale,
                } as PricingBreakdown,
                hourlyCostMicros: 0,
                usingFallbackRate: false,
                printerProfileId: null,
            }}
            defaultActiveLaborMinutes={5}
            onClose={() => {}}
        />
    );
}

const field = (id: string) =>
    document.getElementById(id) as HTMLInputElement | null;

const prices = () => [
    Number(field('normal_price')?.value),
    Number(field('wholesale_price')?.value),
];

const apply = () =>
    userEvent.click(screen.getByRole('button', { name: 'Aplicar preços' }));

describe('Aplicar preços na ficha da variante', () => {
    beforeEach(() => {
        vi.spyOn(router, 'reload').mockImplementation(() => {});
    });

    it('sobe os preços gravados para os sugeridos', async () => {
        render(panel(variant('5.99', '2.99'), { normal: 749, wholesale: 449 }));

        await apply();

        expect(prices()).toEqual([7.49, 4.49]);
        expect(screen.queryByText(/nunca desce/)).toBeNull();
    });

    it('mantém os preços gravados quando os sugeridos são mais baixos', async () => {
        render(panel(variant('8.49', '4.99'), { normal: 749, wholesale: 449 }));

        await apply();

        expect(prices()).toEqual([8.49, 4.99]);
    });

    it('decide cada preço por si', async () => {
        render(panel(variant('8.49', '3.99'), { normal: 749, wholesale: 449 }));

        await apply();

        expect(prices()).toEqual([8.49, 4.49]);
    });

    it('diz que preço fica, antes de se clicar', () => {
        render(panel(variant('8.49', '3.99'), { normal: 749, wholesale: 449 }));

        const note = screen.getByText(/nunca desce/).textContent ?? '';

        expect(note).toMatch(/preço normal.*8,49.*sugerido.*7,49/);
        expect(note).not.toContain('4,49');
    });

    it('preenche uma variante nova com os sugeridos', async () => {
        render(panel(null, { normal: 749, wholesale: 449 }));

        await apply();

        expect(prices()).toEqual([7.49, 4.49]);
    });

    it('preenche a revenda de uma variante que ainda não a tem', async () => {
        render(panel(variant('8.49', null), { normal: 749, wholesale: 449 }));

        await apply();

        expect(prices()).toEqual([8.49, 4.49]);
    });

    it('compara com o preço gravado e não com o que ficou no campo', async () => {
        // Um peso enganado encheu os campos; corrigido, tem de poder descer
        // outra vez ate ao gravado.
        const saved = variant('5.99', '2.99');
        const { rerender } = render(
            panel(saved, { normal: 4099, wholesale: 2099 }),
        );
        await apply();
        expect(prices()).toEqual([40.99, 20.99]);

        rerender(panel(saved, { normal: 749, wholesale: 449 }));
        await apply();

        expect(prices()).toEqual([7.49, 4.49]);
    });
});

describe('Aplicar preços com a ficha aberta na página do produto', () => {
    beforeEach(() => {
        vi.spyOn(router, 'reload').mockImplementation(() => {});
    });

    // O servidor responde com `back()`: a pagina recebe `editing` novo e
    // mantem o estado, com a ficha aberta.
    const page = (saved: VariantRow[]) => (
        <ProductForm
            editing={
                {
                    product: { id: 1, name: 'Copo', personalizationFields: [] },
                    images: [],
                    variants: saved,
                    suggestedSku: 'COPO-NOVO',
                    updatedAt: null,
                    etsyListingId: null,
                } as unknown as ProductEditing
            }
            categories={[]}
            colors={[]}
            materials={[]}
            printers={[]}
            tagSuggestions={[]}
            defaultVatRate={23}
            pricing={{
                result: {
                    retailPriceCents: 749,
                    wholesalePriceCents: 449,
                } as PricingBreakdown,
                hourlyCostMicros: 0,
                usingFallbackRate: false,
                printerProfileId: null,
            }}
            defaultActiveLaborMinutes={5}
        />
    );

    const open = () =>
        userEvent.click(screen.getByRole('button', { name: /^Editar/ }));

    it('não baixa um preço que se acabou de subir e gravar', async () => {
        const { rerender } = render(page([variant('8.49', '4.99')]));
        await open();

        rerender(page([variant('9.99', '5.99')]));
        await apply();

        expect(prices()).toEqual([9.99, 5.99]);
    });

    it('não repõe um preço que se acabou de baixar à mão e gravar', async () => {
        const { rerender } = render(page([variant('8.49', '4.99')]));
        await open();

        rerender(page([variant('5.99', '2.99')]));

        expect(screen.queryByText(/nunca desce/)).toBeNull();
        await apply();
        expect(prices()).toEqual([7.49, 4.49]);
    });

    it('fecha a ficha se a variante deixar de existir', async () => {
        const { rerender } = render(page([variant('8.49', '4.99')]));
        await open();

        rerender(page([]));

        expect(field('normal_price')).toBeNull();
        expect(
            screen.getByRole('button', { name: 'Nova variante' }),
        ).toBeInTheDocument();
    });
});
