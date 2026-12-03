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
import {
    CustomSegmentBuilder,
    newCustomSegment,
    segmentFields,
} from '@/components/admin/newsletter/custom-segment-builder';
import { SectionEditor } from '@/components/admin/newsletter/section-editor';
import { SendPanel } from '@/components/admin/newsletter/send-panel';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { label } from '@/lib/options';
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
    AB_DEFAULT_SHARE,
    AB_DEFAULT_WAIT_HOURS,
    AB_SHARES,
    CAMPAIGN_SEGMENTS,
    CAMPAIGN_TYPES,
    CUSTOMERS_NOTICE,
    MAX_SECTIONS,
    MAX_TEMPLATE_NAME,
    MIN_COLUMNS,
    resizeColumns,
    SECTION_TYPES,
} from '@/types/newsletter';
import type {
    AudienceEstimate,
    CampaignLocaleOption,
    CampaignSegment,
    CampaignTypeOption,
    CategoryOption,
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
    initial?: Pick<NewsletterFormData, 'subject' | 'preheader' | 'sections'> & {
        /** O tipo pedido no URL (o calendário); sem ele, a newsletter. */
        type?: string;
    };
    /** Os tipos de campanha, com os segmentos e os blocos de cada um. */
    types: CampaignTypeOption[];
    /** Os tipos de marketing (o "à medida" tem neles mais condições). */
    marketingTypes: string[];
    /** As categorias do segmento "Compraram de uma categoria". */
    categories: CategoryOption[];
    /** As línguas da campanha: todas (em português) e as que a loja tem ligadas. */
    locales: CampaignLocaleOption[];
    knownProducts?: KnownProducts;
    knownMedia?: KnownMedia;
    /** Só na edição: quantos recebem com o que está gravado. */
    audience?: AudienceEstimate | null;
    audienceError?: string | null;
    /** Só depois de "Enviar": os emails por estado. */
    delivery?: DeliveryCounts | null;
    /** A medição de cliques (o teste A/B de dois assuntos precisa dela). */
    clickTracking?: boolean;
};

/** O valor do "Todas, em português": o Select não aceita null nem vazio. */
const ALL_LOCALES = 'all';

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
        case 'columns':
            return { type, columns: resizeColumns([], MIN_COLUMNS) };
    }
}

let counter = 0;
const nextKey = () => `section-${(counter += 1)}`;

/** O segmento que serve a este tipo: o que estava, se o tipo o aceita; senão o primeiro. */
function segmentFor(
    option: CampaignTypeOption | undefined,
    segment: CampaignSegment | null | undefined,
): CampaignSegment {
    const allowed = option?.segments ?? ['all'];

    return segment && allowed.includes(segment.key)
        ? segment
        : { key: allowed[0] };
}

/** Porque é que uma campanha já não se pode alterar. */
function lockedMessage(status: string | undefined): string {
    switch (status) {
        case 'cancelled':
            return 'Esta campanha foi cancelada e já não se pode alterar.';
        case 'sending':
            return 'Esta campanha está a sair e já não se pode alterar.';
        default:
            return 'Esta campanha já saiu e não se pode alterar.';
    }
}

/**
 * Escrever uma campanha: o tipo e o segmento, o assunto, o pré-cabeçalho e uma
 * lista de secções (título, texto, imagem, botão, produtos, cupão, divisor; só
 * as que o tipo aceita). A pré-visualização, o teste, o envio e "Guardar como
 * modelo" gravam primeiro e usam o que está gravado.
 */
