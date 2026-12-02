import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { LabelTranslations } from '@/components/admin/label-translations';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { SaveBar } from '@/components/admin/save-bar';
import InputError from '@/components/input-error';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/hooks/use-unsaved-changes';
import { errorsElsewhere } from '@/lib/store-settings';
import { index as settingsIndex, promocoes } from '@/routes/admin/definicoes';
import { update } from '@/routes/admin/montra';
import type {
    AnnouncementForm,
    OffersForm,
    StoreForm,
    StoreSettingsProps,
} from '@/types/store-settings';

/** Os campos numéricos das ofertas, com os limites do pedido. */
const OFFER_FIELDS: {
    key: Exclude<keyof OffersForm, 'enabled'>;
    label: string;
    min: number;
    max: number;
}[] = [
    { key: 'percent', label: 'Desconto (%)', min: 1, max: 50 },
    {
        key: 'days_after_shipping',
        label: 'Dias depois do envio',
        min: 1,
        max: 120,
    },
    { key: 'valid_days', label: 'Validade do código (dias)', min: 7, max: 365 },
    {
        key: 'reminder_days',
        label: 'Lembrete (dias antes de expirar)',
        min: 1,
        max: 30,
    },
];

/** O mesmo limite do StoreSettings::ANNOUNCEMENT_MAX. */
const ANNOUNCEMENT_MAX = 160;

type PromotionsForm = Pick<StoreForm, 'announcement' | 'offers'>;

/** A parte do formulário da montra que esta página edita. */
const pick = (store: StoreForm): PromotionsForm => ({
    announcement: store.announcement,
    offers: store.offers,
});

/**
 * Definições → Promoções: a faixa de aviso do topo da montra e as ofertas
 * para voltar a comprar.
 */
