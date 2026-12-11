import { Head, Link, useForm } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, CheckCircle2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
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
import { Textarea } from '@/components/ui/textarea';
import { ToggleGroup, ToggleGroupItem } from '@/components/ui/toggle-group';
import { AA_LARGE, AA_TEXT, contrastRatio } from '@/lib/contrast';
import { HttpError, requestJson } from '@/lib/http';
import { cn } from '@/lib/utils';
import { index } from '@/routes/admin/marketing/templates';
import { preview, update } from '@/routes/admin/marketing/templates/appearance';
import type {
    EmailAppearanceColor,
    EmailAppearanceOption,
    EmailAppearanceOptions,
    EmailAppearanceValues,
} from '@/types/templates';

type Props = {
    appearance: EmailAppearanceValues;
    defaults: EmailAppearanceValues;
    options: EmailAppearanceOptions;
    version: number;
    custom: boolean;
    changedAt: string | null;
    changedBy: string | null;
    /** Os emails da pré-visualização: o de exemplo e os templates. */
    emails: EmailAppearanceOption[];
};

type Form = EmailAppearanceValues & { version: number };

type Device = 'desktop' | 'mobile';

const SAMPLE = 'amostra';

const isHex = (value: string) => /^#[0-9a-f]{6}$/i.test(value);

/**
 * Templates → Aspeto dos emails. As cores, a letra, os cantos, o topo e a
 * linha extra do rodapé de todos os emails que a loja manda, com um email ao
 * lado a mudar antes de gravar. O texto de cada email é do editor de cada
 * template. Uma combinação com contraste abaixo de 3:1 não se grava.
 */