export function NewsletterEditor({
    newsletter,
    initial,
    types,
    marketingTypes,
    categories,
    locales,
    knownProducts = {},
    knownMedia = {},
    audience = null,
    audienceError = null,
    delivery = null,
    clickTracking = false,
}: Props) {
    const editable = newsletter?.editable ?? true;
    const start = newsletter ?? initial;
    const startType = newsletter?.type ?? initial?.type ?? 'newsletter';
    const form = useForm<NewsletterFormData>({
        subject: start?.subject ?? '',
        preheader: start?.preheader ?? '',
        sections: start?.sections ?? [],
        type: startType,
        segment: segmentFor(
            types.find((type) => type.value === startType),
            newsletter?.segment,
        ),
        locale: newsletter?.locale ?? null,
        subject_b: newsletter?.subjectB ?? '',
        ab_share: newsletter?.abShare ?? null,
        ab_wait_hours: newsletter?.abWaitHours ?? null,
    });
    const typeOption = types.find((type) => type.value === form.data.type);
    const blocks = SECTION_TYPES.filter(
        (type) => typeOption?.blocks.includes(type.value) ?? true,
    );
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

    // O marketing tem mais duas condições no "à medida" (subscrição e tema).
    const marketing = marketingTypes.includes(form.data.type);

    const changeType = (type: string) =>
        form.setData((data) => {
            const option = types.find((candidate) => candidate.value === type);
            const segment = segmentFor(option, data.segment);

            // Num tipo de clientes as condições só de marketing caem; sem
            // nenhuma que sirva, volta ao primeiro segmento do tipo.
            if (segment.key === 'custom') {
                const fields = segmentFields(marketingTypes.includes(type)).map(
                    (field) => field.value,
                );
                const rules = (segment.rules ?? []).filter((rule) =>
                    fields.includes(rule.field),
                );

                return {
                    ...data,
                    type,
                    segment:
                        rules.length > 0
                            ? { ...segment, rules }
                            : { key: option?.segments[0] ?? 'all' },
                };
            }

            return { ...data, type, segment };
        });

    const changeSegment = (key: string) =>
        form.setData(
            'segment',
            key === 'category'
                ? { key, category_id: form.data.segment.category_id ?? null }
                : key === 'custom'
                  ? newCustomSegment(marketing)
                  : { key },
        );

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

    /**
     * Uma língua gravada que a loja já não tem, e que não se mexeu, não vai
     * no pedido: o servidor mantém a gravada em vez de a recusar.
     */
    const keepOffLocale = (saved: NewsletterDetail) =>
        form.transform((data) => {
            const off = locales.some(
                (option) => option.value === data.locale && option.disabled,
            );

            if (!off || data.locale !== saved.locale) {
                return data;
            }

            const rest: Partial<NewsletterFormData> = { ...data };
            delete rest.locale;

            return rest as NewsletterFormData;
        });

    const save = (event: React.FormEvent) => {
        event.preventDefault();

        if (newsletter === null) {
            form.post(store().url);
        } else {
            keepOffLocale(newsletter);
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
        keepOffLocale(newsletter);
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
            window.confirm('Apagar esta campanha? Não se pode desfazer.')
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
                {editable ? (
                    <Panel
                        title="Campanha"
                        description="O tipo decide a quem pode ir, com que regras e que blocos leva."
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-1.5">
                                <Label htmlFor="campaign-type">Tipo</Label>
                                <Select
                                    value={form.data.type}
                                    onValueChange={changeType}
                                >
                                    <SelectTrigger id="campaign-type">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {types.map((type) => (
                                            <SelectItem
                                                key={type.value}
                                                value={type.value}
                                            >
                                                {type.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.type} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="campaign-segment">
                                    Segmento
                                </Label>
                                <Select
                                    value={form.data.segment.key}
                                    onValueChange={changeSegment}
                                >
                                    <SelectTrigger id="campaign-segment">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {(typeOption?.segments ?? []).map(
                                            (segment) => (
                                                <SelectItem
                                                    key={segment}
                                                    value={segment}
                                                >
                                                    {label(
                                                        CAMPAIGN_SEGMENTS,
                                                        segment,
                                                    )}
                                                </SelectItem>
                                            ),
                                        )}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors['segment.key']} />
                            </div>
                            <div className="grid gap-1.5">
                                <Label htmlFor="campaign-locale">Língua</Label>
                                <Select
                                    value={form.data.locale ?? ALL_LOCALES}
                                    onValueChange={(value) =>
                                        form.setData(
                                            'locale',
                                            value === ALL_LOCALES
                                                ? null
                                                : value,
                                        )
                                    }
                                >
                                    <SelectTrigger id="campaign-locale">
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {locales.map((option) => (
                                            <SelectItem
                                                key={
                                                    option.value ?? ALL_LOCALES
                                                }
                                                value={
                                                    option.value ?? ALL_LOCALES
                                                }
                                                disabled={option.disabled}
                                            >
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <p className="text-xs text-muted-foreground">
                                    Com uma língua, só vai a quem a tem e sai
                                    toda nela.
                                </p>
                                <InputError message={errors.locale} />
                            </div>
                            {form.data.segment.key === 'custom' && (
                                <CustomSegmentBuilder
                                    segment={form.data.segment}
                                    onChange={(segment) =>
                                        form.setData('segment', segment)
                                    }
                                    marketing={marketing}
                                    categories={categories}
                                    knownProducts={products}
                                    onKnownProduct={(product: ProductOption) =>
                                        setProducts((current) => ({
                                            ...current,
                                            [product.id]: product,
                                        }))
                                    }
                                    errors={errors}
                                />
                            )}
                            {form.data.segment.key === 'category' && (
                                <div className="grid gap-1.5 sm:col-span-2">
                                    <Label htmlFor="campaign-category">
                                        Categoria
                                    </Label>
                                    <Select
                                        value={
                                            form.data.segment.category_id
                                                ? String(
                                                      form.data.segment
                                                          .category_id,
                                                  )
                                                : undefined
                                        }
                                        onValueChange={(value) =>
                                            form.setData('segment', {
                                                key: 'category',
                                                category_id: Number(value),
                                            })
                                        }
                                    >
                                        <SelectTrigger id="campaign-category">
                                            <SelectValue placeholder="Escolhe a categoria" />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {categories.map((category) => (
                                                <SelectItem
                                                    key={category.id}
                                                    value={String(category.id)}
                                                >
                                                    {category.name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <InputError
                                        message={errors['segment.category_id']}
                                    />
                                </div>
                            )}
                        </div>
                        {form.data.type === 'customers' && (
                            <p className="mt-3 rounded-md border border-border/60 bg-muted/40 p-3 text-sm text-muted-foreground">
                                {CUSTOMERS_NOTICE}
                            </p>
                        )}
                    </Panel>
                ) : (
                    newsletter !== null && (
                        <Panel title="Campanha">
                            <p className="text-sm text-muted-foreground">
                                {label(CAMPAIGN_TYPES, newsletter.type)}
                                {' · '}
                                {label(
                                    CAMPAIGN_SEGMENTS,
                                    newsletter.segment?.key ?? 'all',
                                )}
                                {' · '}
                                {locales.find(
                                    (option) =>
                                        option.value === newsletter.locale,
                                )?.label ??
                                    newsletter.locale ??
                                    'Todas, em português'}
                            </p>
                        </Panel>
                    )
                )}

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
                        {(editable || form.data.subject_b !== '') && (
                            <div className="grid gap-1.5">
                                <Label htmlFor="subject-b">
                                    Assunto B (teste A/B, opcional)
                                </Label>
                                <Input
                                    id="subject-b"
                                    value={form.data.subject_b}
                                    maxLength={150}
                                    disabled={
                                        !clickTracking &&
                                        form.data.subject_b === ''
                                    }
                                    onChange={(event) =>
                                        form.setData(
                                            'subject_b',
                                            event.target.value,
                                        )
                                    }
                                />
                                {!clickTracking && (
                                    <p className="text-xs text-muted-foreground">
                                        Liga a medição de cliques para testar
                                        dois assuntos.
                                    </p>
                                )}
                                <InputError message={errors.subject_b} />
                                {form.data.subject_b !== '' && (
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="ab-share">
                                                Quem recebe o teste
                                            </Label>
                                            <Select
                                                value={String(
                                                    form.data.ab_share ??
                                                        AB_DEFAULT_SHARE,
                                                )}
                                                onValueChange={(value) =>
                                                    form.setData(
                                                        'ab_share',
                                                        Number(value),
                                                    )
                                                }
                                            >
                                                <SelectTrigger id="ab-share">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {AB_SHARES.map((share) => (
                                                        <SelectItem
                                                            key={share}
                                                            value={String(
                                                                share,
                                                            )}
                                                        >
                                                            {share} % da
                                                            audiência
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <InputError
                                                message={errors.ab_share}
                                            />
                                        </div>
                                        <div className="grid gap-1.5">
                                            <Label htmlFor="ab-wait-hours">
                                                Horas de espera pelos cliques
                                            </Label>
                                            <Input
                                                id="ab-wait-hours"
                                                type="number"
                                                min={1}
                                                max={24}
                                                value={
                                                    form.data.ab_wait_hours ??
                                                    AB_DEFAULT_WAIT_HOURS
                                                }
                                                onChange={(event) =>
                                                    form.setData(
                                                        'ab_wait_hours',
                                                        event.target.value ===
                                                            ''
                                                            ? null
                                                            : Number(
                                                                  event.target
                                                                      .value,
                                                              ),
                                                    )
                                                }
                                            />
                                            <InputError
                                                message={errors.ab_wait_hours}
                                            />
                                        </div>
                                        <p className="text-xs text-muted-foreground sm:col-span-2">
                                            Metade do grupo do teste recebe o
                                            assunto A e metade o B. Passadas as
                                            horas, o resto da audiência recebe o
                                            que teve mais pessoas a clicar (em
                                            proporção). Precisa de pelo menos
                                            100 pessoas.
                                        </p>
                                    </div>
                                )}
                            </div>
                        )}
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
                            <InputError
                                message={errors[`sections.${position}.type`]}
                                className="mb-2"
                            />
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
                            {blocks.map((type) => (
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
                                {lockedMessage(newsletter?.status)}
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
                            </>
                        )}
                        {/* Só as que nunca arrancaram; uma agendada cancela-se primeiro, e uma parada a meio fica com o histórico. */}
                        {(newsletter?.status === 'draft' ||
                            (newsletter?.status === 'cancelled' &&
                                newsletter.startedAt === null)) && (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={destroyDraft}
                            >
                                {newsletter.status === 'draft'
                                    ? 'Apagar rascunho'
                                    : 'Apagar campanha'}
                            </Button>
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
                        type={form.data.type}
                        segment={form.data.segment}
                        locale={form.data.locale}
                        audience={audience}
                        audienceError={audienceError}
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
