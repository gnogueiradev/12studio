import { Head, router, useForm } from '@inertiajs/react';
import { ExternalLink } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { focusSaveStatus, SaveBar } from '@/components/admin/save-bar';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useUnsavedChanges } from '@/hooks/use-unsaved-changes';
import { errorsElsewhere } from '@/lib/store-settings';
import { home } from '@/routes';
import { estado, index as settingsIndex } from '@/routes/admin/definicoes';
import { update } from '@/routes/admin/montra';
import type { StoreSettingsProps } from '@/types/store-settings';

/** Os mesmos modos do StoreSettings::SHOP_MODES. */
const SHOP_MODES = [
    { value: 'off', label: 'Desligadas' },
    { value: 'staff', label: 'Só para a equipa' },
    { value: 'on', label: 'Ligadas' },
];

/** Um código por linha ou separados por vírgulas; repetidos juntam-se. */
const parseCodes = (text: string): string[] => [
    ...new Set(
        text
            .split(/[\s,;]+/)
            .map((code) => code.trim())
            .filter((code) => code !== ''),
    ),
];

const formFrom = (store: StoreSettingsProps['store']) => ({
    open: store.open,
    shop: store.shop,
    hand_delivery_enabled: store.hand_delivery.enabled,
    hand_delivery_codes: store.hand_delivery.postal_codes.join('\n'),
});

/**
 * Definições → Estado da loja: a montra aberta ou fechada, e as compras. As
 * duas mudanças que os clientes sentem logo — abrir e ligar as compras —
 * pedem confirmação; fechar e desligar não, porque é o caminho seguro.
 */
