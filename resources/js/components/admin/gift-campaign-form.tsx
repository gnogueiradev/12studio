import type { InertiaFormProps } from '@inertiajs/react';
import { Plus, Trash2, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import type {
    GiftCampaignFormData,
    GiftUnavailable,
    GiftVariantOption,
} from '@/types/gift';

/** Os mesmos limites do SaveGiftCampaignRequest. */
const MAX_TIERS = 5;
const MAX_VARIANTS = 12;

/** Quantas sugestões a pesquisa de variantes mostra de cada vez. */
const SUGGESTIONS = 8;

const REASONS: Record<string, string> = {
    not_for_sale: 'não está à venda na montra',
    custom: 'é por medida',
    sold_out: 'esgotada',
    over_stock: 'sem stock suficiente',
    bad_qty: 'quantidade inválida',
};

type Props = {
    form: InertiaFormProps<GiftCampaignFormData>;
    variantOptions: GiftVariantOption[];
    unavailable?: GiftUnavailable[];
    onSubmit: (event: React.FormEvent) => void;
    submitLabel: string;
};

/** Procurar e juntar variantes a um escalão. */
function VariantPicker({
    selected,
    options,
    onChange,
    id,
}: {
    selected: number[];
    options: GiftVariantOption[];
    onChange: (ids: number[]) => void;
    id: string;
}) {
    const [query, setQuery] = useState('');
    const byId = useMemo(
        () => new Map(options.map((option) => [option.id, option])),
        [options],
    );

    const needle = query.trim().toLowerCase();
    const matches =
        needle === ''
            ? []
            : options
                  .filter(
                      (option) =>
                          !option.archived &&
                          !selected.includes(option.id) &&
                          option.label.toLowerCase().includes(needle),
                  )
                  .slice(0, SUGGESTIONS);

    return (
        <div className="grid gap-2">
            {selected.length > 0 && (
                <ul className="flex flex-wrap gap-2">
                    {selected.map((variantId) => {
                        const option = byId.get(variantId);

                        return (
                            <li
                                key={variantId}
                                className="flex items-center gap-1 rounded-full border border-border bg-muted/50 py-1 pr-1 pl-3 text-sm"
                            >
                                <span>
                                    {option?.label ?? `Variante ${variantId}`}
                                    {option?.archived && ' (arquivada)'}
                                </span>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon"
                                    className="size-6 rounded-full"
                                    aria-label={`Tirar ${option?.label ?? variantId}`}
                                    onClick={() =>
                                        onChange(
                                            selected.filter(
                                                (other) => other !== variantId,
                                            ),
                                        )
                                    }
                                >
                                    <X className="size-3.5" />
                                </Button>
                            </li>
                        );
                    })}
                </ul>
            )}

            {selected.length < MAX_VARIANTS && (
                <div className="relative">
                    <Input
                        id={id}
                        type="search"
                        value={query}
                        onChange={(event) => setQuery(event.target.value)}
                        placeholder="Procurar produto ou variante para oferecer"
                        autoComplete="off"
                    />
                    {matches.length > 0 && (
                        <ul className="absolute z-10 mt-1 w-full overflow-hidden rounded-md border border-border bg-popover text-popover-foreground shadow-md">
                            {matches.map((option) => (
                                <li key={option.id}>
                                    <button
                                        type="button"
                                        className="w-full px-3 py-2 text-left text-sm hover:bg-muted"
                                        onClick={() => {
                                            onChange([...selected, option.id]);
                                            setQuery('');
                                        }}
                                    >
                                        {option.label}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

export function GiftCampaignForm({
    form,
    variantOptions,
    unavailable = [],
    onSubmit,
    submitLabel,
}: Props) {
    const { data, setData, errors, processing } = form;
    const errorOf = (key: string) =>
        (errors as Record<string, string | undefined>)[key];

    const setTier = (
        index: number,
        tier: GiftCampaignFormData['tiers'][number],
    ) =>
        setData(
            'tiers',
            data.tiers.map((current, i) => (i === index ? tier : current)),
        );

    return (
        <form onSubmit={onSubmit} className="flex max-w-3xl flex-col gap-4">
            <Panel title="Campanha">
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-2 sm:col-span-2">
                        <Label htmlFor="name">
                            Nome
                            <span className="font-normal text-muted-foreground">
                                {' '}
                                (só para ti; o cliente não o vê)
                            </span>
                        </Label>
                        <Input
                            id="name"
                            value={data.name}
                            onChange={(event) =>
                                setData('name', event.target.value)
                            }
                            maxLength={120}
                            required
                        />
                        <InputError message={errors.name} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="starts_at">Início (Lisboa)</Label>
                        <Input
                            id="starts_at"
                            type="datetime-local"
                            value={data.starts_at}
                            onChange={(event) =>
                                setData('starts_at', event.target.value)
                            }
                            required
                        />
                        <InputError message={errors.starts_at} />
                    </div>

                    <div className="grid gap-2">
                        <Label htmlFor="ends_at">Fim (Lisboa)</Label>
                        <Input
                            id="ends_at"
                            type="datetime-local"
                            value={data.ends_at}
                            onChange={(event) =>
                                setData('ends_at', event.target.value)
                            }
                            required
                        />
                        <InputError message={errors.ends_at} />
                    </div>

                    <div className="grid gap-2 sm:col-span-2">
                        <Label className="font-normal">
                            <Checkbox
                                checked={data.is_active}
                                onCheckedChange={(checked) =>
                                    setData('is_active', checked === true)
                                }
                            />
                            Ligada (abre e fecha sozinha pelas datas)
                        </Label>
                        <InputError message={errors.is_active} />
                    </div>
                </div>
            </Panel>

            <Panel
                title="Escalões"
                description="Acima de cada valor (peças menos o desconto, sem portes), o cliente leva o brinde do escalão mais alto. Com uma só variante o brinde é fixo; com várias, o cliente escolhe."
            >
                <div className="flex flex-col gap-4">
                    {data.tiers.map((tier, index) => (
                        <div
                            key={index}
                            className="grid gap-3 rounded-lg border border-border/60 p-3"
                        >
                            <div className="flex items-end gap-3">
                                <div className="grid flex-1 gap-2">
                                    <Label htmlFor={`tier-${index}-min`}>
                                        A partir de (€)
                                    </Label>
                                    <Input
                                        id={`tier-${index}-min`}
                                        value={tier.min}
                                        onChange={(event) =>
                                            setTier(index, {
                                                ...tier,
                                                min: event.target.value,
                                            })
                                        }
                                        inputMode="decimal"
                                        className="tabular-nums"
                                        required
                                    />
                                </div>
                                {data.tiers.length > 1 && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="icon"
                                        aria-label="Tirar este escalão"
                                        onClick={() =>
                                            setData(
                                                'tiers',
                                                data.tiers.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            )
                                        }
                                    >
                                        <Trash2 />
                                    </Button>
                                )}
                            </div>
                            <InputError
                                message={errorOf(`tiers.${index}.min`)}
                            />

                            <Label htmlFor={`tier-${index}-variants`}>
                                Brindes
                            </Label>
                            <VariantPicker
                                id={`tier-${index}-variants`}
                                selected={tier.variant_ids}
                                options={variantOptions}
                                onChange={(ids) =>
                                    setTier(index, {
                                        ...tier,
                                        variant_ids: ids,
                                    })
                                }
                            />
                            <InputError
                                message={
                                    errorOf(`tiers.${index}.variant_ids`) ??
                                    Object.entries(errors).find(([key]) =>
                                        key.startsWith(
                                            `tiers.${index}.variant_ids.`,
                                        ),
                                    )?.[1]
                                }
                            />
                        </div>
                    ))}

                    <InputError message={errors.tiers} />

                    {data.tiers.length < MAX_TIERS && (
                        <Button
                            type="button"
                            variant="outline"
                            className="self-start"
                            onClick={() =>
                                setData('tiers', [
                                    ...data.tiers,
                                    { min: '', variant_ids: [] },
                                ])
                            }
                        >
                            <Plus />
                            Juntar escalão
                        </Button>
                    )}
                </div>
            </Panel>

            {unavailable.length > 0 && (
                <div
                    role="status"
                    className="rounded-xl border border-warning/40 bg-warning-soft p-4 text-sm text-warning-soft-foreground"
                >
                    <p className="font-medium">
                        Hoje estes brindes não seriam oferecidos:
                    </p>
                    <ul className="mt-2 list-disc pl-5">
                        {unavailable.map((item) => (
                            <li
                                key={`${item.tier_min_cents}-${item.variant_id}`}
                            >
                                {item.label} —{' '}
                                {REASONS[item.reason] ?? item.reason}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            <div>
                <Button
                    type="submit"
                    className="rounded-full"
                    disabled={processing}
                >
                    {processing && <Spinner />}
                    {submitLabel}
                </Button>
            </div>
        </form>
    );
}
