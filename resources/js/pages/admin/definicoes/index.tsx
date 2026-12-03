import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { BrandSettingsPanel } from '@/components/admin/brand-settings-panel';
import type { BrandForm } from '@/components/admin/brand-settings-panel';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { SaveBar } from '@/components/admin/save-bar';
import InputError from '@/components/input-error';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useUnsavedChanges } from '@/hooks/use-unsaved-changes';
import { formatCentsIn } from '@/lib/money';
import type { Option } from '@/lib/options';
import { index, logotipo, marca, update } from '@/routes/admin/definicoes';

type Props = {
    settings: { currency: string };
    currencies: Option[];
    /** Com o `logo`, como o `brand` partilhado que esta prop tapa. */
    brand: BrandForm & { logo: string | null };
    /** O logotipo do tema da montra: o id na biblioteca e o URL. */
    logo: { id: number | null; url: string | null };
    /** Só o dono muda o logotipo (como o Tema). */
    canEditLogo: boolean;
};

/** Só o que o formulário da marca edita: o logotipo tem o seu. */
const brandFields = ({ name, tagline }: BrandForm): BrandForm => ({
    name,
    tagline,
});

/**
 * Um pedido da barra de guardar. Chama `next` só quando acabou bem — o
 * seguinte começa depois de este fechar de vez (começado no onSuccess,
 * cancelava a visita que ainda está a fechar), e um erro pára a cadeia: o
 * que falta fica por guardar.
 */
type SaveStep = (next: () => void) => void;

/**
 * O preço de exemplo da pré-visualização. Um valor com cêntimos e com
 * separador de milhares nenhum: chega para se ver o símbolo mudar de lado
 * (24,90 € → 24,90 £) sem distrair com um número grande.
 */
const EXAMPLE_CENTS = 2490;

/**
 * Definições → Geral: a identidade da loja, o logotipo e a moeda. Um
 * formulário e uma barra de guardar, mas um pedido por parte — cada uma tem a
 * sua rota e a sua validação (ver SettingController) —, e só o das partes que
 * mudaram.
 */
