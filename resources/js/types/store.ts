import type { PersonalizationField } from '@/types/shop';

/**
 * Tipos da montra pública. Espelham os arrays que o servidor monta — nunca o
 * modelo inteiro: a montra só recebe o que mostra.
 */

/** ProductImage::responsive() */
export type ResponsiveImageData = {
    src: string;
    /** "…-320.webp 320w, …-640.webp 640w"; null até o job das versões reduzidas correr. */
    srcset: string | null;
    width: number | null;
    height: number | null;
    alt: string;
};

/** Um item de menu já resolvido no servidor (StoreMenus). */
export type MenuItem = {
    label: string;
    /** Já no idioma da página ("/en/produtos") ou externo ("https://…", "mailto:…"). */
    href: string;
    external: boolean;
    children: MenuItem[];
};

export type SocialLink = {
    network: string;
    label: string;
    url: string;
};

/** A faixa de aviso (StoreSettings::announcement), já no idioma da página. */
export type Announcement = {
    text: string;
    /** Já com o prefixo do idioma quando é interno; null sem link. */
    href: string | null;
    external: boolean;
};

/** A prop `storefront` (ShareStorefront): o que o StoreLayout mostra. */
export type Storefront = {
    menus: { header: MenuItem[]; footer: MenuItem[] };
    contact: {
        email?: string;
        phone?: string;
        address?: string;
        hours?: string;
        responseHours?: number;
    };
    social: SocialLink[];
    categories: { label: string; href: string }[];
    /**
     * O logotipo do tema com as versões WebP reduzidas, ou null (fica o nome
     * da loja). O `alt` vem vazio: quem o desenha põe o nome da loja.
     */
    logo: ResponsiveImageData | null;
    /** A faixa de aviso do topo, ou null quando está desligada. */
    announcement: Announcement | null;
    /** A hora a que a página abriu, encriptada (anti-spam das conversas). */
    form: { started: string };
    /** Este visitante pode comprar (o interruptor das compras). */
    shop: boolean;
    /** Peças no carrinho; 0 sem carrinho. */
    cartCount: number;
    /** O limite geral de peças por linha (config('shop.cart.max_qty')). */
    maxQty: number;
    /** O cliente com sessão (guarda `customer`), ou null. */
    customer: { name: string } | null;
    /** O aviso de cookies (App\Store\CookieConsent). */
    cookies: CookieConsentState;
    /** O Pixel da Meta (App\\Marketing\\MetaPixel); null = desligado. */
    metaPixelId: string | null;
    /** Esta página conta como visita (sem equipa nem pré-visualização). */
    visitStats: { track: boolean };
};

/** Uma categoria opcional do aviso de cookies; as necessárias não se escolhem. */
export type CookieCategory =
    'media' | 'personalization' | 'marketing' | 'statistics';

export type CookieConsentState = {
    /** O visitante já escolheu (e viu todas as categorias de hoje). */
    decided: boolean;
    /** As categorias que aceitou. */
    categories: CookieCategory[];
    /** As que a loja tem hoje: uma sem nada por trás não aparece. */
    offered: CookieCategory[];
};

/** Um link de bloco já resolvido (PageRenderer). */
export type BlockLink = {
    label: string;
    /** Já no idioma da página quando é interno. */
    href: string;
    external: boolean;
};

export type BlockStyle = {
    bg: 'default' | 'muted' | 'accent' | 'dark' | 'gold';
    spacing: 'sm' | 'md' | 'lg';
    width: 'contained' | 'full';
    align: 'start' | 'center';
};

export type StoreDevice = 'desktop' | 'tablet' | 'mobile';

/** Valores por dispositivo; o que falta herda do tamanho acima. */
export type StoreDeviceValues<T = unknown> = Partial<Record<StoreDevice, T>>;

/** Um elemento como o PageRenderer o entrega. */
export type StoreBlock = {
    id: string;
    type: string;
    label?: string | null;
    variant: string | null;
    style: BlockStyle;
    shell?: boolean;
    styleProps?: Record<string, StoreDeviceValues>;
    advanced?: Record<string, StoreDeviceValues>;
    data: Record<string, unknown>;
};

