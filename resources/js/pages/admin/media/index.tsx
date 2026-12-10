import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    Copy,
    ExternalLink,
    ImageIcon,
    ImagePlus,
    Search,
    Trash2,
    Upload,
} from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { FilterChip } from '@/components/admin/filter-chip';
import { PageHeader } from '@/components/admin/page-header';
import { Pagination } from '@/components/admin/pagination';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { cn } from '@/lib/utils';
import { update as updateProductImage } from '@/routes/admin/imagens';
import { apagar, index } from '@/routes/admin/media';
import {
    destroy as destroyMedia,
    store as storeMedia,
    update as updateMedia,
} from '@/routes/admin/montra/media';
import type {
    GalleryDetail,
    GalleryItem,
    GalleryOriginFilter,
    MediaUsageType,
} from '@/types/media';
import type { Paginated } from '@/types/pagination';

type Filters = {
    origem: GalleryOriginFilter;
    q: string;
};

type Props = {
    items: Paginated<GalleryItem>;
    counts: { biblioteca: number; produto: number };
    filters: Filters;
    detail: GalleryDetail | null;
};

const USAGE_LABELS: Record<MediaUsageType, string> = {
    page: 'Página da montra',
    theme: 'Tema (logótipo ou favicon)',
    email_template: 'Template de email',
    email_model: 'Modelo de newsletter',
    campaign: 'Campanha',
};

const dateTime = new Intl.DateTimeFormat('pt-PT', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
});

