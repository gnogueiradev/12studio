/**
 * A galeria de media (/admin/media): as imagens da biblioteca e as
 * fotografias dos produtos. Ver App\Http\Controllers\Admin\MediaGalleryController.
 */

export type GalleryOrigin = 'biblioteca' | 'produto';

/** O valor do filtro no URL (`?origem=`); null são todas. */
export type GalleryOriginFilter = 'biblioteca' | 'produtos' | null;

export type GalleryItem = {
    /** `biblioteca-12` ou `produto-34`: o `?ver=` do detalhe. */
    key: string;
    origin: GalleryOrigin;
    id: number;
    /** O nome do ficheiro (biblioteca) ou o do produto. */
    name: string;
    alt: string | null;
    width: number | null;
    height: number | null;
    /** Só a biblioteca o guarda; nas fotografias vem no detalhe. */
    size: number | null;
    createdAt: string | null;
    image: {
        src: string;
        srcset: string | null;
        width: number | null;
        height: number | null;
        alt: string;
    };
    product: {
        id: number;
        name: string;
        status: string;
        href: string;
    } | null;
};

export type MediaUsageType =
    'page' | 'theme' | 'email_template' | 'email_model' | 'campaign';

export type MediaUsage = {
    type: MediaUsageType;
    label: string;
    href: string | null;
};

export type GalleryDetail = GalleryItem & {
    mime: string | null;
    /** O endereço público do original, para copiar. */
    url: string;
    usages: MediaUsage[];
    /** Só uma imagem da biblioteca que ninguém usa. */
    deletable: boolean;
    /** Nas fotografias: é a principal do produto. */
    primary?: boolean;
};
