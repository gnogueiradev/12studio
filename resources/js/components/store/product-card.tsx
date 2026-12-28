import { Link } from '@inertiajs/react';
import { ResponsiveImage } from '@/components/store/responsive-image';
import { useT } from '@/lib/i18n';
import { usePrice } from '@/lib/money';
import { cn } from '@/lib/utils';
import type { ProductCardData } from '@/types/store';

/** "12,90 €", "desde 12,90 €", com o preço riscado em promoção. */
export function ProductPrice({
    price,
    className,
}: {
    price: ProductCardData['price'];
    className?: string;
}) {
    const t = useT();
    const format = usePrice();

    if (price.from === null) {
        return null;
    }

    const amount = format(price.from);

    return (
        <p className={cn('flex flex-wrap items-baseline gap-x-2', className)}>
            <span className={cn(price.compareAt !== null && 'text-gold-text')}>
                {price.varies ? t('product.from', { price: amount }) : amount}
            </span>
            {price.compareAt !== null && (
                <s className="text-sm text-muted-foreground">
                    {format(price.compareAt)}
                </s>
            )}
        </p>
    );
}

/**
 * O cartão de produto da montra. A imagem troca para a segunda foto ao passar
 * o rato (só em ecrãs com rato). As bolinhas mostram as cores disponíveis.
 */
export function ProductCard({
    product,
    sizes = '(min-width: 1024px) 25vw, (min-width: 768px) 33vw, 50vw',
    priority = false,
    headingLevel = 3,
    showCategory = true,
}: {
    product: ProductCardData;
    sizes?: string;
    priority?: boolean;
    /** h2 onde a grelha vem logo a seguir ao título da página (catálogo). */
    headingLevel?: 2 | 3;
    /** Desligado na página de uma categoria: lá todos os cartões diriam o mesmo. */
    showCategory?: boolean;
}) {
    const t = useT();
    const Heading = headingLevel === 2 ? 'h2' : 'h3';

    const badge = product.onSale
        ? t('product.badge.sale')
        : product.availability === 'sold_out'
          ? t('product.badge.sold_out')
          : product.availability === 'custom'
            ? t('product.badge.custom')
            : product.personalizable
              ? t('product.badge.personalizable')
              : product.isNew
                ? t('product.badge.new')
                : product.availability === 'made_to_order'
                  ? t('product.badge.made_to_order')
                  : null;

    return (
        // A altura toda da linha da grelha: o preço e as cores encostam ao
        // fundo, e assim ficam alinhados com os dos cartões ao lado mesmo
        // quando um nome ocupa duas linhas.
        <article className="group relative flex h-full flex-col">
            <div className="relative aspect-square overflow-hidden rounded-lg bg-muted">
                {product.image ? (
                    <>
                        <ResponsiveImage
                            image={product.image}
                            sizes={sizes}
                            priority={priority}
                            className="size-full object-cover transition-transform duration-500 group-hover:scale-[1.03]"
                        />
                        {product.hoverImage && (
                            <ResponsiveImage
                                image={{ ...product.hoverImage, alt: '' }}
                                sizes={sizes}
                                aria-hidden="true"
                                className="absolute inset-0 size-full object-cover opacity-0 transition-opacity duration-300 [@media(hover:hover)]:group-hover:opacity-100"
                            />
                        )}
                    </>
                ) : (
                    <div className="flex size-full items-center justify-center text-xs text-muted-foreground">
                        {t('product.no_image')}
                    </div>
                )}
                {badge && (
                    <span
                        className={cn(
                            'absolute top-3 left-3 rounded-full px-2.5 py-1 text-xs font-medium',
                            product.onSale
                                ? 'bg-gold text-gold-foreground'
                                : 'bg-background/90 text-foreground',
                        )}
                    >
                        {badge}
                    </span>
                )}
            </div>

            <div className="mt-3 flex flex-1 flex-col text-left">
                {showCategory && product.category && (
                    <p className="mb-1 text-xs text-muted-foreground">
                        {product.category}
                    </p>
                )}
                <Heading className="line-clamp-2 text-sm leading-snug text-pretty">
                    <Link
                        href={product.href}
                        className="outline-none after:absolute after:inset-0 after:rounded-lg after:content-[''] focus-visible:after:ring-2 focus-visible:after:ring-ring focus-visible:after:ring-offset-2 focus-visible:after:ring-offset-background"
                    >
                        {product.name}
                    </Link>
                </Heading>
                <div className="mt-auto pt-2">
                    <ProductPrice
                        price={product.price}
                        // 15 px e o riscado mais pequeno: num cartão de
                        // telemóvel (160 px) "desde 12,00 € 15,00 €" tem de
                        // caber numa linha, ou o preço parte-se em dois.
                        className="gap-x-1.5 text-[0.9375rem] font-semibold tabular-nums [&_s]:text-xs [&_s]:font-normal"
                    />
                    {/* A linha das cores existe sempre, mesmo vazia: sem ela
                        o preço de uma peça de cor única descia para o sítio
                        das bolinhas das vizinhas. */}
                    {product.colors.length > 1 ? (
                        <ul
                            className="mt-2 flex h-3.5 items-center gap-1.5"
                            aria-label={t('product.colors')}
                        >
                            {product.colors.map((color) => (
                                <li
                                    key={color.name}
                                    title={color.name}
                                    className="size-3.5 rounded-full border border-foreground/20"
                                    style={{ backgroundColor: color.hex }}
                                >
                                    <span className="sr-only">
                                        {color.name}
                                    </span>
                                </li>
                            ))}
                            {product.moreColors > 0 && (
                                <li className="text-xs text-muted-foreground">
                                    +{product.moreColors}
                                </li>
                            )}
                        </ul>
                    ) : (
                        <div aria-hidden="true" className="mt-2 h-3.5" />
                    )}
                </div>
            </div>
        </article>
    );
}
