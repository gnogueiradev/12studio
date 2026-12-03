import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { ProductPicker } from '@/components/admin/montra/product-picker';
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
import {
    MAX_SEGMENT_RULES,
    SEGMENT_FIELDS,
    SEGMENT_TOPICS,
} from '@/types/newsletter';
import type {
    CampaignSegment,
    CategoryOption,
    SegmentFieldOption,
    SegmentRule,
} from '@/types/newsletter';
import type { ProductOption } from '@/types/page-builder';

type Props = {
    segment: CampaignSegment;
    onChange: (segment: CampaignSegment) => void;
    /** Os tipos de marketing têm mais duas condições (subscrição e tema). */
    marketing: boolean;
    categories: CategoryOption[];
    knownProducts: Record<number, ProductOption>;
    onKnownProduct: (product: ProductOption) => void;
    errors: Record<string, string | undefined>;
};

/** As condições que servem a este tipo de campanha. */
export function segmentFields(marketing: boolean): SegmentFieldOption[] {
    return SEGMENT_FIELDS.filter((field) => marketing || !field.marketing);
}

/** Uma condição nova: o campo, a primeira comparação e o valor por escolher. */
export function newRule(field: SegmentFieldOption): SegmentRule {
    const value =
        field.kind === 'bool' ? true : field.kind === 'topic' ? 'promos' : null;

    return field.ops
        ? { field: field.value, op: field.ops[0].value, value }
        : { field: field.value, value };
}

/** O segmento "à medida" de partida: uma só condição. */
export function newCustomSegment(marketing: boolean): CampaignSegment {
    return {
        key: 'custom',
        match: 'all',
        rules: [newRule(segmentFields(marketing)[0])],
    };
}

let ruleCounter = 0;
const nextRuleId = () => `rule-${(ruleCounter += 1)}`;

/**
 * O construtor do segmento "à medida": de 1 a 10 condições, combinadas com
 * "todas" ou "qualquer uma". Só filtra quem o tipo da campanha já alcança:
 * nunca acrescenta ninguém.
 */
export function CustomSegmentBuilder({
    segment,
    onChange,
    marketing,
    categories,
    knownProducts,
    onKnownProduct,
    errors,
}: Props) {
    const rules = segment.rules ?? [];
    const fields = segmentFields(marketing);
    const match = segment.match ?? 'all';

    // Um id estável por linha, só do ecrã (não se grava): tirar uma linha não
    // troca o estado das outras. Se as condições mudaram por fora, refazem-se.
    const [ids, setIds] = useState<string[]>(() => rules.map(nextRuleId));
    const rowIds = ids.length === rules.length ? ids : rules.map(nextRuleId);

    const setRules = (next: SegmentRule[], nextIds: string[] = rowIds) => {
        setIds(nextIds);
        onChange({ ...segment, rules: next });
    };

    const changeRule = (position: number, rule: SegmentRule) =>
        setRules(
            rules.map((current, at) => (at === position ? rule : current)),
        );

    return (
        <div className="grid gap-3 sm:col-span-2">
            <div className="grid gap-1.5 sm:max-w-xs">
                <Label htmlFor="segment-match">Quem recebe</Label>
                <Select
                    value={match}
                    onValueChange={(value) =>
                        onChange({
                            ...segment,
                            match: value === 'any' ? 'any' : 'all',
                        })
                    }
                >
                    <SelectTrigger id="segment-match">
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="all">
                            Quem cumprir todas as condições
                        </SelectItem>
                        <SelectItem value="any">
                            Quem cumprir qualquer uma
                        </SelectItem>
                    </SelectContent>
                </Select>
                <InputError message={errors['segment.match']} />
            </div>
            <ul className="grid gap-2">
                {rules.map((rule, position) => (
                    <RuleRow
                        key={rowIds[position]}
                        position={position}
                        rule={rule}
                        fields={fields}
                        categories={categories}
                        knownProducts={knownProducts}
                        onKnownProduct={onKnownProduct}
                        onChange={(next) => changeRule(position, next)}
                        onRemove={
                            rules.length > 1
                                ? () =>
                                      setRules(
                                          rules.filter(
                                              (_, at) => at !== position,
                                          ),
                                          rowIds.filter(
                                              (_, at) => at !== position,
                                          ),
                                      )
                                : null
                        }
                        errors={errors}
                    />
                ))}
            </ul>
            <InputError message={errors['segment.rules']} />
            <div className="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={rules.length >= MAX_SEGMENT_RULES}
                    onClick={() =>
                        setRules(
                            [...rules, newRule(fields[0])],
                            [...rowIds, nextRuleId()],
                        )
                    }
                >
                    <Plus aria-hidden />
                    Juntar condição
                </Button>
                <p className="text-xs text-muted-foreground">
                    {rules.length} de {MAX_SEGMENT_RULES}. Só filtra quem este
                    tipo de campanha já alcança: nunca acrescenta ninguém.
                </p>
            </div>
        </div>
    );
}