export default function SettingsIndex({
    settings,
    currencies,
    brand,
    logo,
    canEditLogo,
}: Props) {
    const brandForm = useForm<BrandForm>(brandFields(brand));
    const logoForm = useForm<{ logo: number | null }>({ logo: logo.id });
    const currencyForm = useForm({ currency: settings.currency });

    /** A miniatura do logotipo escolhido, gravado ou ainda não. */
    const [logoSrc, setLogoSrc] = useState(logo.url);

    /**
     * O texto da última gravação bem-sucedida, ou null. O toast do servidor
     * desaparece sozinho; esta linha fica, e é ela que diz em que é que a
     * loja ficou.
     */
    const [saved, setSaved] = useState<string | null>(null);

    // Contra as props e não contra os valores iniciais do useForm: depois de
    // gravar, as props trazem o estado novo e cada formulário é realinhado com
    // elas no seu onSuccess — o que o servidor normalizou (espaços a mais no
    // nome) não fica "por guardar".
    const brandDirty =
        brandForm.data.name !== brand.name ||
        brandForm.data.tagline !== brand.tagline;
    const logoDirty = canEditLogo && logoForm.data.logo !== logo.id;
    const currencyDirty = currencyForm.data.currency !== settings.currency;
    const dirty = brandDirty || logoDirty || currencyDirty;
    const processing =
        brandForm.processing || logoForm.processing || currencyForm.processing;

    useUnsavedChanges(dirty);

    const saveBrand: SaveStep = (next) => {
        let ok = false;

        brandForm.patch(marca().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                const fresh = brandFields(
                    (page.props as unknown as Props).brand,
                );

                ok = true;
                brandForm.setData(fresh);
                brandForm.setDefaults(fresh);
                // O prefetch da barra lateral guardou as páginas com as props
                // de antes de gravar.
                router.flushAll();
            },
            onFinish: () => ok && next(),
        });
    };

    const saveLogo: SaveStep = (next) => {
        let ok = false;

        logoForm.patch(logotipo().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                const fresh = (page.props as unknown as Props).logo;

                ok = true;
                logoForm.setData({ logo: fresh.id });
                logoForm.setDefaults({ logo: fresh.id });
                setLogoSrc(fresh.url);
                router.flushAll();
            },
            onFinish: () => ok && next(),
        });
    };

    const saveCurrency: SaveStep = (next) => {
        const currency = currencyForm.data.currency;
        let ok = false;

        currencyForm.patch(update().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                const fresh = {
                    currency: (page.props as unknown as Props).settings
                        .currency,
                };

                ok = true;
                currencyForm.setData(fresh);
                currencyForm.setDefaults(fresh);
                setSaved(
                    `Guardado. A loja passa a mostrar ${formatCentsIn(EXAMPLE_CENTS, currency)}.`,
                );
                router.flushAll();
            },
            onFinish: () => ok && next(),
        });
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        const steps = [
            brandDirty && saveBrand,
            logoDirty && saveLogo,
            currencyDirty && saveCurrency,
        ].filter((step): step is SaveStep => step !== false);

        const run = (i: number) => {
            if (i < steps.length) {
                steps[i](() => run(i + 1));
            } else if (!currencyDirty) {
                // Com a moeda, a linha é a dela, que diz como fica o preço.
                setSaved('Guardado.');
            }
        };

        run(0);
    };

    const discard = () => {
        brandForm.setData(brandFields(brand));
        brandForm.clearErrors();
        logoForm.setData({ logo: logo.id });
        logoForm.clearErrors();
        setLogoSrc(logo.url);
        currencyForm.setData({ currency: settings.currency });
        currencyForm.clearErrors();
    };

    return (
        <>
            <Head title="Geral" />
            <div className="flex flex-col gap-4">
                <PageHeader
                    title="Geral"
                    description="O que podes mudar sem um novo deploy."
                />

                <form
                    onSubmit={submit}
                    className="flex max-w-2xl flex-col gap-4"
                >
                    <BrandSettingsPanel
                        brand={brand}
                        data={brandForm.data}
                        errors={brandForm.errors}
                        onChange={(key, value) => {
                            setSaved(null);
                            brandForm.setData((current) => ({
                                ...current,
                                [key]: value,
                            }));
                        }}
                        logo={
                            canEditLogo
                                ? {
                                      value: logoForm.data.logo,
                                      preview: logoSrc,
                                      error: logoForm.errors.logo,
                                      onChange: (id, src) => {
                                          setSaved(null);
                                          logoForm.setData('logo', id);
                                          setLogoSrc(src);
                                      },
                                  }
                                : undefined
                        }
                    />

                    <Panel
                        title="Moeda"
                        description={
                            <>
                                Muda o símbolo e a formatação em toda a loja —{' '}
                                <strong className="font-semibold text-foreground">
                                    não converte valor nenhum
                                </strong>
                                . Um preço de{' '}
                                {formatCentsIn(
                                    EXAMPLE_CENTS,
                                    settings.currency,
                                )}{' '}
                                passa a ser o mesmo número na moeda nova.
                            </>
                        }
                    >
                        <div className="flex flex-wrap items-center gap-4">
                            <Select
                                value={currencyForm.data.currency}
                                onValueChange={(value) => {
                                    setSaved(null);
                                    currencyForm.setData('currency', value);
                                }}
                            >
                                {/*
                                 * O campo não tem <Label> próprio: quem o
                                 * nomeia é o título do painel, e repeti-lo por
                                 * cima do select era dizer "Moeda" duas vezes
                                 * a dois centímetros de distância.
                                 */}
                                <SelectTrigger
                                    className="w-48"
                                    aria-label="Moeda"
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {currencies.map((currency) => (
                                        <SelectItem
                                            key={currency.value}
                                            value={currency.value}
                                        >
                                            {currency.value} — {currency.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>

                            {/*
                             * `tabular-nums` para os dígitos não mudarem de
                             * largura ao saltar de moeda: sem isso a linha
                             * inteira dança a cada escolha do select.
                             */}
                            <p className="flex items-center gap-2 text-sm text-muted-foreground">
                                <span className="tabular-nums">
                                    {formatCentsIn(
                                        EXAMPLE_CENTS,
                                        settings.currency,
                                    )}
                                </span>
                                <span aria-hidden="true">→</span>
                                <span className="sr-only">passa a</span>
                                <span className="font-semibold text-foreground tabular-nums">
                                    {formatCentsIn(
                                        EXAMPLE_CENTS,
                                        currencyForm.data.currency,
                                    )}
                                </span>
                            </p>
                        </div>

                        <InputError
                            message={currencyForm.errors.currency}
                            className="mt-3"
                        />
                    </Panel>

                    <SaveBar
                        dirty={dirty}
                        processing={processing}
                        saved={saved}
                        onDiscard={discard}
                    />
                </form>
            </div>
        </>
    );
}

SettingsIndex.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Definições', href: index() },
    ],
};
