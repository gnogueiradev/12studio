import { ResponsiveImage } from '@/components/store/responsive-image';
import { cn } from '@/lib/utils';
import type { BlockLink, ResponsiveImageData, StoreBlock } from '@/types/store';
import { LinkButton } from './link-button';
import { BlockSection } from './section';

type Data = {
    eyebrow: string;
    title: string;
    subtitle: string;
    primary: BlockLink | null;
    secondary: BlockLink | null;
    image: ResponsiveImageData | null;
};

// A entrada sobe e aparece só com opacity e transform (animate-rise-in, em
// app.css): o `enter` do tw-animate-css leva também um `filter: blur()`, e um
// filtro tira a animação do compositor (PageSpeed: "animações não
// compostas"), no bloco que costuma ser o LCP da página.
const RISE_IN = 'motion-safe:animate-rise-in';

// A imagem do hero partido ocupa meia secção. Numa secção contida, a largura
// para nos 1152px (max-w-6xl): a meia coluna fica nos 528px e, sem o teto, um
// ecrã largo pedia a versão de 1024px de uma imagem que se vê com metade.
const SPLIT_SIZES = '(min-width: 768px) 50vw, 100vw';
const SPLIT_SIZES_CONTAINED = `(min-width: 1184px) 528px, ${SPLIT_SIZES}`;

export function HeroBlock({
    block,
    first,
    nested,
}: {
    block: StoreBlock;
    first: boolean;
    nested: boolean;
}) {
    const data = block.data as Data;
    const variant = block.variant ?? 'split';
    const centered = variant === 'centered' || block.style.align === 'center';

    // O primeiro bloco da página leva o <h1>; os outros heros, <h2>.
    const Heading = first ? 'h1' : 'h2';

    const text = (
        <div
            className={cn(
                'flex max-w-2xl flex-col gap-5',
                RISE_IN,
                centered && 'mx-auto items-center text-center',
            )}
        >
            {data.eyebrow && (
                <p className="text-xs font-medium tracking-[0.2em] text-gold-text uppercase">
                    {data.eyebrow}
                </p>
            )}
            <Heading className="text-4xl leading-[1.05] font-semibold tracking-tight text-balance md:text-5xl lg:text-6xl">
                {data.title}
            </Heading>
            {data.subtitle && (
                <p className="text-lg text-pretty text-muted-foreground md:text-xl">
                    {data.subtitle}
                </p>
            )}
            {(data.primary || data.secondary) && (
                <div
                    className={cn(
                        'mt-2 flex flex-wrap gap-3',
                        centered && 'justify-center',
                    )}
                >
                    <LinkButton link={data.primary} />
                    <LinkButton link={data.secondary} variant="outline" />
                </div>
            )}
        </div>
    );

    if (variant === 'background' && data.image) {
        return (
            <section className="dark relative isolate overflow-hidden bg-background text-foreground">
                <ResponsiveImage
                    image={data.image}
                    sizes="100vw"
                    priority={first}
                    className="absolute inset-0 -z-10 size-full object-cover"
                />
                <div className="absolute inset-0 -z-10 bg-background/60" />
                <div className="mx-auto flex min-h-[70vh] w-full max-w-6xl items-center px-4 py-24">
                    {text}
                </div>
            </section>
        );
    }

    if (variant === 'split' && data.image) {
        return (
            <BlockSection shell={!nested} style={block.style}>
                <div className="grid items-center gap-10 @blk-md:grid-cols-2 @blk-md:gap-16">
                    {text}
                    <div
                        className={cn(
                            'aspect-[4/5] overflow-hidden rounded-xl bg-muted @blk-md:aspect-square',
                            'motion-safe:animate-rise-in-late',
                        )}
                    >
                        <ResponsiveImage
                            image={data.image}
                            sizes={
                                !nested && block.style.width === 'contained'
                                    ? SPLIT_SIZES_CONTAINED
                                    : SPLIT_SIZES
                            }
                            priority={first}
                            className="size-full object-cover"
                        />
                    </div>
                </div>
            </BlockSection>
        );
    }

    return (
        <BlockSection shell={!nested} style={block.style}>
            {text}
        </BlockSection>
    );
}
