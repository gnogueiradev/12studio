import { Link, usePage } from '@inertiajs/react';
import {
    ChevronLeft,
    ChevronRight,
    Clock,
    Eye,
    Minus,
    Plus,
    Sparkles,
    Truck,
} from 'lucide-react';
import { useMemo, useState, useSyncExternalStore } from 'react';
import type { ReactNode } from 'react';
import { BuyBox } from '@/components/store/buy-box';
import { ConversationForm } from '@/components/store/conversation-form';
import { ProductPrice } from '@/components/store/product-card';
import { ResponsiveImage } from '@/components/store/responsive-image';
import { StockAlertForm } from '@/components/store/stock-alert-form';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { useLocale, useT } from '@/lib/i18n';
import { usePrice } from '@/lib/money';
import { fieldsForVariant, isPersonalized } from '@/lib/personalization';
import { cn } from '@/lib/utils';
import type {
    ProductDetailData,
    ProductImageData,
    ProductVariantData,
    StoreBlock,
    Storefront,
} from '@/types/store';
import { RichText } from './text';

type Data = {
    thumbnails: 'bottom' | 'side';
    show_specs: boolean;
    shipping_title: string;
    shipping_text: string;
    custom_note: string;
    interest_note: string;
};

type Dimension = 'colorId' | 'materialId' | 'size';

function subscribeToHistory(callback: () => void): () => void {
    window.addEventListener('popstate', callback);

    return () => window.removeEventListener('popstate', callback);
}

function readVariantFromUrl(): number | null {
    const value = Number(
        new URLSearchParams(window.location.search).get('variante'),
    );

    return Number.isInteger(value) && value > 0 ? value : null;
}

/**
 * A variante escolhida. Escolher um valor (uma cor, um tamanho) procura a
 * variante que o tem e que mantém o mais possível o resto da escolha — nunca
 * se fica numa combinação que não existe.
 */
function useVariantSelection(product: ProductDetailData) {
    // A escolha que vem no link (?variante=). Pelo useSyncExternalStore: o
    // servidor não vê o URL do browser (dá null), e o React acerta a
    // diferença na hidratação sem avisos.
    const fromUrl = useSyncExternalStore(
        subscribeToHistory,
        readVariantFromUrl,
        () => null,
    );
    const [chosenId, setChosenId] = useState<number | null>(null);

    const selectedId =
        chosenId ??
        (product.variants.some((variant) => variant.id === fromUrl)
            ? fromUrl
            : product.defaultVariantId);

    const selected =
        product.variants.find((variant) => variant.id === selectedId) ?? null;

    const select = (variant: ProductVariantData) => {
        setChosenId(variant.id);

        // O link copiado leva a escolha. Sem visita nova: só o endereço.
        const url = new URL(window.location.href);
        url.searchParams.set('variante', String(variant.id));
        window.history.replaceState(window.history.state, '', url);
    };

    const choose = (dimension: Dimension, value: number | string) => {
        const candidates = product.variants.filter(
            (variant) => variant[dimension] === value,
        );
        const others = (['colorId', 'materialId', 'size'] as const).filter(
            (other) => other !== dimension,
        );
        const score = (variant: ProductVariantData) =>
            others.filter(
                (other) => selected && variant[other] === selected[other],
            ).length;
        const best = [...candidates].sort((a, b) => score(b) - score(a))[0];

        if (best) {
            select(best);
        }
    };

    /**
     * Há uma variante com este valor e o resto da escolha atual? O que uma
     * delas não tem não conta: o conjunto sem cor própria não está
     * indisponível por se ter escolhido uma cor na peça sozinha.
     */
    const fits = (dimension: Dimension, value: number | string) =>
        product.variants.some(
            (variant) =>
                variant[dimension] === value &&
                (['colorId', 'materialId', 'size'] as const)
                    .filter((other) => other !== dimension)
                    .every(
                        (other) =>
                            !selected ||
                            selected[other] === null ||
                            variant[other] === null ||
                            variant[other] === selected[other],
                    ),
        );

    return { selected, choose, fits };
}

