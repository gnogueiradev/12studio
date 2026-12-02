import { Link, router, useForm } from '@inertiajs/react';
import {
    ArrowDown,
    ArrowUp,
    BookmarkPlus,
    Eye,
    Send,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { SectionEditor } from '@/components/admin/newsletter/section-editor';
import { SendPanel } from '@/components/admin/newsletter/send-panel';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import {
    destroy,
    index,
    preview,
    saveTemplate,
    store,
    test,
    update,
} from '@/routes/admin/newsletter';
import {
    MAX_SECTIONS,
    MAX_TEMPLATE_NAME,
    SECTION_TYPES,
} from '@/types/newsletter';
import type {
    DeliveryCounts,
    KnownMedia,
    KnownProducts,
    NewsletterDetail,
    NewsletterFormData,
    NewsletterSection,
    SectionType,
} from '@/types/newsletter';
import type { MediaItem, ProductOption } from '@/types/page-builder';

type Props = {
    newsletter: NewsletterDetail | null;
    /** Só numa nova: o que um modelo já preencheu. */
    initial?: NewsletterFormData;
    knownProducts?: KnownProducts;
    knownMedia?: KnownMedia;
    /** Só na edição: quantos recebem se sair agora. */
    confirmedCount?: number;
    /** Só depois de "Enviar": os emails por estado. */
    delivery?: DeliveryCounts | null;
};

const UNSUBSCRIBE_MARKER = '__UNSUBSCRIBE_URL__';
const PREFERENCES_MARKER = '__PREFERENCES_URL__';

function blank(type: SectionType): NewsletterSection {
    switch (type) {
        case 'heading':
            return { type, text: '' };
        case 'text':
            return { type, html: '' };
        case 'image':
            return { type, media_id: null, alt: '' };
        case 'button':
            return { type, label: '', url: '' };
        case 'products':
            return { type, product_ids: [] };
        case 'coupon':
            return { type, code: '', text: '' };
        case 'divider':
            return { type };
    }
}

let counter = 0;
const nextKey = () => `section-${(counter += 1)}`;

/**
 * Escrever a newsletter: assunto, pré-cabeçalho e uma lista de secções (título,
 * texto, imagem, botão, produtos, cupão, divisor). A pré-visualização, o teste
 * e "Guardar como modelo" gravam primeiro e usam o que está gravado.
 */
export function NewsletterEditor({
    newsletter,
    initial,
    knownProducts = {},
    knownMedia = {},
    confirmedCount = 0,
    delivery = null,
}: Props) {
    const editable = newsletter?.editable ?? true;
    const start = newsletter ?? initial;
    const form = useForm<NewsletterFormData>({
        subject: start?.subject ?? '',
        preheader: start?.preheader ?? '',
        sections: start?.sections ?? [],
    });
    const [keys, setKeys] = useState<string[]>(() =>
        (start?.sections ?? []).map(nextKey),
    );
    const [products, setProducts] = useState<KnownProducts>(knownProducts);
    const [media, setMedia] = useState<KnownMedia>(knownMedia);
    const [srcDoc, setSrcDoc] = useState<string | null>(null);
    const [busy, setBusy] = useState<
        'preview' | 'test' | 'send' | 'template' | null
    >(null);
    const [templateName, setTemplateName] = useState('');
    const [templateError, setTemplateError] = useState<string | undefined>();
    const [savingTemplate, setSavingTemplate] = useState(false);

    const errors = form.errors as Record<string, string | undefined>;

    const setSections = (sections: NewsletterSection[]) =>
        form.setData('sections', sections);

    const add = (type: SectionType) => {
        setKeys((current) => [...current, nextKey()]);
        setSections([...form.data.sections, blank(type)]);
    };

    const change = (position: number, section: NewsletterSection) =>
        setSections(
            form.data.sections.map((current, at) =>
                at === position ? section : current,
            ),
        );

    const remove = (position: number) => {
        setKeys((current) => current.filter((_, at) => at !== position));
        setSections(form.data.sections.filter((_, at) => at !== position));
    };

    const move = (position: number, by: -1 | 1) => {
        const target = position + by;

        if (target < 0 || target >= form.data.sections.length) {
            return;
        }

        const swap = <T,>(list: T[]): T[] => {
            const copy = [...list];
            [copy[position], copy[target]] = [copy[target], copy[position]];

            return copy;
        };

        setKeys(swap);
        setSections(swap(form.data.sections));
    };

    const save = (event: React.FormEvent) => {
        event.preventDefault();

        if (newsletter === null) {
            form.post(store().url);
        } else {
            form.put(update(newsletter.id).url, { preserveScroll: true });
        }
    };

    /**
     * Grava e depois corre `after` — o que se vê e se testa é o que está
     * gravado. `unsaved` corre se a gravação não chegou a acontecer.
     */
    const saveThen = (
        kind: 'preview' | 'test' | 'send' | 'template',
        after: () => void,
        unsaved?: () => void,
    ) => {
        if (newsletter === null) {
            return;
        }

        let saved = false;

        setBusy(kind);
        form.put(update(newsletter.id).url, {
            preserveScroll: true,
            onSuccess: () => {
                saved = true;
                after();
            },
            onFinish: () => {
                setBusy(null);

                if (!saved) {
                    unsaved?.();
                }
            },
        });
    };

    const showPreview = () =>
        saveThen('preview', () => {
            fetch(preview(newsletter!.id).url, {
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            })
                .then((response) => response.text())
                .then((html) =>
                    // Os links de saída e de preferências só existem para cada destinatário.
                    setSrcDoc(
                        html
                            .split(UNSUBSCRIBE_MARKER)
                            .join('#')
                            .split(PREFERENCES_MARKER)
                            .join('#'),
                    ),
                )
                .catch(() => setSrcDoc(null));
        });

    const sendTest = () =>
        saveThen('test', () => {
            router.post(test(newsletter!.id).url, {}, { preserveScroll: true });
        });

    /**
     * Uma que já saiu não se grava: vai como está. Do clique ao fim do envio
     * fica ocupado (também com o Enter), para não sair um modelo a dobrar.
     */
    const saveAsTemplate = () => {
        if (newsletter === null || savingTemplate) {
            return;
        }

        setSavingTemplate(true);

        const post = () =>
            router.post(
                saveTemplate(newsletter.id).url,
                { name: templateName },
                {
                    preserveScroll: true,
                    onSuccess: () => {
                        setTemplateName('');
                        setTemplateError(undefined);
                    },
                    onError: (failed) =>
                        setTemplateError(
                            failed.name ?? Object.values(failed)[0],
                        ),
                    onFinish: () => setSavingTemplate(false),
                },
            );

        if (editable) {
            saveThen('template', post, () => setSavingTemplate(false));
        } else {
            post();
        }
    };

    const destroyDraft = () => {
        if (
            newsletter !== null &&
            window.confirm('Apagar este rascunho? Não se pode desfazer.')
        ) {
            router.delete(destroy(newsletter.id).url);
        }
    };

    return (
        <form
            onSubmit={save}
            className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,26rem)]"
        >
            <fieldset disabled={!editable} className="grid min-w-0 gap-4">
                <Panel title="Assunto">
                    <div className="grid gap-4">
                        <div className="grid gap-1.5">
                            <Label htmlFor="subject">Assunto</Label>
                            <Input
                                id="subject"
                                value={form.data.subject}
                                maxLength={150}
                                onChange={(event) =>
                                    form.setData('subject', event.target.value)
                                }
                            />
                            <InputError message={errors.subject} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="preheader">
                                Pré-cabeçalho (a frase a seguir ao assunto na
                                caixa de entrada)
                            </Label>
                            <Input
                                id="preheader"
                                value={form.data.preheader}
                                maxLength={150}
                                onChange={(event) =>
                                    form.setData(
                                        'preheader',
                                        event.target.value,
                                    )
                                }
                            />
                            <InputError message={errors.preheader} />
                        </div>
                    </div>
                </Panel>

                <InputError message={errors.sections} />

                {form.data.sections.map((section, position) => {
                    const id = keys[position];
                    const label =
                        SECTION_TYPES.find(
                            (type) => type.value === section.type,
                        )?.label ?? section.type;

                    return (
                        <Panel
                            key={id}
                            title={`${position + 1}. ${label}`}
                            aside={
                                editable && (
                                    <div className="flex items-center gap-1">
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="size-7"
                                            aria-label="Subir secção"
                                            disabled={position === 0}
                                            onClick={() => move(position, -1)}
                                        >
                                            <ArrowUp />
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="size-7"
                                            aria-label="Descer secção"
                                            disabled={
                                                position ===
                                                form.data.sections.length - 1
                                            }
                                            onClick={() => move(position, 1)}
                                        >
                                            <ArrowDown />
                                        </Button>
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="icon"
                                            className="size-7"
                                            aria-label="Tirar secção"
                                            onClick={() => remove(position)}
                                        >
                                            <Trash2 />
                                        </Button>
                                    </div>
                                )
                            }
                        >
                            <SectionEditor
                                id={id}
                                path={`sections.${position}`}
                                section={section}
                                errors={errors}
                                knownProducts={products}
                                knownMedia={media}
                                onKnownProduct={(product: ProductOption) =>
                                    setProducts((current) => ({
                                        ...current,
                                        [product.id]: product,
                                    }))
                                }
                                onKnownMedia={(picked: MediaItem) =>
                                    setMedia((current) => ({
                                        ...current,
                                        [picked.id]: picked,
                                    }))
                                }
                                onChange={(next) => change(position, next)}
                            />
                        </Panel>
                    );
                })}

                {editable && (
                    <Panel
                        title="Juntar secção"
                        description={`${form.data.sections.length} de ${MAX_SECTIONS}.`}
                    >
                        <div className="flex flex-wrap gap-2">
                            {SECTION_TYPES.map((type) => (
                                <Button
                                    key={type.value}
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    disabled={
                                        form.data.sections.length >=
                                        MAX_SECTIONS
                                    }
                                    onClick={() => add(type.value)}
                                >
                                    {type.label}
                                </Button>
                            ))}
                        </div>
                    </Panel>
                )}
            </fieldset>

            <aside className="grid min-w-0 gap-4 lg:sticky lg:top-4">
                <Panel title="Ações">
                    <div className="flex flex-wrap gap-2">
                        {editable ? (
                            <Button
                                type="submit"
                                className="rounded-full"
                                disabled={form.processing}
                            >
                                {form.processing && busy === null && (
                                    <Spinner />
                                )}
                                Guardar rascunho
                            </Button>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                Esta newsletter já saiu e não se pode alterar.
                            </p>
                        )}
                        {newsletter !== null && editable && (
                            <>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={form.processing}
                                    onClick={showPreview}
                                >
                                    {busy === 'preview' ? <Spinner /> : <Eye />}
                                    Pré-visualizar
                                </Button>
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={form.processing}
                                    onClick={sendTest}
                                >
                                    {busy === 'test' ? <Spinner /> : <Send />}
                                    Enviar teste para mim
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={destroyDraft}
                                >
                                    Apagar rascunho
                                </Button>
                            </>
                        )}
                        <Button type="button" variant="ghost" asChild>
                            <Link href={index()}>Voltar à lista</Link>
                        </Button>
                    </div>
                    {newsletter === null && (
                        <p className="mt-3 text-sm text-muted-foreground">
                            Guarda o rascunho para pré-visualizar e enviar um
                            teste.
                        </p>
                    )}
                </Panel>

                {newsletter !== null && (
                    <Panel
                        title="Guardar como modelo"
                        description="Para começar outras newsletters a partir desta."
                    >
                        <div className="grid gap-2">
                            <Label htmlFor="template-name">
                                Nome do modelo
                            </Label>
                            <div className="flex flex-wrap gap-2">
                                <Input
                                    id="template-name"
                                    value={templateName}
                                    maxLength={MAX_TEMPLATE_NAME}
                                    className="min-w-0 flex-1"
                                    onChange={(event) =>
                                        setTemplateName(event.target.value)
                                    }
                                    onKeyDown={(event) => {
                                        // Sem isto, o Enter gravava o rascunho.
                                        if (event.key === 'Enter') {
                                            event.preventDefault();
                                            saveAsTemplate();
                                        }
                                    }}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={
                                        form.processing ||
                                        savingTemplate ||
                                        templateName.trim() === ''
                                    }
                                    onClick={saveAsTemplate}
                                >
                                    {savingTemplate ? (
                                        <Spinner />
                                    ) : (
                                        <BookmarkPlus />
                                    )}
                                    Guardar como modelo
                                </Button>
                            </div>
                            <InputError message={templateError} />
                        </div>
                    </Panel>
                )}

                {newsletter !== null && (
                    <SendPanel
                        key={newsletter.status}
                        newsletter={newsletter}
                        confirmedCount={confirmedCount}
                        delivery={delivery}
                        saveThen={(after) => saveThen('send', after)}
                        disabled={form.processing}
                    />
                )}

                {srcDoc !== null && (
                    <Panel title="Pré-visualização">
                        <iframe
                            title="Pré-visualização da newsletter"
                            srcDoc={srcDoc}
                            sandbox=""
                            className="h-[70vh] w-full rounded-md border border-border/60 bg-background"
                        />
                    </Panel>
                )}
            </aside>
        </form>
    );
}