/** Um contentor da árvore da página. */
export type StoreContainer = {
    id: string;
    type: 'container';
    label: string | null;
    style: Record<string, StoreDeviceValues>;
    advanced: Record<string, StoreDeviceValues>;
    bgImage: ResponsiveImageData | null;
    children: StoreNode[];
};

export type StoreNode = StoreContainer | StoreBlock;

/** App\Store\ProductCard::make() */
export type ProductCardData = {
    id: number;
    name: string;
    slug: string;
    href: string;
    category: string | null;
    price: {
        from: number | null;
        to: number | null;
        compareAt: number | null;
        varies: boolean;
    };
    image: ResponsiveImageData | null;
    hoverImage: ResponsiveImageData | null;
    colors: { name: string; hex: string }[];
    moreColors: number;
    availability: 'ready' | 'made_to_order' | 'custom' | 'sold_out';
    /** Tem campos que o cliente preenche (nome, cor das letras...). */
    personalizable: boolean;
    isNew: boolean;
    onSale: boolean;
};

export type StorePageData = {
    key: string;
    title: string;
    /** O admin a ver uma página que ainda não está publicada. */
    draft: boolean;
    /** A página dentro do iframe do editor de páginas (só admin). */
    preview?: boolean;
    /** A árvore da página: contentores na raiz, elementos nas folhas. */
    blocks: StoreNode[];
};

/** A prop `catalog` (CatalogController). */
export type CatalogData = {
    /** O caminho da listagem, já no idioma ("/en/produtos", "/categoria/vasos"). */
    path: string;
    category: string | null;
    filters: {
        q: string;
        cor: number[];
        material: number[];
        preco_min: number | null;
        preco_max: number | null;
        disponibilidade: 'pronto' | 'encomenda' | null;
        ordem: string;
    };
    filtered: boolean;
    facets: {
        categories: { name: string; slug: string }[];
        colors: { id: number; name: string; hex: string }[];
        materials: { id: number; name: string }[];
        price: { min: number; max: number };
    };
    total: number;
};

/** O "carregar mais" do Inertia: a página atual e as que já se juntaram. */
export type ScrollData<T> = { data: T[] };

export type ProductVariantData = {
    id: number;
    colorId: number | null;
    materialId: number | null;
    size: string | null;
    price: number;
    compareAt: number | null;
    ready: boolean;
    specs: {
        length?: number;
        width?: number;
        height?: number;
        weight?: number;
    };
    /** Buyable::check(variante, 1): se vai para o carrinho, e como. */
    buy: {
        ok: boolean;
        mode: 'in_stock' | 'made_to_order' | null;
        /** O teto do seletor de quantidade; null = só o limite geral. */
        maxQty: number | null;
        /** Peças prontas a enviar já (até ao limite geral); 0 por encomenda. */
        ready: number;
    };
    /** Esgotada, de um produto de stock sem encomenda: o "Avisa-me quando voltar". */
    notifyWhenBack: boolean;
    /**
     * O prazo [min, max] de cada quantidade, no índice `qtd - 1`, feito no
     * servidor (LeadTime). Só a quem pode comprar e onde há produção; null
     * de resto. O seletor escolhe daqui, nunca faz a conta.
     */
    leadByQty: ([number, number] | null)[] | null;
};

export type ProductImageData = ResponsiveImageData & {
    id: number;
    colorId: number | null;
    variantId: number | null;
};

/** App\Store\ProductDetail::make() */
export type ProductDetailData = {
    id: number;
    name: string;
    slug: string;
    href: string;
    description: string;
    category: { name: string; href: string } | null;
    price: ProductCardData['price'];
    availability: ProductCardData['availability'];
    leadDays: [number, number] | null;
    /** O prazo de produção, para quem pode comprar mais do que há pronto; senão null. */
    orderLeadDays: [number, number] | null;
    isCustom: boolean;
    images: ProductImageData[];
    colors: { id: number; name: string; hex: string }[];
    materials: { id: number; name: string }[];
    sizes: string[];
    variants: ProductVariantData[];
    defaultVariantId: number | null;
    personalization: {
        fields: PersonalizationField[];
        surcharge: number | null;
    } | null;
    /** O admin a ver um produto que não está à venda. */
    preview: boolean;
};