export default function EmailAppearancePage({
    appearance,
    defaults,
    options,
    version,
    custom,
    changedAt,
    changedBy,
    emails,
}: Props) {
    const { data, setData, put, processing, errors } = useForm<Form>({
        ...appearance,
        version,
    });
    const fieldErrors = errors as Record<string, string | undefined>;

    // Depois de gravar, a versão nova vem nas props: a próxima gravação leva-a.
    useEffect(() => {
        setData('version', version);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [version]);

    const checks = () => {
        const pairs: [EmailAppearanceColor, EmailAppearanceColor, string][] = [
            ['text', 'card', 'Texto sobre o cartão'],
            ['heading', 'card', 'Títulos sobre o cartão'],
            ['link', 'card', 'Links sobre o cartão'],
            ['button_text', 'button', 'Texto dos botões sobre o botão'],
        ];

        return pairs
            .filter(([a, b]) => isHex(data[a]) && isHex(data[b]))
            .map(([a, b, label]) => ({
                label,
                ratio: contrastRatio(data[a], data[b]),
            }));
    };

    return (
        <>
            <Head title="Aspeto dos emails" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Aspeto dos emails"
                    description="As cores, a letra e os cantos de todos os emails que a loja manda. O texto de cada email muda-se no template."
                >
                    <Button variant="outline" asChild>
                        <Link href={index()}>
                            <ArrowLeft />
                            Templates
                        </Link>
                    </Button>
                </PageHeader>

                <p className="text-sm text-muted-foreground">
                    {custom
                        ? `Alterado${changedAt ? ` em ${changedAt}` : ''}${changedBy ? ` por ${changedBy}` : ''}.`
                        : 'Com o aspeto de origem.'}
                </p>

                <div className="grid gap-4 xl:grid-cols-[minmax(0,460px)_1fr]">
                    <form
                        className="flex flex-col gap-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            put(update().url, { preserveScroll: true });
                        }}
                    >
                        <Panel
                            title="Cores"
                            description="Códigos #rrggbb. Valem para os emails das encomendas, das automações e das newsletters."
                        >
                            <div className="grid gap-3">
                                {options.colors.map((color) => (
                                    <div
                                        key={color.value}
                                        className="grid grid-cols-[auto_1fr_7rem] items-center gap-3"
                                    >
                                        <input
                                            type="color"
                                            value={
                                                isHex(data[color.value])
                                                    ? data[color.value]
                                                    : '#000000'
                                            }
                                            onChange={(event) =>
                                                setData(
                                                    color.value,
                                                    event.target.value,
                                                )
                                            }
                                            aria-label={color.label}
                                            className="size-9 cursor-pointer rounded-md border border-border bg-transparent p-0.5"
                                        />
                                        <div>
                                            <p className="text-sm font-medium">
                                                {color.label}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {color.help}
                                            </p>
                                            <InputError
                                                message={
                                                    fieldErrors[color.value]
                                                }
                                            />
                                        </div>
                                        <Input
                                            value={data[color.value]}
                                            maxLength={7}
                                            aria-label={`Código da cor ${color.label}`}
                                            className="font-mono text-sm"
                                            onChange={(event) =>
                                                setData(
                                                    color.value,
                                                    event.target.value,
                                                )
                                            }
                                        />
                                    </div>
                                ))}
                            </div>
                            <ul className="mt-4 grid gap-1.5">
                                {checks().map((check) => {
                                    const blocked = check.ratio < AA_LARGE;
                                    const ok = check.ratio >= AA_TEXT;

                                    return (
                                        <li
                                            key={check.label}
                                            className={cn(
                                                'flex items-center gap-2 text-sm',
                                                ok
                                                    ? 'text-success'
                                                    : blocked
                                                      ? 'text-destructive'
                                                      : 'text-warning',
                                            )}
                                        >
                                            {ok ? (
                                                <CheckCircle2
                                                    aria-hidden
                                                    className="size-4"
                                                />
                                            ) : (
                                                <AlertTriangle
                                                    aria-hidden
                                                    className="size-4"
                                                />
                                            )}
                                            {check.label}:{' '}
                                            {check.ratio.toFixed(1)}:1
                                            {!ok &&
                                                (blocked
                                                    ? ' — ilegível, não se pode gravar'
                                                    : ' — fraco para texto pequeno')}
                                        </li>
                                    );
                                })}
                            </ul>
                        </Panel>

                        <Panel title="Letra, cantos e topo">
                            <div className="grid gap-4">
                                <div className="grid gap-1.5">
                                    <Label htmlFor="email-font">Letra</Label>
                                    <Select
                                        value={data.font}
                                        onValueChange={(value) =>
                                            setData('font', value)
                                        }
                                    >
                                        <SelectTrigger
                                            id="email-font"
                                            className="w-full"
                                        >
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {options.fonts.map((font) => (
                                                <SelectItem
                                                    key={font.value}
                                                    value={font.value}
                                                >
                                                    {font.label}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <p className="text-xs text-muted-foreground">
                                        Só letras que já estão no computador ou
                                        no telemóvel de quem lê.
                                    </p>
                                    <InputError message={errors.font} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label>Cantos</Label>
                                    <ToggleGroup
                                        type="single"
                                        variant="outline"
                                        value={data.radius}
                                        onValueChange={(value) =>
                                            value && setData('radius', value)
                                        }
                                        className="flex-wrap justify-start"
                                    >
                                        {options.radii.map((radius) => (
                                            <ToggleGroupItem
                                                key={radius.value}
                                                value={radius.value}
                                            >
                                                {radius.label}
                                            </ToggleGroupItem>
                                        ))}
                                    </ToggleGroup>
                                    <InputError message={errors.radius} />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label>Topo</Label>
                                    <ToggleGroup
                                        type="single"
                                        variant="outline"
                                        value={data.header}
                                        onValueChange={(value) =>
                                            value && setData('header', value)
                                        }
                                        className="flex-wrap justify-start"
                                    >
                                        {options.headers.map((header) => (
                                            <ToggleGroupItem
                                                key={header.value}
                                                value={header.value}
                                            >
                                                {header.label}
                                            </ToggleGroupItem>
                                        ))}
                                    </ToggleGroup>
                                    <p className="text-xs text-muted-foreground">
                                        O logotipo é o do tema da montra (só PNG
                                        ou JPG).
                                    </p>
                                    <InputError message={errors.header} />
                                </div>
                            </div>
                        </Panel>

                        <Panel
                            title="Rodapé"
                            description="Uma linha extra por cima do copyright (a morada, o NIF). Texto simples."
                        >
                            <div className="grid gap-1.5">
                                <Label htmlFor="email-footer">
                                    Linha do rodapé
                                </Label>
                                <Textarea
                                    id="email-footer"
                                    value={data.footer_text}
                                    maxLength={options.footer_max}
                                    rows={3}
                                    onChange={(event) =>
                                        setData(
                                            'footer_text',
                                            event.target.value,
                                        )
                                    }
                                />
                                <p className="text-xs text-muted-foreground">
                                    {data.footer_text.length}/
                                    {options.footer_max} caracteres, até{' '}
                                    {options.footer_max_lines} linhas. Sem &lt;
                                    nem &gt;.
                                </p>
                                <InputError message={errors.footer_text} />
                            </div>
                        </Panel>

                        <InputError message={errors.version} />

                        <div className="flex flex-wrap items-center gap-3">
                            <Button type="submit" disabled={processing}>
                                {processing && <Spinner />}
                                Guardar aspeto
                            </Button>
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() =>
                                    setData((current) => ({
                                        ...current,
                                        ...defaults,
                                    }))
                                }
                            >
                                Usar o aspeto de origem
                            </Button>
                        </div>
                    </form>

                    <PreviewPanel values={data} emails={emails} />
                </div>
            </div>
        </>
    );
}

/**
 * Um email com o aspeto por gravar (o servidor monta-o com o mesmo tema que
 * os envia), num iframe sem scripts.
 */
function PreviewPanel({
    values,
    emails,
}: {
    values: Form;
    emails: EmailAppearanceOption[];
}) {
    const [email, setEmail] = useState(SAMPLE);
    const [device, setDevice] = useState<Device>('desktop');
    const [result, setResult] = useState<{
        html: string;
        subject: string;
    } | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    useEffect(() => {
        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            requestJson<{ html: string; subject: string }>(
                preview().url,
                'POST',
                { ...values, email },
                controller.signal,
            )
                .then((response) => {
                    setResult(response);
                    setProblem(null);
                })
                .catch((error: unknown) => {
                    if (controller.signal.aborted) {
                        return;
                    }

                    setProblem(
                        error instanceof HttpError && error.status === 422
                            ? 'Há um valor inválido: corrige-o para ver o email.'
                            : 'Não foi possível mostrar o email.',
                    );
                });
        }, 300);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [values, email]);

    return (
        <Panel
            title="Pré-visualização"
            description={
                result
                    ? `Assunto: ${result.subject}`
                    : 'Com dados de exemplo, por gravar.'
            }
        >
            <div className="mb-3 flex flex-wrap items-center gap-2">
                <Select value={email} onValueChange={setEmail}>
                    <SelectTrigger
                        className="w-64"
                        aria-label="Email da pré-visualização"
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        {emails.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <ToggleGroup
                    type="single"
                    size="sm"
                    variant="outline"
                    value={device}
                    onValueChange={(value) =>
                        value && setDevice(value as Device)
                    }
                >
                    <ToggleGroupItem value="desktop">
                        Computador
                    </ToggleGroupItem>
                    <ToggleGroupItem value="mobile">Telemóvel</ToggleGroupItem>
                </ToggleGroup>
            </div>
            {problem && (
                <p className="mb-3 text-sm text-destructive">{problem}</p>
            )}
            {result ? (
                <iframe
                    title="Pré-visualização do email"
                    srcDoc={result.html}
                    sandbox=""
                    className="mx-auto block h-[75vh] max-w-full rounded-md border border-border/60 bg-background"
                    style={{ width: device === 'mobile' ? 375 : 600 }}
                />
            ) : (
                !problem && (
                    <div className="flex h-40 items-center justify-center">
                        <Spinner />
                    </div>
                )
            )}
        </Panel>
    );
}
