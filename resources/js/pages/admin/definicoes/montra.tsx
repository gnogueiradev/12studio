import { Head, router, useForm } from '@inertiajs/react';
import { ExternalLink } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { SaveBar } from '@/components/admin/save-bar';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useUnsavedChanges } from '@/hooks/use-unsaved-changes';
import { errorsElsewhere } from '@/lib/store-settings';
import { home } from '@/routes';
import { index as settingsIndex } from '@/routes/admin/definicoes';
import { index, update } from '@/routes/admin/montra';
import type { StoreForm, StoreSettingsProps } from '@/types/store-settings';

type ContactsForm = Pick<
    StoreForm,
    | 'contact_email'
    | 'phone'
    | 'address'
    | 'opening_hours'
    | 'response_hours'
    | 'locales'
    | 'social'
>;

/** A parte do formulário da montra que esta página edita. */
const pick = (store: StoreForm): ContactsForm => ({
    contact_email: store.contact_email,
    phone: store.phone,
    address: store.address,
    opening_hours: store.opening_hours,
    response_hours: store.response_hours,
    locales: store.locales,
    social: store.social,
});

/**
 * Definições → Montra: os contactos que a montra mostra (rodapé, página de
 * contacto, botão "Fala connosco"), os idiomas e as redes sociais. Abrir a
 * loja vive no Estado da loja, e a faixa e as ofertas nas Promoções.
 */
export default function StoreSettingsPage({
    store,
    networks,
    languages,
}: StoreSettingsProps) {
    const {
        data,
        setData,
        setDefaults,
        transform,
        patch,
        processing,
        errors,
        clearErrors,
    } = useForm<ContactsForm>(pick(store));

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
        transform((current) => ({ ...current, section: 'montra' }));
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

    const change = <K extends keyof ContactsForm>(
        key: K,
        value: ContactsForm[K],
    ) => {
        setSaved(false);
        setData((current) => ({ ...current, [key]: value }));
    };

    const toggleLocale = (code: string, on: boolean) => {
        setSaved(false);
        setData((current) => ({
            ...current,
            // Pela ordem da lista e não pela dos cliques: assim o "por
            // guardar" não acende só por se desligar e voltar a ligar.
            locales: languages
                .map((language) => language.value)
                .filter((value) =>
                    value === code ? on : current.locales.includes(value),
                ),
        }));
    };

    const changeSocial = (network: string, value: string) => {
        setSaved(false);
        setData((current) => ({
            ...current,
            social: { ...current.social, [network]: value },
        }));
    };

    // O erro de um campo aninhado chega como "social.instagram".
    const fieldErrors = errors as Record<string, string | undefined>;

    return (
        <>
            <Head title="Montra" />
            <div className="flex flex-col gap-4">
                <PageHeader
                    title="Montra"
                    description="Como é que os clientes falam contigo, e em que línguas."
                >
                    <Button variant="outline" asChild>
                        <a href={home().url} target="_blank" rel="noreferrer">
                            <ExternalLink />
                            Ver montra
                        </a>
                    </Button>
                </PageHeader>

                <form
                    onSubmit={submit}
                    className="flex max-w-2xl flex-col gap-4"
                >
                    <Panel
                        title="Contactos"
                        description="Aparecem no rodapé, na página de contacto e no botão “Fala connosco”. Os campos vazios não se mostram."
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="grid gap-2">
                                <Label htmlFor="contact_email">Email</Label>
                                <Input
                                    id="contact_email"
                                    type="email"
                                    value={data.contact_email}
                                    maxLength={120}
                                    placeholder="ola@aminhaloja.pt"
                                    onChange={(event) =>
                                        change(
                                            'contact_email',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={errors.contact_email} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="phone">Telefone</Label>
                                <Input
                                    id="phone"
                                    type="tel"
                                    value={data.phone}
                                    maxLength={30}
                                    placeholder="+351 912 345 678"
                                    onChange={(event) =>
                                        change('phone', event.target.value)
                                    }
                                />
                                <InputError message={errors.phone} />
                            </div>
                            <div className="grid gap-2 sm:col-span-2">
                                <Label htmlFor="address">Morada</Label>
                                <Input
                                    id="address"
                                    value={data.address}
                                    maxLength={200}
                                    onChange={(event) =>
                                        change('address', event.target.value)
                                    }
                                />
                                <InputError message={errors.address} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="opening_hours">Horário</Label>
                                <Input
                                    id="opening_hours"
                                    value={data.opening_hours}
                                    maxLength={120}
                                    placeholder="Seg–Sex, 10h–18h"
                                    onChange={(event) =>
                                        change(
                                            'opening_hours',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={errors.opening_hours} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="response_hours">
                                    Tempo de resposta (horas)
                                </Label>
                                <Input
                                    id="response_hours"
                                    type="number"
                                    inputMode="numeric"
                                    min={1}
                                    max={168}
                                    value={data.response_hours ?? ''}
                                    placeholder="24"
                                    onChange={(event) =>
                                        change(
                                            'response_hours',
                                            event.target.value === ''
                                                ? null
                                                : Number(event.target.value),
                                        )
                                    }
                                />
                                <InputError message={errors.response_hours} />
                            </div>
                        </div>
                        {data.response_hours !== null && (
                            <p className="mt-4 text-sm text-muted-foreground">
                                Na montra: “Respondemos normalmente em{' '}
                                {data.response_hours}{' '}
                                {data.response_hours === 1 ? 'hora' : 'horas'}.”
                            </p>
                        )}
                    </Panel>

                    <Panel
                        title="Idiomas"
                        description="Em que línguas a montra está disponível. O português é o da raiz do site e não se desliga; os outros ficam em /es, /en e /fr."
                    >
                        <div className="flex flex-wrap gap-x-6 gap-y-3">
                            {languages.map((language) => (
                                <Label
                                    key={language.value}
                                    className="flex items-center gap-2 font-normal"
                                >
                                    <Checkbox
                                        checked={data.locales.includes(
                                            language.value,
                                        )}
                                        disabled={language.locked}
                                        onCheckedChange={(checked) =>
                                            toggleLocale(
                                                language.value,
                                                checked === true,
                                            )
                                        }
                                    />
                                    {language.label}
                                </Label>
                            ))}
                        </div>
                        <InputError message={errors.locales} />
                    </Panel>

                    <Panel
                        title="Redes sociais"
                        description="O link completo do perfil, começado por https://. Os campos vazios não se mostram."
                    >
                        <div className="grid gap-4 sm:grid-cols-2">
                            {networks.map((network) => (
                                <div key={network.value} className="grid gap-2">
                                    <Label htmlFor={`social_${network.value}`}>
                                        {network.label}
                                    </Label>
                                    <Input
                                        id={`social_${network.value}`}
                                        type="url"
                                        value={data.social[network.value] ?? ''}
                                        maxLength={255}
                                        placeholder="https://"
                                        onChange={(event) =>
                                            changeSocial(
                                                network.value,
                                                event.target.value,
                                            )
                                        }
                                    />
                                    <InputError
                                        message={
                                            fieldErrors[
                                                `social.${network.value}`
                                            ]
                                        }
                                    />
                                </div>
                            ))}
                        </div>
                    </Panel>

                    <SaveBar
                        dirty={dirty}
                        processing={processing}
                        saved={saved ? 'Guardado.' : null}
                        onDiscard={discard}
                        elsewhere={errorsElsewhere(errors, 'montra')}
                    />
                </form>
            </div>
        </>
    );
}

StoreSettingsPage.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Definições', href: settingsIndex() },
        { title: 'Montra', href: index() },
    ],
};
