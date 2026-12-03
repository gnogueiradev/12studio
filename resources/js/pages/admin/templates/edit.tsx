import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { History, Monitor, Search, Send, Smartphone, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { label as optionLabel } from '@/lib/options';
import { cn } from '@/lib/utils';
import {
    contacts,
    edit,
    index,
    preview,
    reset,
    restore,
    test,
    update,
} from '@/routes/admin/marketing/templates';
import { reset as resetLayout } from '@/routes/admin/marketing/templates/layout';
import { EMAIL_FAMILIES } from '@/types/marketing';
import { MAX_LINE, MAX_TEXT } from '@/types/templates';
import type {
    TemplateContactOption,
    TemplateDefinition,
    TemplateLocale,
    TemplateRevision,
    TemplateVariant,
} from '@/types/templates';

type Props = {
    /** A língua que se está a editar. */
    locale: string;
    /** O português e as línguas que a loja tem ligadas. */
    locales: TemplateLocale[];
    template: TemplateDefinition;
    values: Record<string, string>;
    saved: Record<string, boolean>;
    version: number;
    revisions: TemplateRevision[];
    /** Esta língua tem um layout próprio, feito pelo Claude. */
    hasLayout: boolean;
    variants: TemplateVariant[];
};

type Mode = 'desktop' | 'mobile' | 'text';

/** Os pedidos sem corpo que levam a versão que se leu. */
type Pending =
    | { kind: 'reset' }
    | { kind: 'layout' }
    | { kind: 'restore'; revision: TemplateRevision }
    | null;

/**
 * Editar um template: os campos à esquerda, a pré-visualização à direita.
 * A pré-visualização e o teste usam o que está gravado.
 *
 * O editor remonta a cada versão nova (`key={version}`): depois de gravar,
 * repor ou restaurar, o formulário volta a partir do que ficou gravado, com a
 * versão certa para a próxima gravação. A pré-visualização, o "ver como" e a
 * variante vivem fora dele e ficam como estavam.
 */
export default function TemplateEdit(props: Props) {
    const { template, variants, version, locale, locales } = props;
    const [mode, setMode] = useState<Mode>('desktop');
    const [variant, setVariant] = useState(variants[0]?.value ?? 'default');
    const [contact, setContact] = useState<TemplateContactOption | null>(null);

    return (
        <>
            <Head title={`Template: ${template.label}`} />
            <div className="flex h-full w-full max-w-[1600px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title={template.label}
                    description={`Família: ${optionLabel(EMAIL_FAMILIES, template.family)}. O assunto, a introdução e o fecho mudam-se aqui; o resto do email fica fixo.`}
                >
                    <Button variant="ghost" asChild>
                        <Link href={index()}>Voltar à lista</Link>
                    </Button>
                </PageHeader>

                <LocaleTabs
                    templateKey={template.key}
                    locale={locale}
                    locales={locales}
                />

                <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,1fr)_minmax(0,42rem)]">
                    <TemplateForm
                        key={`${locale}-${version}`}
                        {...props}
                        variant={variant}
                        contact={contact}
                    />

                    <div className="grid min-w-0 gap-4 xl:sticky xl:top-4">
                        <ContactPanel contact={contact} onChange={setContact} />
                        <PreviewPanel
                            templateKey={template.key}
                            locale={locale}
                            version={version}
                            mode={mode}
                            onMode={setMode}
                            variant={variant}
                            variants={variants}
                            onVariant={setVariant}
                            contact={contact}
                        />
                    </div>
                </div>
            </div>
        </>
    );
}

/**
 * A língua do texto: cada uma tem o seu texto, a sua versão e as suas
 * revisões. Mudar de língua abre o editor dessa língua (`?locale=`).
 */
function LocaleTabs({
    templateKey,
    locale,
    locales,
}: {
    templateKey: string;
    locale: string;
    locales: TemplateLocale[];
}) {
    if (locales.length < 2) {
        return null;
    }

    return (
        <nav aria-label="Língua do texto" className="flex flex-wrap gap-2">
            {locales.map((option) => (
                <Button
                    key={option.value}
                    asChild
                    size="sm"
                    variant={option.value === locale ? 'default' : 'outline'}
                    className="rounded-full"
                >
                    <Link
                        href={edit(templateKey, {
                            query: { locale: option.value },
                        })}
                        aria-current={
                            option.value === locale ? 'page' : undefined
                        }
                    >
                        {option.label}
                    </Link>
                </Button>
            ))}
        </nav>
    );
}