function Gallery({
    images,
    name,
    thumbnails,
}: {
    images: ProductImageData[];
    name: string;
    thumbnails: Data['thumbnails'];
}) {
    const t = useT();
    const [index, setIndex] = useState(0);
    const [zoom, setZoom] = useState(false);
    const current = images[Math.min(index, images.length - 1)];

    if (!current) {
        return (
            <div className="flex aspect-square items-center justify-center rounded-xl bg-muted text-sm text-muted-foreground">
                {t('product.no_image')}
            </div>
        );
    }

    const go = (step: number) =>
        setIndex((value) => (value + step + images.length) % images.length);

    return (
        <div
            className={cn(
                'flex flex-col gap-3',
                thumbnails === 'side' && 'md:flex-row-reverse',
            )}
        >
            <div className="group relative flex-1 overflow-hidden rounded-xl bg-muted">
                <button
                    type="button"
                    onClick={() => setZoom(true)}
                    className="block aspect-square w-full cursor-zoom-in"
                    aria-label={t('gallery.open', {
                        n: index + 1,
                        total: images.length,
                    })}
                >
                    <ResponsiveImage
                        image={current}
                        sizes="(min-width: 768px) 50vw, 100vw"
                        priority
                        className="size-full object-cover"
                    />
                </button>
                {images.length > 1 && (
                    <>
                        <Button
                            variant="secondary"
                            size="icon"
                            className="absolute top-1/2 left-3 -translate-y-1/2 rounded-full opacity-90 md:opacity-0 md:group-hover:opacity-90"
                            onClick={() => go(-1)}
                            aria-label={t('gallery.previous')}
                        >
                            <ChevronLeft aria-hidden="true" />
                        </Button>
                        <Button
                            variant="secondary"
                            size="icon"
                            className="absolute top-1/2 right-3 -translate-y-1/2 rounded-full opacity-90 md:opacity-0 md:group-hover:opacity-90"
                            onClick={() => go(1)}
                            aria-label={t('gallery.next')}
                        >
                            <ChevronRight aria-hidden="true" />
                        </Button>
                    </>
                )}
            </div>

            {images.length > 1 && (
                <ul
                    className={cn(
                        'flex gap-2 overflow-x-auto',
                        thumbnails === 'side' &&
                            'md:w-20 md:flex-col md:overflow-x-visible',
                    )}
                >
                    {images.map((image, position) => (
                        <li key={image.id} className="shrink-0">
                            <button
                                type="button"
                                onClick={() => setIndex(position)}
                                aria-label={t('detail.image', {
                                    n: position + 1,
                                    total: images.length,
                                })}
                                aria-current={position === index}
                                className="block size-16 overflow-hidden rounded-md border-2 border-transparent bg-muted aria-[current=true]:border-foreground md:size-20"
                            >
                                <ResponsiveImage
                                    image={{ ...image, alt: '' }}
                                    sizes="80px"
                                    className="size-full object-cover"
                                />
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            <Dialog open={zoom} onOpenChange={setZoom}>
                <DialogContent
                    className="store-theme max-w-[min(96vw,1200px)] border-0 bg-background p-2 sm:max-w-[min(96vw,1200px)]"
                    onKeyDown={(event) => {
                        if (event.key === 'ArrowRight') {
                            go(1);
                        }

                        if (event.key === 'ArrowLeft') {
                            go(-1);
                        }
                    }}
                >
                    <DialogTitle className="sr-only">{name}</DialogTitle>
                    <ResponsiveImage
                        image={current}
                        sizes="96vw"
                        className="max-h-[85vh] w-full rounded-md object-contain"
                    />
                </DialogContent>
            </Dialog>
        </div>
    );
}

function Section({
    title,
    children,
    open = false,
}: {
    title: string;
    children: ReactNode;
    open?: boolean;
}) {
    return (
        <details open={open} className="group border-b border-border">
            <summary className="flex cursor-pointer list-none items-center justify-between gap-4 py-4 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                {title}
                <Plus
                    aria-hidden="true"
                    className="size-4 text-muted-foreground group-open:hidden"
                />
                <Minus
                    aria-hidden="true"
                    className="hidden size-4 text-muted-foreground group-open:block"
                />
            </summary>
            <div className="pb-5 text-sm">{children}</div>
        </details>
    );
}

function OptionButton({
    active,
    fits,
    onClick,
    children,
    title,
}: {
    active: boolean;
    fits: boolean;
    onClick: () => void;
    children: ReactNode;
    title?: string;
}) {
    const t = useT();

    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            title={fits ? title : `${title ?? ''} — ${t('detail.unavailable')}`}
            className={cn(
                'rounded-md border px-3.5 py-2 text-sm transition-colors',
                active
                    ? 'border-foreground bg-foreground text-background'
                    : 'border-border hover:border-foreground/50',
                !fits && !active && 'border-dashed text-muted-foreground',
            )}
        >
            {children}
        </button>
    );
}

/**
 * "Tenho interesse" e "Fazer uma pergunta": o mesmo painel, com o produto e a
 * variante escolhidos. Abre uma conversa (sem conta); a pergunta não leva
 * quantidade nem personalização.
 */
function InterestSheet({
    open,
    onOpenChange,
    mode,
    product,
    variantId,
    variantLabel,
    price,
    note,
}: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    mode: 'interest' | 'question';
    product: ProductDetailData;
    variantId: number | null;
    variantLabel: string;
    price: string | null;
    note: string;
}) {
    const t = useT();

    return (
        <Sheet open={open} onOpenChange={onOpenChange}>
            <SheetContent className="store-theme flex w-full flex-col gap-0 bg-background text-foreground sm:max-w-md">
                <SheetHeader className="border-b border-border/60 p-6">
                    <SheetTitle className="text-xl">
                        {t(
                            mode === 'interest'
                                ? 'detail.interest'
                                : 'detail.ask',
                        )}
                    </SheetTitle>
                    <SheetDescription>
                        {t('detail.interest_intro')}
                    </SheetDescription>
                </SheetHeader>
                <div className="flex flex-1 flex-col gap-6 overflow-y-auto p-6">
                    <div className="flex gap-4 rounded-lg border border-border/60 p-3">
                        {product.images[0] && (
                            <ResponsiveImage
                                image={{ ...product.images[0], alt: '' }}
                                sizes="64px"
                                className="size-16 shrink-0 rounded-md object-cover"
                            />
                        )}
                        <div className="min-w-0 text-sm">
                            <p className="text-xs text-muted-foreground">
                                {t('detail.selected')}
                            </p>
                            <p className="font-medium">{product.name}</p>
                            {variantLabel && (
                                <p className="text-muted-foreground">
                                    {variantLabel}
                                </p>
                            )}
                            {price && <p className="mt-1">{price}</p>}
                        </div>
                    </div>
                    <ConversationForm
                        key={mode}
                        kind={mode}
                        product={{ id: product.id, name: product.name }}
                        variantId={variantId}
                        personalization={fieldsForVariant(
                            product.personalization?.fields ?? [],
                            variantId,
                        )}
                        idPrefix={`product-${mode}`}
                    />
                    {mode === 'interest' && note && (
                        <p className="text-xs text-muted-foreground">{note}</p>
                    )}
                </div>
            </SheetContent>
        </Sheet>
    );
}

export function ProductMainBlock({ block }: { block: StoreBlock }) {
    const data = block.data as Data;
    const t = useT();
    const format = usePrice();
    // As medidas no formato do idioma da pagina, e nao no do browser: o SSR
    // (Node, en-US) dava "12.5" e o browser pt "12,5", e o React refazia a
    // pagina no cliente por nao bater.
    const { intl } = useLocale();
    const { product, storefront } = usePage().props as unknown as {
        product: ProductDetailData;
        storefront?: Storefront;
    };
    const { selected, choose, fits } = useVariantSelection(product);
    const [interestOpen, setInterestOpen] = useState(false);
    const [mode, setMode] = useState<'interest' | 'question'>('interest');
    const openSheet = (next: 'interest' | 'question') => {
        setMode(next);
        setInterestOpen(true);
    };

    // A galeria da cor escolhida (as fotos dela primeiro e as gerais a
    // seguir); sem fotos dessa cor, todas.
    const images = useMemo(() => {
        const colorId = selected?.colorId ?? null;
        const own = product.images.filter(
            (image) =>
                (colorId !== null && image.colorId === colorId) ||
                (selected !== null && image.variantId === selected.id),
        );

        if (own.length === 0) {
            return product.images;
        }

        return [
            ...own,
            ...product.images.filter(
                (image) =>
                    image.colorId === null &&
                    image.variantId === null &&
                    !own.includes(image),
            ),
        ];
    }, [product.images, selected]);

    const colorName = product.colors.find(
        (color) => color.id === selected?.colorId,
    )?.name;
    const materialName = product.materials.find(
        (material) => material.id === selected?.materialId,
    )?.name;
    // Um tamanho sem cor própria (o conjunto, que as pergunta uma a uma) não
    // mostra as cores: tocar numa mudava de tamanho sem avisar. Só com o
    // seletor de tamanho à vista, senão não havia como voltar.
    const showColors =
        product.colors.length > 0 &&
        (product.sizes.length < 2 ||
            !selected ||
            selected.size === null ||
            product.variants.some(
                (variant) =>
                    variant.colorId !== null && variant.size === selected.size,
            ));
    const surcharge = product.personalization?.surcharge ?? 0;
    const personalization = fieldsForVariant(
        product.personalization?.fields ?? [],
        selected?.id ?? null,
    );
    const variantLabel = [colorName, materialName, selected?.size]
        .filter(Boolean)
        .join(' · ');

    // Uma variante sem stock de um produto pronto a enviar: com encomenda
    // (`orderLeadDays`, so quando o produto a aceita) e feita por encomenda,
    // com o prazo da producao; sem encomenda esta esgotada, e nao se promete
    // prazo nenhum. Antes dizia sempre "Feito por encomenda · 1–2 dias".
    const availability =
        selected && product.availability === 'ready' && !selected.ready
            ? product.orderLeadDays
                ? 'made_to_order'
                : 'sold_out'
            : product.availability;
    const leadDays =
        availability === 'made_to_order' && product.availability === 'ready'
            ? product.orderLeadDays
            : product.leadDays;

    const price = selected
        ? {
              from: selected.price,
              to: selected.price,
              compareAt: selected.compareAt,
              varies: false,
          }
        : product.price;

    const specs = selected?.specs ?? {};
    const hasSpecs =
        data.show_specs &&
        (materialName ||
            specs.length ||
            specs.width ||
            specs.height ||
            specs.weight);

    const galleryRight = block.variant === 'gallery_right';

    // Comprar só quando a loja vende a quem visita e esta variante se pode
    // comprar (Buyable). De resto, a página fica exatamente como sempre foi:
    // "Tenho interesse" e "Fazer uma pergunta".
    const canBuy =
        storefront?.shop === true &&
        selected !== null &&
        selected.buy.ok &&
        !product.isCustom;

    // O nome e o preço da barra fixa do telemóvel, com ou sem compra.
    const barInfo = (
        <div className="min-w-0 flex-1">
            <p className="truncate text-sm font-medium">{product.name}</p>
            {!product.isCustom && (
                <ProductPrice
                    price={price}
                    className="text-sm text-muted-foreground"
                />
            )}
        </div>
    );

    return (
        <section className="mx-auto w-full max-w-6xl px-4 py-6 md:py-10">
            {product.preview && (
                <p className="mb-6 flex items-center gap-2 rounded-lg bg-warning-soft px-4 py-3 text-sm text-warning-soft-foreground">
                    <Eye aria-hidden="true" className="size-4" />
                    {t('detail.preview')}
                </p>
            )}

            <div className="grid gap-8 md:grid-cols-2 md:gap-12 lg:gap-16">
                <div className={cn(galleryRight && 'md:order-2')}>
                    {/* Uma cor nova abre na primeira foto dela: sem a key, o
                        indice da anterior ficava (na foto 4, uma cor com 2
                        mostrava a ultima e nao a principal). */}
                    <Gallery
                        key={selected?.colorId ?? 'all'}
                        images={images}
                        name={product.name}
                        thumbnails={data.thumbnails}
                    />
                </div>

                <div className="flex flex-col gap-6 md:sticky md:top-24 md:self-start">
                    <div className="flex flex-col gap-2">
                        {product.category && (
                            <Link
                                href={product.category.href}
                                className="text-sm text-muted-foreground hover:text-foreground"
                            >
                                {product.category.name}
                            </Link>
                        )}
                        <h1 className="text-3xl font-semibold tracking-tight text-balance md:text-4xl">
                            {product.name}
                        </h1>
                        {!product.isCustom && (
                            <ProductPrice price={price} className="text-xl" />
                        )}
                    </div>

                    <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                        <span
                            className={cn(
                                'inline-flex items-center gap-1.5 rounded-full px-3 py-1 font-medium',
                                availability === 'ready'
                                    ? 'bg-success-soft text-success-soft-foreground'
                                    : availability === 'sold_out'
                                      ? 'bg-muted text-muted-foreground'
                                      : 'bg-accent text-accent-foreground',
                            )}
                        >
                            {availability === 'ready' ? (
                                <Truck
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            ) : availability === 'custom' ? (
                                <Sparkles
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            ) : (
                                <Clock
                                    aria-hidden="true"
                                    className="size-3.5"
                                />
                            )}
                            {t(`detail.availability.${availability}`)}
                        </span>
                        {leadDays &&
                            (availability === 'ready' ||
                                availability === 'made_to_order') && (
                                <span className="text-muted-foreground">
                                    {t(`detail.lead.${availability}`, {
                                        min: leadDays[0],
                                        max: leadDays[1],
                                    })}
                                </span>
                            )}
                    </div>

                    {product.sizes.length > 1 && (
                        <fieldset>
                            <legend className="mb-2.5 text-sm">
                                {t('detail.size')}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {product.sizes.map((size) => (
                                    <OptionButton
                                        key={size}
                                        active={selected?.size === size}
                                        fits={fits('size', size)}
                                        onClick={() => choose('size', size)}
                                        title={size}
                                    >
                                        {size}
                                    </OptionButton>
                                ))}
                            </div>
                        </fieldset>
                    )}

                    {showColors && (
                        <fieldset>
                            <legend className="mb-2.5 text-sm">
                                {t('detail.color')}
                                {colorName && (
                                    <span className="text-muted-foreground">
                                        : {colorName}
                                    </span>
                                )}
                            </legend>
                            <div className="flex flex-wrap gap-2.5">
                                {product.colors.map((color) => {
                                    const active =
                                        selected?.colorId === color.id;
                                    const ok = fits('colorId', color.id);

                                    return (
                                        <button
                                            key={color.id}
                                            type="button"
                                            onClick={() =>
                                                choose('colorId', color.id)
                                            }
                                            aria-pressed={active}
                                            title={color.name}
                                            className={cn(
                                                'size-9 rounded-full border border-border ring-offset-2 ring-offset-background transition-shadow',
                                                active &&
                                                    'ring-2 ring-foreground',
                                                !ok && !active && 'opacity-40',
                                            )}
                                            style={{
                                                backgroundColor: color.hex,
                                            }}
                                        >
                                            <span className="sr-only">
                                                {color.name}
                                            </span>
                                        </button>
                                    );
                                })}
                            </div>
                        </fieldset>
                    )}

                    {product.materials.length > 1 && (
                        <fieldset>
                            <legend className="mb-2.5 text-sm">
                                {t('detail.material')}
                            </legend>
                            <div className="flex flex-wrap gap-2">
                                {product.materials.map((material) => (
                                    <OptionButton
                                        key={material.id}
                                        active={
                                            selected?.materialId === material.id
                                        }
                                        fits={fits('materialId', material.id)}
                                        onClick={() =>
                                            choose('materialId', material.id)
                                        }
                                        title={material.name}
                                    >
                                        {material.name}
                                    </OptionButton>
                                ))}
                            </div>
                        </fieldset>
                    )}

                    {canBuy && (
                        <div className="flex flex-col gap-2.5">
                            <BuyBox
                                product={product}
                                variant={selected}
                                barInfo={barInfo}
                            />
                            <Button
                                variant="outline"
                                size="lg"
                                className="h-12 text-base"
                                onClick={() => openSheet('question')}
                            >
                                {t('detail.ask')}
                            </Button>
                        </div>
                    )}

                    {!canBuy && personalization.length > 0 && (
                        <p className="rounded-lg bg-muted px-4 py-3 text-sm">
                            {t('detail.personalizable', {
                                fields: personalization
                                    .map((field) => field.label)
                                    .join(', '),
                            })}
                            {surcharge > 0 && (
                                <span className="text-muted-foreground">
                                    {' '}
                                    (
                                    {t('detail.surcharge', {
                                        price: format(surcharge),
                                    })}
                                    )
                                </span>
                            )}
                        </p>
                    )}

                    {!canBuy && selected?.notifyWhenBack && (
                        <StockAlertForm
                            key={selected.id}
                            variantId={selected.id}
                        />
                    )}

                    {!canBuy && (
                        <div className="flex flex-col gap-2.5">
                            <Button
                                size="lg"
                                className="h-12 text-base"
                                onClick={() => openSheet('interest')}
                            >
                                {t('detail.interest')}
                            </Button>
                            <Button
                                variant="outline"
                                size="lg"
                                className="h-12 text-base"
                                onClick={() => openSheet('question')}
                            >
                                {t('detail.ask')}
                            </Button>
                            {data.interest_note && (
                                <p className="text-center text-xs text-muted-foreground">
                                    {data.interest_note}
                                </p>
                            )}
                        </div>
                    )}

                    {(product.isCustom || isPersonalized(personalization)) &&
                        data.custom_note && (
                            <p className="text-sm text-muted-foreground">
                                {data.custom_note}
                            </p>
                        )}

                    <div className="border-t border-border">
                        {product.description && (
                            <Section title={t('detail.description')} open>
                                <RichText html={product.description} />
                            </Section>
                        )}
                        {hasSpecs && (
                            <Section title={t('detail.specs')}>
                                <dl className="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2">
                                    {materialName && (
                                        <>
                                            <dt className="text-muted-foreground">
                                                {t('detail.material')}
                                            </dt>
                                            <dd>{materialName}</dd>
                                        </>
                                    )}
                                    {(specs.length ||
                                        specs.width ||
                                        specs.height) && (
                                        <>
                                            <dt className="text-muted-foreground">
                                                {t('detail.dimensions')}
                                            </dt>
                                            <dd>
                                                {[
                                                    specs.length,
                                                    specs.width,
                                                    specs.height,
                                                ]
                                                    .filter(Boolean)
                                                    .map((mm) =>
                                                        new Intl.NumberFormat(
                                                            intl,
                                                        ).format(
                                                            (mm as number) / 10,
                                                        ),
                                                    )
                                                    .join(' × ')}{' '}
                                                cm
                                            </dd>
                                        </>
                                    )}
                                    {specs.weight && (
                                        <>
                                            <dt className="text-muted-foreground">
                                                {t('detail.weight')}
                                            </dt>
                                            <dd>{specs.weight} g</dd>
                                        </>
                                    )}
                                </dl>
                            </Section>
                        )}
                        {data.shipping_text && (
                            <Section title={data.shipping_title}>
                                <RichText html={data.shipping_text} />
                            </Section>
                        )}
                    </div>
                </div>
            </div>

            {/* Telemóvel: o preço e o botão ficam sempre à mão. Quando se
                pode comprar, a barra é do buy-box (o botão é o "Adicionar"). */}
            {!canBuy && (
                <div className="fixed inset-x-0 bottom-0 z-30 flex items-center gap-3 border-t border-border/60 bg-background/95 px-4 py-3 backdrop-blur md:hidden">
                    {barInfo}
                    <Button onClick={() => openSheet('interest')}>
                        {t('detail.interest')}
                    </Button>
                </div>
            )}

            <InterestSheet
                open={interestOpen}
                onOpenChange={setInterestOpen}
                mode={mode}
                product={product}
                variantId={selected?.id ?? null}
                variantLabel={variantLabel}
                price={selected ? format(selected.price) : null}
                note={data.interest_note}
            />
        </section>
    );
}
