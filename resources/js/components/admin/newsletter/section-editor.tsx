import { ImagePlus } from 'lucide-react';
import { useState } from 'react';
import { MediaPickerDialog } from '@/components/admin/montra/media-picker';
import { ProductPicker } from '@/components/admin/montra/product-picker';
import { RichTextEditor } from '@/components/admin/rich-text-editor';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { MAX_COUPON_TEXT, MAX_PRODUCTS } from '@/types/newsletter';
import type {
    KnownMedia,
    KnownProducts,
    NewsletterSection,
} from '@/types/newsletter';
import type { MediaItem, ProductOption } from '@/types/page-builder';

type Props = {
    id: string;
    section: NewsletterSection;
    /** Erros do servidor, com o caminho do campo ("sections.3.url"). */
    errors: Record<string, string | undefined>;
    path: string;
    knownProducts: KnownProducts;
    knownMedia: KnownMedia;
    onKnownProduct: (product: ProductOption) => void;
    onKnownMedia: (media: MediaItem) => void;
    onChange: (section: NewsletterSection) => void;
};

/** O formulário de uma secção, conforme o tipo. */
export function SectionEditor({
    id,
    section,
    errors,
    path,
    knownProducts,
    knownMedia,
    onKnownProduct,
    onKnownMedia,
    onChange,
}: Props) {
    const [pickerOpen, setPickerOpen] = useState(false);

    switch (section.type) {
        case 'heading':
            return (
                <div className="grid gap-1.5">
                    <Label htmlFor={`${id}-text`}>Título</Label>
                    <Input
                        id={`${id}-text`}
                        value={section.text}
                        maxLength={150}
                        onChange={(event) =>
                            onChange({ ...section, text: event.target.value })
                        }
                    />
                    <InputError message={errors[`${path}.text`]} />
                </div>
            );

        case 'text':
            return (
                <div className="grid gap-1.5">
                    <Label htmlFor={`${id}-html`}>Texto</Label>
                    <RichTextEditor
                        id={`${id}-html`}
                        value={section.html}
                        onChange={(html) => onChange({ ...section, html })}
                    />
                    <InputError message={errors[`${path}.html`]} />
                </div>
            );

        case 'image': {
            const media =
                section.media_id === null
                    ? undefined
                    : knownMedia[section.media_id];

            return (
                <div className="grid gap-3">
                    <div className="flex flex-wrap items-center gap-3">
                        {media ? (
                            <img
                                src={media.image.src}
                                alt=""
                                className="h-20 w-32 rounded-md border border-border/60 object-cover"
                            />
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                {section.media_id === null
                                    ? 'Ainda sem imagem.'
                                    : `Imagem #${section.media_id}`}
                            </p>
                        )}
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() => setPickerOpen(true)}
                        >
                            <ImagePlus />
                            {section.media_id === null
                                ? 'Escolher imagem'
                                : 'Trocar imagem'}
                        </Button>
                    </div>
                    <InputError message={errors[`${path}.media_id`]} />
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${id}-alt`}>Texto alternativo</Label>
                        <Input
                            id={`${id}-alt`}
                            value={section.alt}
                            maxLength={150}
                            placeholder="O que se vê na imagem"
                            onChange={(event) =>
                                onChange({
                                    ...section,
                                    alt: event.target.value,
                                })
                            }
                        />
                        <InputError message={errors[`${path}.alt`]} />
                    </div>
                    <MediaPickerDialog
                        open={pickerOpen}
                        onOpenChange={setPickerOpen}
                        onPick={(picked) => {
                            onKnownMedia(picked);
                            onChange({
                                ...section,
                                media_id: picked.id,
                                alt: section.alt || picked.alt || '',
                            });
                            setPickerOpen(false);
                        }}
                    />
                </div>
            );
        }

        case 'button':
            return (
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${id}-label`}>Texto do botão</Label>
                        <Input
                            id={`${id}-label`}
                            value={section.label}
                            maxLength={60}
                            onChange={(event) =>
                                onChange({
                                    ...section,
                                    label: event.target.value,
                                })
                            }
                        />
                        <InputError message={errors[`${path}.label`]} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${id}-url`}>Endereço</Label>
                        <Input
                            id={`${id}-url`}
                            value={section.url}
                            placeholder="/produtos ou https://…"
                            onChange={(event) =>
                                onChange({
                                    ...section,
                                    url: event.target.value,
                                })
                            }
                        />
                        <InputError message={errors[`${path}.url`]} />
                    </div>
                </div>
            );

        case 'products':
            return (
                <div className="grid gap-1.5">
                    <Label htmlFor={`${id}-products`}>Produtos</Label>
                    <ProductPicker
                        id={`${id}-products`}
                        value={section.product_ids}
                        max={MAX_PRODUCTS}
                        known={knownProducts}
                        onKnown={onKnownProduct}
                        onChange={(product_ids) =>
                            onChange({ ...section, product_ids })
                        }
                    />
                    <InputError message={errors[`${path}.product_ids`]} />
                </div>
            );

        case 'coupon':
            return (
                <div className="grid gap-3">
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${id}-code`}>Código</Label>
                        <Input
                            id={`${id}-code`}
                            value={section.code}
                            maxLength={40}
                            autoCapitalize="characters"
                            className="font-mono uppercase"
                            onChange={(event) =>
                                onChange({
                                    ...section,
                                    code: event.target.value.toUpperCase(),
                                })
                            }
                        />
                        <p className="text-xs text-muted-foreground">
                            Só um código público, ativo e dentro da validade. Se
                            deixar de servir antes de a newsletter sair, o cupão
                            não aparece.
                        </p>
                        <InputError message={errors[`${path}.code`]} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor={`${id}-text`}>
                            Texto por cima do código (opcional)
                        </Label>
                        <Textarea
                            id={`${id}-text`}
                            value={section.text}
                            maxLength={MAX_COUPON_TEXT}
                            rows={2}
                            onChange={(event) =>
                                onChange({
                                    ...section,
                                    text: event.target.value,
                                })
                            }
                        />
                        <InputError message={errors[`${path}.text`]} />
                    </div>
                </div>
            );

        case 'divider':
            return (
                <p className="text-sm text-muted-foreground">
                    Uma linha a separar o que vem antes do que vem depois.
                </p>
            );
    }
}