export default function StoreStatusSettings({
    store,
    shopReady,
    shopTestMode,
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
    } = useForm({
        open: store.open,
        shop: store.shop,
        hand_delivery_enabled: store.hand_delivery.enabled,
        hand_delivery_codes: store.hand_delivery.postal_codes.join('\n'),
    });

    // Os erros do servidor chegam com as chaves do pedido, não as do useForm.
    const fieldErrors = errors as Record<string, string | undefined>;

    const [saved, setSaved] = useState(false);
    const [confirming, setConfirming] = useState(false);

    /**
     * O que o diálogo está a confirmar, fixado quando abre. Calculado a cada
     * render, o título mudava durante a animação de fecho: depois de gravar,
     * as props novas já não estão a "abrir" nada.
     */
    const [confirm, setConfirm] = useState({
        opening: false,
        enablingShop: false,
    });

    // Contra as props: depois de gravar, trazem o estado novo e o formulário
    // é realinhado com elas no onSuccess.
    const dirty =
        data.open !== store.open ||
        data.shop !== store.shop ||
        data.hand_delivery_enabled !== store.hand_delivery.enabled ||
        JSON.stringify(parseCodes(data.hand_delivery_codes)) !==
            JSON.stringify(store.hand_delivery.postal_codes);

    useUnsavedChanges(dirty);

    const opening = data.open && !store.open;
    const enablingShop = data.shop === 'on' && store.shop !== 'on';

    const save = () => {
        // Só esta parte: o pedido completa o resto com o que está gravado, e
        // props velhas (o Back do browser) não repõem nada das outras páginas.
        transform((current) => ({
            open: current.open,
            shop: current.shop,
            hand_delivery: {
                enabled: current.hand_delivery_enabled,
                postal_codes: parseCodes(current.hand_delivery_codes),
            },
            section: 'estado',
        }));
        patch(update().url, {
            preserveScroll: true,
            onSuccess: (page) => {
                const fresh = (page.props as unknown as StoreSettingsProps)
                    .store;
                const form = formFrom(fresh);

                setData(form);
                setDefaults(form);
                setSaved(true);
                // O prefetch da barra lateral guardou as páginas com as props
                // de antes de gravar.
                router.flushAll();
            },
            onFinish: () => setConfirming(false),
        });
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (opening || enablingShop) {
            setConfirm({ opening, enablingShop });
            setConfirming(true);

            return;
        }

        save();
    };

    const change = (value: Partial<typeof data>) => {
        setSaved(false);
        setData((current) => ({ ...current, ...value }));
    };

    const discard = () => {
        setData(formFrom(store));
        clearErrors();
    };

    return (
        <>
            <Head title="Estado da loja" />
            <div className="flex flex-col gap-4">
                <PageHeader
                    title="Estado da loja"
                    description="Se a montra está aberta ao público e se os clientes já podem comprar."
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
                        title="Estado"
                        description={
                            store.open
                                ? 'A montra está aberta: qualquer visitante vê o catálogo.'
                                : 'A montra está fechada: os visitantes veem a página "em breve". Tu, com sessão de admin, vês a montra com um aviso por cima.'
                        }
                    >
                        <Label className="flex items-start gap-3 font-normal">
                            <Checkbox
                                checked={data.open}
                                onCheckedChange={(checked) =>
                                    change({ open: checked === true })
                                }
                                className="mt-0.5"
                            />
                            <span className="grid gap-1">
                                <span className="font-medium">
                                    Montra aberta ao público
                                </span>
                                <span className="text-sm text-muted-foreground">
                                    Desmarcar volta a pôr a página "em breve"
                                    para quem visita. Nada se apaga.
                                </span>
                            </span>
                        </Label>
                        <InputError message={errors.open} />

                        <div className="mt-4 grid gap-2">
                            <Label htmlFor="shop">Compras na montra</Label>
                            <Select
                                value={data.shop}
                                onValueChange={(value) =>
                                    change({ shop: value })
                                }
                            >
                                <SelectTrigger id="shop" className="w-64">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    {SHOP_MODES.map((mode) => (
                                        <SelectItem
                                            key={mode.value}
                                            value={mode.value}
                                        >
                                            {mode.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={errors.shop} />
                            {!shopReady && (
                                <p className="text-sm text-muted-foreground">
                                    O Stripe ou o segredo do webhook não estão
                                    configurados: as compras ficam desligadas
                                    seja qual for a escolha.
                                </p>
                            )}
                            {shopTestMode && (
                                <p className="text-sm text-muted-foreground">
                                    O Stripe está em modo de teste: as compras
                                    só funcionam para a equipa, mesmo com
                                    «Ligadas» escolhido.
                                </p>
                            )}
                        </div>
                    </Panel>

                    <Panel
                        title="Entrega em mão"
                        description="Entrega grátis em mão, em Gaia, para quem compra com uma morada dos códigos postais abaixo."
                    >
                        <Label className="flex items-start gap-3 font-normal">
                            <Checkbox
                                checked={data.hand_delivery_enabled}
                                onCheckedChange={(checked) =>
                                    change({
                                        hand_delivery_enabled: checked === true,
                                    })
                                }
                                className="mt-0.5"
                            />
                            <span className="font-medium">
                                Entrega em mão ligada
                            </span>
                        </Label>
                        <InputError
                            message={fieldErrors['hand_delivery.enabled']}
                        />

                        <div className="mt-4 grid gap-2">
                            <Label htmlFor="hand_delivery_codes">
                                Códigos postais
                            </Label>
                            <textarea
                                id="hand_delivery_codes"
                                rows={4}
                                value={data.hand_delivery_codes}
                                onChange={(event) =>
                                    change({
                                        hand_delivery_codes: event.target.value,
                                    })
                                }
                                className="w-64 rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs"
                            />
                            <p className="text-sm text-muted-foreground">
                                Um por linha ou separados por vírgulas. Com 4
                                dígitos (4400) vale para todas as moradas; com 7
                                (4400-123), só para essa. Só aparece a quem
                                compra com uma morada destes códigos postais.
                            </p>
                            <InputError
                                message={
                                    fieldErrors['hand_delivery.postal_codes'] ??
                                    Object.entries(fieldErrors).find(([key]) =>
                                        key.startsWith(
                                            'hand_delivery.postal_codes.',
                                        ),
                                    )?.[1]
                                }
                            />
                        </div>
                    </Panel>

                    <SaveBar
                        dirty={dirty}
                        processing={processing}
                        saved={saved ? 'Guardado.' : null}
                        onDiscard={discard}
                        elsewhere={errorsElsewhere(errors, 'estado')}
                    />
                </form>
            </div>

            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title={
                    confirm.opening && confirm.enablingShop
                        ? 'Abrir a montra e ligar as compras?'
                        : confirm.opening
                          ? 'Abrir a montra ao público?'
                          : 'Ligar as compras para o público?'
                }
                description={
                    <ul className="list-disc space-y-1 pl-5">
                        {confirm.opening && (
                            <li>
                                Qualquer visitante passa a ver o catálogo, em
                                vez da página "em breve".
                            </li>
                        )}
                        {confirm.enablingShop && (
                            <li>
                                Os clientes passam a poder pôr peças no carrinho
                                e pagar na montra.
                                {!shopReady &&
                                    ' O Stripe ainda não está configurado: só começam quando estiver.'}
                            </li>
                        )}
                    </ul>
                }
                confirmLabel={
                    confirm.opening && confirm.enablingShop
                        ? 'Abrir e ligar'
                        : confirm.opening
                          ? 'Abrir a montra'
                          : 'Ligar as compras'
                }
                processing={processing}
                onConfirm={save}
                onCloseAutoFocus={(event) => {
                    // Gravou: o Guardar a que o foco voltaria saiu com a
                    // barra. Cancelou ou falhou: volta para ele, como sempre.
                    if (!dirty) {
                        event.preventDefault();
                        focusSaveStatus();
                    }
                }}
            />
        </>
    );
}

StoreStatusSettings.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Definições', href: settingsIndex() },
        { title: 'Estado da loja', href: estado() },
    ],
};