function formatSize(bytes: number | null): string | null {
    if (bytes === null) {
        return null;
    }

    return bytes >= 1024 * 1024
        ? `${(bytes / 1024 / 1024).toFixed(1)} MB`
        : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

function dimensions(item: GalleryItem): string | null {
    return item.width && item.height ? `${item.width}×${item.height}` : null;
}

/**
 * Media: todas as imagens da loja num sítio. As da biblioteca (blocos da
 * montra, emails, logótipo) carregam-se, editam-se e apagam-se aqui, desde
 * que ninguém as use; as fotografias dos produtos só se mostram, com o link
 * para o produto, onde se apagam e reordenam.
 */
export default function MediaGallery({
    items,
    counts,
    filters,
    detail,
}: Props) {
    const [query, setQuery] = useState(filters.q);
    const fileInput = useRef<HTMLInputElement>(null);
    const [uploading, setUploading] = useState(false);
    // A imagem aberta no detalhe: abre logo com o que a grelha já sabe, e o
    // resto (tamanho, onde é usada) chega por um reload parcial.
    const [openKey, setOpenKey] = useState<string | null>(detail?.key ?? null);
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [confirmBulk, setConfirmBulk] = useState(false);
    const [deletingBulk, setDeletingBulk] = useState(false);
    const dragDepth = useRef(0);
    const [dragging, setDragging] = useState(false);
    const { errors } = usePage().props;
    const fieldErrors = errors as Record<string, string | undefined>;
    const uploadError =
        fieldErrors.files ??
        Object.entries(fieldErrors).find(([key]) =>
            key.startsWith('files.'),
        )?.[1];

    // Só contam as que estão nesta página (as apagadas saem sozinhas).
    const libraryOnPage = items.data.filter(
        (item) => item.origin === 'biblioteca',
    );
    const selectedIds = libraryOnPage
        .map((item) => item.id)
        .filter((id) => selected.has(id));
    const allSelected =
        libraryOnPage.length > 0 && selectedIds.length === libraryOnPage.length;

    const baseQuery = (next: Partial<Filters> = {}, page?: number) =>
        Object.fromEntries(
            Object.entries({
                ...filters,
                ...next,
                page: page && page > 1 ? page : null,
            }).filter(([, value]) => value !== null && value !== ''),
        ) as Record<string, string | number>;

    const visit = (next: Partial<Filters>) => {
        setSelected(new Set());
        router.get(index().url, baseQuery(next), {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const openDetail = (key: string) => {
        setOpenKey(key);
        router.get(
            index().url,
            { ...baseQuery({}, items.current_page), ver: key },
            {
                only: ['detail'],
                preserveState: true,
                preserveScroll: true,
            },
        );
    };

    const closeDetail = () => {
        setOpenKey(null);
        router.get(index().url, baseQuery({}, items.current_page), {
            only: ['detail'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    };

    const toggle = (id: number, on: boolean) =>
        setSelected((current) => {
            const next = new Set(current);

            if (on) {
                next.add(id);
            } else {
                next.delete(id);
            }

            return next;
        });

    const upload = (files: FileList | null) => {
        if (!files || files.length === 0) {
            return;
        }

        setUploading(true);
        router.post(
            storeMedia().url,
            { files: Array.from(files) },
            {
                forceFormData: true,
                preserveScroll: true,
                onFinish: () => {
                    setUploading(false);

                    if (fileInput.current) {
                        fileInput.current.value = '';
                    }
                },
            },
        );
    };

    const hasFiles = (event: React.DragEvent) =>
        Array.from(event.dataTransfer.types).includes('Files');

    const shown =
        openKey === null
            ? null
            : detail?.key === openKey
              ? detail
              : (items.data.find((item) => item.key === openKey) ?? null);
    const filtered = filters.q !== '' || filters.origem !== null;

    return (
        <>
            <Head title="Media" />
            <div
                className="relative flex h-full flex-1 flex-col gap-4 p-4"
                onDragEnter={(event) => {
                    if (!hasFiles(event)) {
                        return;
                    }

                    dragDepth.current += 1;
                    setDragging(true);
                }}
                onDragOver={(event) =>
                    hasFiles(event) && event.preventDefault()
                }
                onDragLeave={() => {
                    dragDepth.current = Math.max(0, dragDepth.current - 1);
                    setDragging(dragDepth.current > 0);
                }}
                onDrop={(event) => {
                    if (!hasFiles(event)) {
                        return;
                    }

                    event.preventDefault();
                    dragDepth.current = 0;
                    setDragging(false);

                    if (!uploading) {
                        upload(event.dataTransfer.files);
                    }
                }}
            >
                {dragging && (
                    <div className="pointer-events-none absolute inset-2 z-20 flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed border-primary bg-background/90 text-sm font-medium">
                        <ImagePlus aria-hidden className="size-8" />
                        Larga as imagens para as carregar na biblioteca
                    </div>
                )}
                <PageHeader
                    title="Media"
                    description="Todas as imagens da loja: a biblioteca (blocos da montra, emails, logótipo e favicon) e as fotografias dos produtos. Arrasta imagens para esta página para as carregar na biblioteca."
                >
                    <input
                        ref={fileInput}
                        type="file"
                        accept="image/jpeg,image/png,image/webp"
                        multiple
                        className="sr-only"
                        aria-label="Carregar imagens"
                        onChange={(event) => upload(event.target.files)}
                    />
                    <Button
                        onClick={() => fileInput.current?.click()}
                        disabled={uploading}
                    >
                        {uploading ? <Spinner /> : <Upload />}
                        Carregar imagens
                    </Button>
                </PageHeader>

                <div className="flex flex-wrap items-center gap-2">
                    <FilterChip
                        text="Todas"
                        active={filters.origem === null}
                        count={counts.biblioteca + counts.produto}
                        onClick={() => visit({ origem: null })}
                    />
                    <FilterChip
                        text="Biblioteca"
                        active={filters.origem === 'biblioteca'}
                        count={counts.biblioteca}
                        onClick={() => visit({ origem: 'biblioteca' })}
                    />
                    <FilterChip
                        text="Produtos"
                        active={filters.origem === 'produtos'}
                        count={counts.produto}
                        onClick={() => visit({ origem: 'produtos' })}
                    />
                    <form
                        className="relative ml-auto w-full sm:w-72"
                        onSubmit={(event) => {
                            event.preventDefault();
                            visit({ q: query.trim() });
                        }}
                    >
                        <Search
                            aria-hidden
                            className="absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                        />
                        <Input
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder="Nome, texto alternativo ou produto"
                            aria-label="Procurar imagens"
                            className="pl-8"
                        />
                    </form>
                </div>

                <InputError message={uploadError} />
                {openKey === null && <InputError message={fieldErrors.media} />}

                {libraryOnPage.length > 0 && (
                    <div className="flex min-h-9 flex-wrap items-center gap-3 text-sm">
                        <label className="flex items-center gap-2 text-muted-foreground">
                            <Checkbox
                                checked={
                                    allSelected
                                        ? true
                                        : selectedIds.length > 0
                                          ? 'indeterminate'
                                          : false
                                }
                                onCheckedChange={(checked) =>
                                    setSelected(
                                        checked === true
                                            ? new Set(
                                                  libraryOnPage.map(
                                                      (item) => item.id,
                                                  ),
                                              )
                                            : new Set(),
                                    )
                                }
                                aria-label="Selecionar as imagens da biblioteca desta página"
                            />
                            {selectedIds.length === 0
                                ? 'Selecionar da biblioteca'
                                : selectedIds.length === 1
                                  ? '1 selecionada'
                                  : `${selectedIds.length} selecionadas`}
                        </label>
                        {selectedIds.length > 0 && (
                            <Button
                                variant="destructive"
                                size="sm"
                                onClick={() => setConfirmBulk(true)}
                            >
                                <Trash2 />
                                Apagar
                            </Button>
                        )}
                    </div>
                )}

                {items.data.length === 0 ? (
                    filtered ? (
                        <div className="flex flex-col items-center gap-2 py-16 text-center text-sm text-muted-foreground">
                            <ImageIcon aria-hidden className="size-8" />
                            Nenhuma imagem com estes filtros.
                        </div>
                    ) : (
                        <button
                            type="button"
                            onClick={() => fileInput.current?.click()}
                            disabled={uploading}
                            className={cn(
                                'flex flex-col items-center justify-center gap-3 rounded-xl border-2 border-dashed border-border px-6 py-20 text-center transition-colors',
                                'hover:border-foreground/40 hover:bg-muted/40 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                            )}
                        >
                            <span className="flex size-12 items-center justify-center rounded-full bg-muted">
                                {uploading ? (
                                    <Spinner className="size-5" />
                                ) : (
                                    <ImagePlus aria-hidden className="size-5" />
                                )}
                            </span>
                            <span className="font-medium">
                                Arrasta as imagens para aqui
                            </span>
                            <span className="text-sm text-muted-foreground">
                                ou carrega para escolher do computador. JPG, PNG
                                ou WebP até 5 MB, até 10 de cada vez.
                            </span>
                        </button>
                    )
                ) : (
                    <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4 xl:grid-cols-6">
                        {items.data.map((item) => (
                            <GalleryCard
                                key={item.key}
                                item={item}
                                selected={
                                    item.origin === 'biblioteca' &&
                                    selected.has(item.id)
                                }
                                selecting={selectedIds.length > 0}
                                onToggle={(on) => toggle(item.id, on)}
                                onOpen={() => openDetail(item.key)}
                            />
                        ))}
                    </ul>
                )}
                <Pagination page={items} noun="imagens" />
            </div>

            <DetailDialog
                item={shown}
                loading={shown !== null && shown !== detail}
                error={fieldErrors.media}
                onClose={closeDetail}
            />

            <ConfirmDialog
                open={confirmBulk}
                onOpenChange={setConfirmBulk}
                processing={deletingBulk}
                title={
                    selectedIds.length === 1
                        ? 'Apagar esta imagem?'
                        : `Apagar ${selectedIds.length} imagens?`
                }
                description="Saem da biblioteca e do servidor. As que alguma página, o tema ou um email ainda usam ficam, e dizemos-te quais e onde."
                confirmLabel="Apagar"
                destructive
                onConfirm={() => {
                    setDeletingBulk(true);
                    router.delete(apagar().url, {
                        data: { ids: selectedIds },
                        preserveScroll: true,
                        onFinish: () => {
                            setDeletingBulk(false);
                            setConfirmBulk(false);
                            setSelected(new Set());
                        },
                    });
                }}
            />
        </>
    );
}

function GalleryCard({
    item,
    selected,
    selecting,
    onToggle,
    onOpen,
}: {
    item: GalleryItem;
    selected: boolean;
    selecting: boolean;
    onToggle: (on: boolean) => void;
    onOpen: () => void;
}) {
    const meta = [dimensions(item), formatSize(item.size)]
        .filter(Boolean)
        .join(' · ');

    return (
        <li
            className={cn(
                'group relative flex flex-col overflow-hidden rounded-lg border bg-card',
                selected
                    ? 'border-primary ring-2 ring-primary/40'
                    : 'border-border/60',
            )}
        >
            {item.origin === 'biblioteca' ? (
                <Checkbox
                    checked={selected}
                    onCheckedChange={(checked) => onToggle(checked === true)}
                    aria-label={`Selecionar ${item.name}`}
                    className={cn(
                        'absolute top-2 left-2 z-10 size-5 bg-background shadow-sm transition-opacity',
                        !selected &&
                            !selecting &&
                            'pointer-fine:opacity-0 pointer-fine:group-focus-within:opacity-100 pointer-fine:group-hover:opacity-100',
                    )}
                />
            ) : (
                <Badge
                    variant="secondary"
                    className="absolute top-2 left-2 z-10 shadow-sm"
                >
                    Produto
                </Badge>
            )}
            <button
                type="button"
                onClick={onOpen}
                className="block focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none focus-visible:ring-inset"
                aria-label={`Ver ${item.name}`}
            >
                <img
                    src={item.image.src}
                    srcSet={item.image.srcset ?? undefined}
                    sizes="(min-width: 1280px) 16vw, (min-width: 640px) 33vw, 50vw"
                    alt={item.alt ?? ''}
                    loading="lazy"
                    className="aspect-square w-full object-cover"
                />
            </button>
            <div className="grid gap-0.5 p-2">
                <p className="truncate text-xs font-medium" title={item.name}>
                    {item.name}
                </p>
                <p className="truncate text-xs text-muted-foreground">
                    {meta || ' '}
                </p>
            </div>
        </li>
    );
}

function DetailDialog({
    item,
    loading,
    error,
    onClose,
}: {
    item: GalleryItem | GalleryDetail | null;
    loading: boolean;
    error: string | undefined;
    onClose: () => void;
}) {
    const [confirmDelete, setConfirmDelete] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const detail = item !== null && 'usages' in item ? item : null;

    return (
        <Dialog
            open={item !== null}
            onOpenChange={(open) => !open && onClose()}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                {item !== null && (
                    <>
                        <DialogHeader>
                            <DialogTitle className="truncate pr-6">
                                {item.name}
                            </DialogTitle>
                            <DialogDescription>
                                {item.origin === 'biblioteca'
                                    ? 'Imagem da biblioteca.'
                                    : 'Fotografia de produto. Apaga-se e reordena-se na página do produto.'}
                            </DialogDescription>
                        </DialogHeader>

                        <div className="grid gap-6 md:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                            <div className="flex items-center justify-center overflow-hidden rounded-lg bg-muted">
                                <img
                                    src={item.image.src}
                                    srcSet={item.image.srcset ?? undefined}
                                    sizes="(min-width: 768px) 24rem, 90vw"
                                    alt={item.alt ?? ''}
                                    className="max-h-[60vh] w-full object-contain"
                                />
                            </div>

                            <div className="grid content-start gap-4 text-sm">
                                <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1">
                                    <dt className="text-muted-foreground">
                                        Dimensões
                                    </dt>
                                    <dd>{dimensions(item) ?? '—'}</dd>
                                    <dt className="text-muted-foreground">
                                        Tamanho
                                    </dt>
                                    <dd>
                                        {formatSize(
                                            detail?.size ?? item.size,
                                        ) ?? (loading ? '…' : '—')}
                                    </dd>
                                    <dt className="text-muted-foreground">
                                        Tipo
                                    </dt>
                                    <dd>
                                        {detail?.mime ?? (loading ? '…' : '—')}
                                    </dd>
                                    <dt className="text-muted-foreground">
                                        Carregada
                                    </dt>
                                    <dd>
                                        {item.createdAt
                                            ? dateTime.format(
                                                  new Date(item.createdAt),
                                              )
                                            : '—'}
                                    </dd>
                                </dl>

                                <AltForm
                                    key={`${item.key}:${item.alt ?? ''}`}
                                    item={item}
                                />

                                {detail && <CopyUrl url={detail.url} />}

                                <Usage item={item} detail={detail} />

                                <InputError message={error} />
                            </div>
                        </div>

                        {item.origin === 'biblioteca' && (
                            <div className="flex flex-wrap items-center justify-end gap-3 border-t border-border/60 pt-4">
                                {detail && !detail.deletable && (
                                    <p className="mr-auto text-xs text-muted-foreground">
                                        Está em uso: tira-a de lá para a poderes
                                        apagar.
                                    </p>
                                )}
                                <Button
                                    variant="destructive"
                                    disabled={
                                        detail === null || !detail.deletable
                                    }
                                    onClick={() => setConfirmDelete(true)}
                                >
                                    <Trash2 />
                                    Apagar
                                </Button>
                            </div>
                        )}

                        <ConfirmDialog
                            open={confirmDelete}
                            onOpenChange={setConfirmDelete}
                            processing={deleting}
                            title="Apagar esta imagem?"
                            description="Sai da biblioteca e do servidor."
                            confirmLabel="Apagar"
                            destructive
                            onConfirm={() => {
                                setDeleting(true);
                                router.delete(destroyMedia(item.id).url, {
                                    preserveScroll: true,
                                    // Em uso, volta com o erro (onError) e
                                    // o detalhe fica aberto a dizer onde.
                                    onSuccess: onClose,
                                    onFinish: () => {
                                        setDeleting(false);
                                        setConfirmDelete(false);
                                    },
                                });
                            }}
                        />
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

function AltForm({ item }: { item: GalleryItem }) {
    const [alt, setAlt] = useState(item.alt ?? '');
    const [saving, setSaving] = useState(false);
    const dirty = alt !== (item.alt ?? '');
    const { errors } = usePage().props;
    const id = `alt-${item.key}`;

    return (
        <form
            className="grid gap-1.5"
            onSubmit={(event) => {
                event.preventDefault();
                setSaving(true);
                router.patch(
                    item.origin === 'biblioteca'
                        ? updateMedia(item.id).url
                        : updateProductImage(item.id).url,
                    { alt },
                    {
                        preserveScroll: true,
                        preserveState: true,
                        onFinish: () => setSaving(false),
                    },
                );
            }}
        >
            <Label htmlFor={id}>Texto alternativo</Label>
            <div className="flex gap-2">
                <Input
                    id={id}
                    value={alt}
                    maxLength={160}
                    placeholder="Descreve a imagem"
                    onChange={(event) => setAlt(event.target.value)}
                />
                <Button type="submit" disabled={!dirty || saving}>
                    {saving && <Spinner />}
                    Guardar
                </Button>
            </div>
            <InputError message={(errors as Record<string, string>).alt} />
        </form>
    );
}

function CopyUrl({ url }: { url: string }) {
    return (
        <div className="grid gap-1.5">
            <Label htmlFor="media-url">Endereço</Label>
            <div className="flex gap-2">
                <Input
                    id="media-url"
                    value={url}
                    readOnly
                    onFocus={(event) => event.target.select()}
                />
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    aria-label="Copiar o endereço"
                    onClick={async () => {
                        try {
                            await navigator.clipboard.writeText(url);
                            toast.success('Endereço copiado.');
                        } catch {
                            toast.error(
                                'Seleciona e copia o endereço manualmente.',
                            );
                        }
                    }}
                >
                    <Copy />
                </Button>
            </div>
        </div>
    );
}

function Usage({
    item,
    detail,
}: {
    item: GalleryItem;
    detail: GalleryDetail | null;
}) {
    if (item.origin === 'produto') {
        return (
            <div className="grid gap-1.5">
                <p className="font-medium">Onde é usada</p>
                {item.product && (
                    <p>
                        Fotografia
                        {detail?.primary ? ' principal' : ''} de{' '}
                        <Link
                            href={item.product.href}
                            className="inline-flex items-center gap-1 underline underline-offset-4"
                        >
                            {item.product.name}
                            <ExternalLink aria-hidden className="size-3.5" />
                        </Link>
                    </p>
                )}
            </div>
        );
    }

    return (
        <div className="grid gap-1.5">
            <p className="font-medium">Onde é usada</p>
            {detail === null ? (
                <p className="flex items-center gap-2 text-muted-foreground">
                    <Spinner /> A procurar…
                </p>
            ) : detail.usages.length === 0 ? (
                <p className="text-muted-foreground">
                    Em lado nenhum. Pode apagar-se.
                </p>
            ) : (
                <ul className="grid gap-1">
                    {detail.usages.map((usage, position) => (
                        <li key={position} className="flex flex-col">
                            <span className="text-xs text-muted-foreground">
                                {USAGE_LABELS[usage.type]}
                            </span>
                            {usage.href ? (
                                <Link
                                    href={usage.href}
                                    className="underline underline-offset-4"
                                >
                                    {usage.label}
                                </Link>
                            ) : (
                                <span>{usage.label}</span>
                            )}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

MediaGallery.layout = {
    breadcrumbs: [{ title: 'Media', href: '/admin/media' }],
};
