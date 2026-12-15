import { Link } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import { ResponsiveImage } from '@/components/store/responsive-image';
import { cn } from '@/lib/utils';
import type { ResponsiveImageData, StoreBlock } from '@/types/store';
import { BlockHeading, BlockSection } from './section';

type Category = {
    name: string;
    description: string | null;
    href: string;
    image: ResponsiveImageData | null;
};

type Data = { title: string; subtitle: string; categories: Category[] };

const TILE_SIZES = '(min-width: 768px) 33vw, 100vw';

/**
 * Na grelha de uma secção contida, a largura para nos 1152px (max-w-6xl): as
 * tiles ficam com 363px a três por linha e 268px a quatro. Sem o teto, um
 * ecrã de 1920px pedia a versão de 640px de uma imagem que se vê com 362.
 */
function gridSizes(columns: 3 | 4): string {
    return `(min-width: 1184px) ${columns === 4 ? 268 : 363}px, ${TILE_SIZES}`;
}

function CategoryTile({
    category,
    sizes = TILE_SIZES,
    className,
}: {
    category: Category;
    sizes?: string;
    className?: string;
}) {
    return (
        <Link
            href={category.href}
            className={cn(
                'group relative flex aspect-[4/3] items-end overflow-hidden rounded-lg bg-muted p-5 text-left',
                className,
            )}
        >
            {category.image && (
                <>
                    <ResponsiveImage
                        image={{ ...category.image, alt: '' }}
                        sizes={sizes}
                        className="absolute inset-0 size-full object-cover transition-transform duration-500 group-hover:scale-[1.04]"
                    />
                    <div className="absolute inset-0 bg-gradient-to-t from-foreground/70 via-foreground/10 to-transparent" />
                </>
            )}
            <span
                className={cn(
                    'relative flex items-center gap-2 text-lg font-semibold',
                    category.image ? 'text-background' : 'text-foreground',
                )}
            >
                {category.name}
                <ArrowRight
                    aria-hidden="true"
                    className="size-4 transition-transform group-hover:translate-x-1"
                />
            </span>
        </Link>
    );
}

export function CategoriesBlock({
    block,
    nested,
}: {
    block: StoreBlock;
    nested: boolean;
}) {
    const data = block.data as Data;

    if (data.categories.length === 0) {
        return null;
    }

    // Quatro (ou oito) enchem linhas de quatro; o resto, de três.
    const columns = data.categories.length % 4 === 0 ? 4 : 3;
    const sizes =
        !nested && block.style.width === 'contained'
            ? gridSizes(columns)
            : TILE_SIZES;

    return (
        <BlockSection shell={!nested} style={block.style}>
            <BlockHeading
                title={data.title}
                subtitle={data.subtitle}
                align={block.style.align}
            />
            {block.variant === 'carousel' ? (
                <ul className="-mx-4 flex snap-x snap-mandatory gap-4 overflow-x-auto px-4 pb-2">
                    {data.categories.map((category) => (
                        <li
                            key={category.href}
                            className="w-[75%] shrink-0 snap-start @blk-sm:w-[45%] @blk-lg:w-[30%]"
                        >
                            <CategoryTile category={category} />
                        </li>
                    ))}
                </ul>
            ) : (
                <ul
                    className={cn(
                        'grid grid-cols-1 gap-4 @blk-sm:grid-cols-2',
                        // Quatro (ou oito) enchem linhas de quatro; o resto,
                        // de três — sem uma categoria sozinha na última.
                        columns === 4
                            ? '@blk-lg:grid-cols-4'
                            : '@blk-lg:grid-cols-3',
                    )}
                >
                    {data.categories.map((category) => (
                        <li key={category.href}>
                            <CategoryTile category={category} sizes={sizes} />
                        </li>
                    ))}
                </ul>
            )}
        </BlockSection>
    );
}