function TemplateForm({
    template,
    locale,
    values,
    saved,
    version,
    revisions,
    hasLayout,
    variant,
    contact,
}: Props & { variant: string; contact: TemplateContactOption | null }) {
    const form = useForm<Record<string, string>>(values);
    const fieldRefs = useRef<
        Record<string, HTMLInputElement | HTMLTextAreaElement | null>
    >({});
    const [pending, setPending] = useState<Pending>(null);
    const [busy, setBusy] = useState<'pending' | 'test' | null>(null);
    // O `useForm` so recebe os erros das gravacoes dele: os de "Repor" e
    // "Restaurar" (`router.post`) chegam pelas props da pagina.
    const pageErrors = usePage().props.errors as Record<
        string,
        string | undefined
    >;
    const errors: Record<string, string | undefined> = {
        ...pageErrors,
        ...(form.errors as Record<string, string | undefined>),
    };

    /**
     * So os campos ja gravados e os que mudaram: um campo que nunca foi
     * gravado, e nao se mexeu, continua a ser o texto do catalogo (e recebe
     * as correcoes que la entrarem depois).
     */
    const save = (event: React.FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            ...Object.fromEntries(
                Object.entries(data).filter(
                    ([name, value]) => saved[name] || value !== values[name],
                ),
            ),
            locale,
            version,
        }));
        form.put(update(template.key).url, { preserveScroll: true });
    };

    /** Mete `{{nome}}` onde está o cursor do campo (ou no fim). */
    const insert = (field: string, variable: string) => {
        const element = fieldRefs.current[field];
        const current = form.data[field] ?? '';
        const token = `{{${variable}}}`;
        const start = element?.selectionStart ?? current.length;
        const end = element?.selectionEnd ?? current.length;

        form.setData(
            field,
            current.slice(0, start) + token + current.slice(end),
        );

        requestAnimationFrame(() => {
            element?.focus();
            element?.setSelectionRange(
                start + token.length,
                start + token.length,
            );
        });
    };

    const confirmPending = () => {
        if (pending === null) {
            return;
        }

        const url =
            pending.kind === 'reset'
                ? reset(template.key).url
                : pending.kind === 'layout'
                  ? resetLayout(template.key).url
                  : restore({
                        key: template.key,
                        revision: pending.revision.id,
                    }).url;

        setBusy('pending');
        router.post(
            url,
            { version, locale },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusy(null);
                    setPending(null);
                },
            },
        );
    };

    const sendTest = () => {
        setBusy('test');
        router.post(
            test(template.key).url,
            {
                locale,
                variante: variant,
                ...(contact === null ? {} : { contacto: contact.key }),
            },
            {
                preserveScroll: true,
                onFinish: () => setBusy(null),
                // Sem isto, o 429 do travao (10 por minuto) ou um 404 abriam
                // o modal de erro do Inertia.
                onHttpException: (response) => {
                    toast.error(
                        response.status === 429
                            ? 'Já enviaste muitos testes neste minuto. Espera um pouco e tenta outra vez.'
                            : response.status === 404
                              ? 'Não foi possível enviar o teste: o contacto ou o template já não existe. Recarrega a página.'
                              : 'Não foi possível enviar o teste. Tenta outra vez.',
                    );

                    return false;
                },
                onNetworkError: () => {
                    toast.error(
                        'Não foi possível enviar o teste: sem ligação ao servidor.',
                    );

                    return false;
                },
            },
        );
    };

    const anySaved = Object.values(saved).some(Boolean);

    return (
        <form onSubmit={save} className="grid min-w-0 gap-4">
            {(errors.version || errors.revision) && (
                <div
                    role="alert"
                    className="rounded-xl border border-destructive/40 bg-destructive/10 p-4 text-sm text-destructive"
                >
                    {errors.version ?? errors.revision}
                </div>
            )}

            {hasLayout && (
                <div
                    role="status"
                    className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-border bg-secondary/50 p-4 text-sm"
                >
                    <p className="min-w-0">
                        Este email tem um layout próprio, feito pelo Claude. Os
                        textos abaixo continuam a valer dentro dele.
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={busy !== null || form.processing}
                        onClick={() => setPending({ kind: 'layout' })}
                    >
                        Repor layout original
                    </Button>
                </div>
            )}

            <Panel
                title="Texto"
                description={
                    <>
                        Escreve <code>**assim**</code> para pôr em negrito. As
                        variáveis, como <code>{'{{encomenda}}'}</code>,
                        trocam-se pelos dados de cada email; carrega numa para a
                        meter onde está o cursor.
                    </>
                }
            >
                <div className="grid gap-5">
                    {template.fields.map((field) => {
                        const common = {
                            id: `field-${field.name}`,
                            value: form.data[field.name] ?? '',
                            'aria-invalid': errors[field.name]
                                ? true
                                : undefined,
                        };

                        return (
                            <div key={field.name} className="grid gap-1.5">
                                <div className="flex items-baseline justify-between gap-3">
                                    <Label htmlFor={common.id}>
                                        {field.label}
                                    </Label>
                                    <span className="text-xs text-muted-foreground">
                                        {saved[field.name]
                                            ? 'Alterado'
                                            : 'Original'}
                                    </span>
                                </div>
                                {field.kind === 'line' ? (
                                    <Input
                                        {...common}
                                        ref={(element) => {
                                            fieldRefs.current[field.name] =
                                                element;
                                        }}
                                        maxLength={MAX_LINE}
                                        onChange={(event) =>
                                            form.setData(
                                                field.name,
                                                event.target.value,
                                            )
                                        }
                                    />
                                ) : (
                                    <Textarea
                                        {...common}
                                        ref={(element) => {
                                            fieldRefs.current[field.name] =
                                                element;
                                        }}
                                        rows={4}
                                        maxLength={MAX_TEXT}
                                        onChange={(event) =>
                                            form.setData(
                                                field.name,
                                                event.target.value,
                                            )
                                        }
                                    />
                                )}
                                <div className="flex flex-wrap gap-1.5">
                                    {template.variables.map((variable) => (
                                        <button
                                            key={variable.name}
                                            type="button"
                                            title={`${variable.label} (por exemplo: ${variable.example})`}
                                            aria-label={`Inserir ${variable.label} em ${field.label}`}
                                            onClick={() =>
                                                insert(
                                                    field.name,
                                                    variable.name,
                                                )
                                            }
                                            className="rounded-full border border-border bg-secondary px-2.5 py-0.5 font-mono text-xs text-secondary-foreground hover:bg-secondary/70"
                                        >
                                            {`{{${variable.name}}}`}
                                        </button>
                                    ))}
                                </div>
                                <InputError message={errors[field.name]} />
                            </div>
                        );
                    })}
                </div>
            </Panel>

            <Panel title="Ações">
                <div className="flex flex-wrap gap-2">
                    <Button
                        type="submit"
                        className="rounded-full"
                        disabled={form.processing || !form.isDirty}
                    >
                        {form.processing && <Spinner />}
                        Gravar
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={busy !== null || form.processing}
                        onClick={sendTest}
                    >
                        {busy === 'test' ? <Spinner /> : <Send />}
                        Enviar teste
                    </Button>
                    <Button
                        type="button"
                        variant="ghost"
                        disabled={!anySaved || busy !== null || form.processing}
                        onClick={() => setPending({ kind: 'reset' })}
                    >
                        Repor o original
                    </Button>
                </div>
                <p className="mt-3 text-sm text-muted-foreground">
                    {form.isDirty
                        ? 'Tens alterações por gravar: a pré-visualização e o teste mostram o que está gravado.'
                        : 'O teste vai só para o teu email, com "[Teste]" no assunto e os links a levar à loja.'}
                </p>
            </Panel>

            <Panel
                title="Versões"
                description="Cada gravação, reposição ou restauro fica aqui (as últimas 20)."
            >
                {revisions.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Ainda não foi gravado: é o texto original.
                    </p>
                ) : (
                    <ul className="divide-y divide-border/60">
                        {revisions.map((revision, position) => (
                            <li
                                key={revision.id}
                                className="flex items-center justify-between gap-3 py-2 text-sm"
                            >
                                <span className="min-w-0">
                                    <span className="tabular-nums">
                                        {revision.createdAt ?? '—'}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {' · '}
                                        {revision.author ?? 'sem autor'}
                                        {position === 0 && ' · atual'}
                                    </span>
                                    {revision.layoutChanged && (
                                        <span className="ml-2 rounded-full border border-border bg-secondary px-2 py-0.5 text-xs text-secondary-foreground">
                                            layout
                                        </span>
                                    )}
                                </span>
                                {position > 0 && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        disabled={
                                            busy !== null || form.processing
                                        }
                                        onClick={() =>
                                            setPending({
                                                kind: 'restore',
                                                revision,
                                            })
                                        }
                                    >
                                        <History />
                                        Restaurar
                                    </Button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>

            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setPending(null);
                    }
                }}
                title={
                    pending?.kind === 'restore'
                        ? 'Restaurar esta versão?'
                        : pending?.kind === 'layout'
                          ? 'Repor o layout original?'
                          : 'Repor o original?'
                }
                description={
                    pending?.kind === 'restore'
                        ? `O texto volta ao que estava em ${pending.revision.createdAt ?? '—'}. Fica uma versão nova, e esta continua na lista.`
                        : pending?.kind === 'layout'
                          ? 'O email volta ao aspeto de origem. Os textos ficam como estão.'
                          : 'O assunto, a introdução e o fecho voltam ao texto original da loja. As versões gravadas continuam na lista.'
                }
                confirmLabel={
                    pending?.kind === 'restore' ? 'Restaurar' : 'Repor'
                }
                destructive={
                    pending?.kind === 'reset' || pending?.kind === 'layout'
                }
                processing={busy === 'pending'}
                onConfirm={confirmPending}
            />
        </form>
    );
}

/** "Ver como": procura um contacto e a pré-visualização usa os dados dele. */
function ContactPanel({
    contact,
    onChange,
}: {
    contact: TemplateContactOption | null;
    onChange: (contact: TemplateContactOption | null) => void;
}) {
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<TemplateContactOption[]>([]);
    const [searching, setSearching] = useState(false);

    useEffect(() => {
        const term = query.trim();

        if (term === '') {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            setSearching(true);
            fetch(contacts({ query: { q: term } }).url, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: controller.signal,
            })
                .then((response) => response.json())
                .then((found: TemplateContactOption[]) => setResults(found))
                .catch(() => undefined)
                .finally(() => setSearching(false));
        }, 250);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [query]);

    const shown = query.trim() === '' ? [] : results;

    return (
        <Panel
            title="Ver como"
            description="A pré-visualização e o teste usam os dados de um contacto: a última encomenda paga ou o último código. Os links de sair e de confirmar levam sempre à loja."
        >
            {contact !== null ? (
                <div className="flex items-center justify-between gap-3 rounded-xl border border-border bg-secondary/40 px-4 py-3">
                    <span className="min-w-0 truncate text-sm font-medium">
                        {contact.label}
                    </span>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => onChange(null)}
                    >
                        <X />
                        Dados de exemplo
                    </Button>
                </div>
            ) : (
                <div className="grid gap-2">
                    <Label htmlFor="contact-search">Contacto</Label>
                    <div className="relative">
                        <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            id="contact-search"
                            type="search"
                            role="combobox"
                            aria-expanded={shown.length > 0}
                            aria-controls="contact-results"
                            autoComplete="off"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder="Procurar por email ou nome"
                            className="pl-9"
                        />
                    </div>
                    {shown.length > 0 && (
                        <ul
                            id="contact-results"
                            role="listbox"
                            className="flex flex-col overflow-hidden rounded-xl border border-border"
                        >
                            {shown.map((option) => (
                                <li
                                    key={option.key}
                                    role="option"
                                    aria-selected={false}
                                    className="border-b border-border/60 last:border-b-0"
                                >
                                    <button
                                        type="button"
                                        onClick={() => {
                                            setQuery('');
                                            setResults([]);
                                            onChange(option);
                                        }}
                                        className="w-full truncate px-4 py-2 text-left text-sm hover:bg-secondary"
                                    >
                                        {option.label}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {query.trim() !== '' &&
                        !searching &&
                        shown.length === 0 && (
                            <p className="text-xs text-muted-foreground">
                                Nenhum contacto com esse email ou nome.
                            </p>
                        )}
                    <p className="text-xs text-muted-foreground">
                        Sem contacto, usa dados de exemplo.
                    </p>
                </div>
            )}
        </Panel>
    );
}

const MODES: { value: Mode; label: string; icon?: typeof Monitor }[] = [
    { value: 'desktop', label: 'Computador', icon: Monitor },
    { value: 'mobile', label: 'Telemóvel', icon: Smartphone },
    { value: 'text', label: 'Texto simples' },
];

/** O email como sai, com o que está gravado, num iframe sem scripts. */
function PreviewPanel({
    templateKey,
    locale,
    version,
    mode,
    onMode,
    variant,
    variants,
    onVariant,
    contact,
}: {
    templateKey: string;
    locale: string;
    version: number;
    mode: Mode;
    onMode: (mode: Mode) => void;
    variant: string;
    variants: TemplateVariant[];
    onVariant: (variant: string) => void;
    contact: TemplateContactOption | null;
}) {
    /** O último que chegou, com o formato em que veio. */
    const [result, setResult] = useState<{
        body: string;
        text: boolean;
        subject: string;
        sample: boolean;
    } | null>(null);
    const [failed, setFailed] = useState(false);
    const text = mode === 'text';
    const contactKey = contact?.key ?? null;

    useEffect(() => {
        const controller = new AbortController();
        const query: Record<string, string> = { locale };

        if (text) {
            query.formato = 'texto';
        }

        if (variant !== 'default') {
            query.variante = variant;
        }

        if (contactKey !== null) {
            query.contacto = contactKey;
        }

        fetch(preview(templateKey, { query }).url, {
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: controller.signal,
        })
            .then(async (response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                setResult({
                    body: await response.text(),
                    text,
                    subject: decodeURIComponent(
                        response.headers.get('X-Template-Subject') ?? '',
                    ),
                    sample: response.headers.get('X-Template-Sample') !== '0',
                });
                setFailed(false);
            })
            .catch(() => {
                if (!controller.signal.aborted) {
                    setFailed(true);
                }
            });

        // A versão faz parte das dependências: depois de gravar, volta a pedir.
        return () => controller.abort();
    }, [templateKey, locale, version, text, variant, contactKey]);

    return (
        <Panel
            title="Pré-visualização"
            aside={
                result !== null &&
                (result.sample ? (
                    <span className="text-muted-foreground">
                        {contact === null
                            ? 'Dados de exemplo'
                            : 'Sem dados deste contacto: dados de exemplo'}
                    </span>
                ) : (
                    <span className="text-muted-foreground">
                        Dados do contacto
                    </span>
                ))
            }
        >
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <div
                    role="group"
                    aria-label="Formato"
                    className="inline-flex rounded-lg bg-secondary p-[3px]"
                >
                    {MODES.map((option) => {
                        const Icon = option.icon;

                        return (
                            <button
                                key={option.value}
                                type="button"
                                aria-pressed={mode === option.value}
                                onClick={() => onMode(option.value)}
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-md px-3 py-1 text-sm text-muted-foreground',
                                    mode === option.value &&
                                        'bg-background text-foreground shadow-sm',
                                )}
                            >
                                {Icon && <Icon className="size-4" />}
                                {option.label}
                            </button>
                        );
                    })}
                </div>
                {variants.length > 1 && (
                    <div
                        role="group"
                        aria-label="Variante"
                        className="inline-flex rounded-lg bg-secondary p-[3px]"
                    >
                        {variants.map((option) => (
                            <button
                                key={option.value}
                                type="button"
                                aria-pressed={variant === option.value}
                                onClick={() => onVariant(option.value)}
                                className={cn(
                                    'rounded-md px-3 py-1 text-sm text-muted-foreground',
                                    variant === option.value &&
                                        'bg-background text-foreground shadow-sm',
                                )}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>
                )}
            </div>

            {result !== null && result.subject !== '' && (
                <p className="mb-3 text-sm">
                    <span className="text-muted-foreground">Assunto: </span>
                    <span className="font-medium">{result.subject}</span>
                </p>
            )}

            {failed ? (
                <p className="text-sm text-destructive">
                    Não foi possível mostrar a pré-visualização.
                </p>
            ) : result === null ? (
                <div className="flex justify-center p-12">
                    <Spinner />
                </div>
            ) : result.text ? (
                <pre className="max-h-[70vh] overflow-auto rounded-md border border-border/60 bg-background p-4 font-mono text-xs whitespace-pre-wrap">
                    {result.body}
                </pre>
            ) : (
                <div className="overflow-x-auto rounded-md border border-border/60 bg-secondary/40 p-3">
                    {/*
                     * `allow-same-origin` e nada mais: sem ele o email fica
                     * numa origem opaca, o `img-src 'self'` do CSP já não lhe
                     * reconhece o site, e o logotipo do cabeçalho aparecia
                     * partido — só aqui, não no email. Sem `allow-scripts`,
                     * nada no email corre.
                     */}
                    <iframe
                        title="Pré-visualização do email"
                        srcDoc={result.body}
                        sandbox="allow-same-origin"
                        className="mx-auto block h-[70vh] max-w-full rounded-md border border-border/60 bg-background"
                        style={{ width: mode === 'mobile' ? 375 : 600 }}
                    />
                </div>
            )}
        </Panel>
    );
}