function RuleRow({
    position,
    rule,
    fields,
    categories,
    knownProducts,
    onKnownProduct,
    onChange,
    onRemove,
    errors,
}: {
    position: number;
    rule: SegmentRule;
    fields: SegmentFieldOption[];
    categories: CategoryOption[];
    knownProducts: Record<number, ProductOption>;
    onKnownProduct: (product: ProductOption) => void;
    onChange: (rule: SegmentRule) => void;
    onRemove: (() => void) | null;
    errors: Record<string, string | undefined>;
}) {
    const field = SEGMENT_FIELDS.find((option) => option.value === rule.field);
    const path = `segment.rules.${position}`;
    const id = `segment-rule-${position}`;
    const error =
        errors[`${path}.field`] ??
        errors[`${path}.op`] ??
        errors[`${path}.value`];

    return (
        <li className="grid gap-2 rounded-md border border-border/60 p-3">
            <div className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_minmax(0,10rem)_minmax(0,1fr)_auto] sm:items-start">
                <div className="grid gap-1.5">
                    <Label htmlFor={`${id}-field`} className="sr-only">
                        Condição {position + 1}
                    </Label>
                    <Select
                        value={rule.field}
                        onValueChange={(value) => {
                            const next = fields.find(
                                (option) => option.value === value,
                            );

                            if (next) {
                                onChange(newRule(next));
                            }
                        }}
                    >
                        <SelectTrigger id={`${id}-field`}>
                            <SelectValue placeholder="Escolhe a condição" />
                        </SelectTrigger>
                        <SelectContent>
                            {fields.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                {field?.ops ? (
                    <Select
                        value={rule.op}
                        onValueChange={(op) => onChange({ ...rule, op })}
                    >
                        <SelectTrigger
                            id={`${id}-op`}
                            aria-label={`Comparação da condição ${position + 1}`}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            {field.ops.map((op) => (
                                <SelectItem key={op.value} value={op.value}>
                                    {op.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                ) : (
                    <span aria-hidden className="hidden sm:block" />
                )}
                {field && (
                    <ValueInput
                        id={`${id}-value`}
                        position={position}
                        kind={field.kind}
                        rule={rule}
                        categories={categories}
                        knownProducts={knownProducts}
                        onKnownProduct={onKnownProduct}
                        onChange={onChange}
                    />
                )}
                <Button
                    type="button"
                    variant="ghost"
                    size="icon"
                    aria-label={`Tirar a condição ${position + 1}`}
                    disabled={onRemove === null}
                    onClick={() => onRemove?.()}
                >
                    <Trash2 aria-hidden />
                </Button>
            </div>
            <InputError message={error} />
        </li>
    );
}

function ValueInput({
    id,
    position,
    kind,
    rule,
    categories,
    knownProducts,
    onKnownProduct,
    onChange,
}: {
    id: string;
    position: number;
    kind: SegmentFieldOption['kind'];
    rule: SegmentRule;
    categories: CategoryOption[];
    knownProducts: Record<number, ProductOption>;
    onKnownProduct: (product: ProductOption) => void;
    onChange: (rule: SegmentRule) => void;
}) {
    const label = `Valor da condição ${position + 1}`;

    switch (kind) {
        case 'category':
            return (
                <Select
                    value={
                        typeof rule.value === 'number'
                            ? String(rule.value)
                            : undefined
                    }
                    onValueChange={(value) =>
                        onChange({ ...rule, value: Number(value) })
                    }
                >
                    <SelectTrigger id={id} aria-label={label}>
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
            );
        case 'product':
            return (
                <ProductPicker
                    id={id}
                    value={typeof rule.value === 'number' ? [rule.value] : []}
                    max={1}
                    compact
                    known={knownProducts}
                    onKnown={onKnownProduct}
                    onChange={(ids) =>
                        onChange({ ...rule, value: ids[0] ?? null })
                    }
                />
            );
        case 'bool':
            return (
                <Select
                    value={rule.value === false ? 'no' : 'yes'}
                    onValueChange={(value) =>
                        onChange({ ...rule, value: value === 'yes' })
                    }
                >
                    <SelectTrigger id={id} aria-label={label}>
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent>
                        <SelectItem value="yes">Sim</SelectItem>
                        <SelectItem value="no">Não</SelectItem>
                    </SelectContent>
                </Select>
            );
        case 'topic':
            return (
                <Select
                    value={
                        typeof rule.value === 'string' ? rule.value : undefined
                    }
                    onValueChange={(value) => onChange({ ...rule, value })}
                >
                    <SelectTrigger id={id} aria-label={label}>
                        <SelectValue placeholder="Escolhe o tema" />
                    </SelectTrigger>
                    <SelectContent>
                        {SEGMENT_TOPICS.map((topic) => (
                            <SelectItem key={topic.value} value={topic.value}>
                                {topic.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            );
        case 'euros':
            // Mostra euros; grava cêntimos.
            return (
                <Input
                    id={id}
                    aria-label={label}
                    type="number"
                    inputMode="decimal"
                    min={0}
                    max={100000}
                    step="0.01"
                    value={
                        typeof rule.value === 'number'
                            ? String(rule.value / 100)
                            : ''
                    }
                    onChange={(event) =>
                        onChange({
                            ...rule,
                            value:
                                event.target.value === ''
                                    ? null
                                    : Math.round(
                                          Number(event.target.value) * 100,
                                      ),
                        })
                    }
                />
            );
        default:
            return (
                <Input
                    id={id}
                    aria-label={label}
                    type="number"
                    inputMode="numeric"
                    min={kind === 'days' ? 1 : 0}
                    max={kind === 'days' ? 3650 : 1000}
                    step={1}
                    value={typeof rule.value === 'number' ? rule.value : ''}
                    onChange={(event) =>
                        onChange({
                            ...rule,
                            value:
                                event.target.value === ''
                                    ? null
                                    : Number(event.target.value),
                        })
                    }
                />
            );
    }
}