export default function PromotionsSettings({ store }: StoreSettingsProps) {
    const {
        data,
        setData,
        setDefaults,
        transform,
        patch,
        processing,
        errors,
        clearErrors,
    } = useForm<PromotionsForm>(pick(store));

    const [saved, setSaved] = useState(false);

    // Contra as props e não contra os valores iniciais do useForm: depois de
    // gravar, as props trazem o estado novo e o formulário é realinhado com
    // elas no onSuccess — o que o servidor normalizou não fica "por guardar".
    const dirty = JSON.stringify(data) !== JSON.stringify(pick(store));

    useUnsavedChanges(dirty);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        // Só esta parte: o pedido completa o resto com o que está gravado, e
        // props velhas (o Back do browser) não repõem nada das outras páginas.
        transform((current) => ({ ...current, section: 'promocoes' }));
        patch(update().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                const fresh = pick(
                    (page.props as unknown as StoreSettingsProps).store,
                );

                setData(fresh);
                setDefaults(fresh);
                setSaved(true);
                // O prefetch da barra lateral guardou as páginas com as props
                // de antes de gravar.
                router.flushAll();
            },
        });
    };

    const discard = () => {
        setData(pick(store));
        clearErrors();
    };

    const changeAnnouncement = (value: Partial<AnnouncementForm>) => {
        setSaved(false);
        setData((current) => ({
            ...current,
            announcement: { ...current.announcement, ...value },
        }));
    };

    const changeOffers = (value: Partial<OffersForm>) => {
        setSaved(false);
        setData((current) => ({
            ...current,
            offers: { ...current.offers, ...value },
        }));
    };

    // O erro de um campo aninhado chega como "announcement.text.pt".
    const fieldErrors = errors as Record<string, string | undefined>;

    return (
        <>
            <Head title="Promoções" />
            <div className="flex flex-col gap-4">
                <PageHeader
                    title="Promoções"
                    description="O que a montra anuncia a toda a gente e o que oferece a quem já comprou."
                />

                <form
                    onSubmit={submit}
                    className="flex max-w-2xl flex-col gap-4"
                >
                    <Panel
                        title="Faixa de aviso"
                        description="Uma linha por cima do cabeçalho, em todas as páginas da montra: portes grátis, uma promoção, as férias do estúdio."
                    >
                        <div className="grid gap-4">
                            <Label className="flex items-start gap-3 font-normal">
                                <Checkbox
                                    checked={data.announcement.enabled}
                                    onCheckedChange={(checked) =>
                                        changeAnnouncement({
                                            enabled: checked === true,
                                        })
                                    }
                                    className="mt-0.5"
                                />
                                <span className="grid gap-1">
                                    <span className="font-medium">
                                        Mostrar a faixa
                                    </span>
                                    <span className="text-sm text-muted-foreground">
                                        Desmarcar tira-a da montra. O texto fica
                                        guardado para a próxima vez.
                                    </span>
                                </span>
                            </Label>

                            <div className="grid gap-2">
                                <Label htmlFor="announcement_text_pt">
                                    Texto
                                </Label>
                                <Input
                                    id="announcement_text_pt"
                                    value={data.announcement.text.pt ?? ''}
                                    maxLength={ANNOUNCEMENT_MAX}
                                    placeholder="Portes grátis em encomendas acima de 25 €"
                                    onChange={(event) =>
                                        changeAnnouncement({
                                            text: {
                                                ...data.announcement.text,
                                                pt: event.target.value,
                                            },
                                        })
                                    }
                                />
                                <InputError
                                    message={
                                        fieldErrors['announcement.text.pt']
                                    }
                                />
                            </div>

                            <LabelTranslations
                                idPrefix="announcement_text"
                                legend="Texto noutros idiomas"
                                maxLength={ANNOUNCEMENT_MAX}
                                stacked
                                value={data.announcement.text}
                                onChange={(text) =>
                                    changeAnnouncement({ text })
                                }
                            />

                            <div className="grid gap-2">
                                <Label htmlFor="announcement_link">
                                    Link (opcional)
                                </Label>
                                <Input
                                    id="announcement_link"
                                    value={data.announcement.link}
                                    maxLength={255}
                                    placeholder="/envios-e-devolucoes"
                                    onChange={(event) =>
                                        changeAnnouncement({
                                            link: event.target.value,
                                        })
                                    }
                                />
                                <p className="text-xs text-muted-foreground">
                                    Uma página da montra, começada por / e sem o
                                    idioma à frente (/en, /es…): fica sozinha no
                                    idioma de quem visita. Ou um endereço
                                    https://. Vazio, a faixa é só texto.
                                </p>
                                <InputError
                                    message={fieldErrors['announcement.link']}
                                />
                            </div>
                        </div>
                    </Panel>

                    <Panel
                        title="Ofertas para voltar a comprar"
                        description="Uns dias depois do envio, quem comprou recebe um código pessoal de desconto por email, e um lembrete antes de ele expirar."
                    >
                        <div className="grid gap-4">
                            <Label className="flex items-start gap-3 font-normal">
                                <Checkbox
                                    checked={data.offers.enabled}
                                    onCheckedChange={(checked) =>
                                        changeOffers({
                                            enabled: checked === true,
                                        })
                                    }
                                    className="mt-0.5"
                                />
                                <span className="grid gap-1">
                                    <span className="font-medium">
                                        Mandar as ofertas
                                    </span>
                                    <span className="text-sm text-muted-foreground">
                                        Só saem com as compras ligadas para o
                                        público.
                                    </span>
                                </span>
                            </Label>
                            <InputError
                                message={fieldErrors['offers.enabled']}
                            />

                            <div className="grid gap-4 sm:grid-cols-2">
                                {OFFER_FIELDS.map((field) => (
                                    <div key={field.key} className="grid gap-2">
                                        <Label htmlFor={`offers_${field.key}`}>
                                            {field.label}
                                        </Label>
                                        <Input
                                            id={`offers_${field.key}`}
                                            type="number"
                                            inputMode="numeric"
                                            min={field.min}
                                            max={field.max}
                                            value={data.offers[field.key]}
                                            onChange={(event) =>
                                                changeOffers({
                                                    [field.key]: Number(
                                                        event.target.value,
                                                    ),
                                                })
                                            }
                                        />
                                        <InputError
                                            message={
                                                fieldErrors[
                                                    `offers.${field.key}`
                                                ]
                                            }
                                        />
                                    </div>
                                ))}
                            </div>

                            <p className="text-sm text-muted-foreground">
                                A lei só deixa mandar estas ofertas a quem
                                comprou no checkout da loja com a caixa «Não
                                quero receber ofertas» por marcar. Encomendas
                                feitas no backoffice, pagas por link ou de antes
                                da caixa nunca recebem, nem quem recusou. Cada
                                email leva um link para deixar de receber.
                            </p>
                        </div>
                    </Panel>

                    <SaveBar
                        dirty={dirty}
                        processing={processing}
                        saved={saved ? 'Guardado.' : null}
                        onDiscard={discard}
                        elsewhere={errorsElsewhere(errors, 'promocoes')}
                    />
                </form>
            </div>
        </>
    );
}

PromotionsSettings.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Definições', href: settingsIndex() },
        { title: 'Promoções', href: promocoes() },
    ],
};
