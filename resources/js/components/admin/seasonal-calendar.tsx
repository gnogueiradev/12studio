import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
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
import { destroy, store, visibility } from '@/routes/admin/marketing/dates';
import { create } from '@/routes/admin/newsletter';
import type {
    CalendarDate,
    CalendarOwnDate,
    MarketingCalendar,
} from '@/types/marketing';

type Props = { calendar: MarketingCalendar };

/** "2026-02-14" → "sábado, 14 de fevereiro". */
function longDate(value: string): string {
    const [year, month, day] = value.split('-').map(Number);

    return new Intl.DateTimeFormat('pt-PT', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

/** "2026-11-25" → "25 de novembro". */
function shortDate(value: string): string {
    const [year, month, day] = value.split('-').map(Number);

    return new Intl.DateTimeFormat('pt-PT', {
        day: 'numeric',
        month: 'long',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(year, month - 1, day)));
}

function monthName(month: number): string {
    return new Intl.DateTimeFormat('pt-PT', {
        month: 'long',
        timeZone: 'UTC',
    }).format(new Date(Date.UTC(2024, month - 1, 1)));
}

function daysText(days: number): string {
    if (days === 0) {
        return 'hoje';
    }

    return days === 1 ? 'amanhã' : `daqui a ${days} dias`;
}

function prepareText(date: CalendarDate): string {
    return date.prepare_expired
        ? 'Prepara até: já passou'
        : `Prepara até ${shortDate(date.prepare_by)}`;
}

/**
 * O cartão "Próximas datas" do painel de Marketing: as datas sazonais dos
 * próximos 90 dias, até quando convém preparar cada campanha e um botão que
 * abre a campanha nova já com o tipo e o assunto sugeridos. "Gerir datas"
 * acrescenta as do dono e mostra ou esconde as do catálogo.
 */
export function SeasonalCalendar({ calendar }: Props) {
    const [managing, setManaging] = useState(false);

    return (
        <>
            <Panel
                title="Próximas datas"
                description="As datas dos próximos 90 dias e até quando convém preparar a campanha de cada uma."
                aside={
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setManaging(true)}
                    >
                        Gerir datas
                    </Button>
                }
            >
                {calendar.upcoming.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Nenhuma data nos próximos 90 dias.
                    </p>
                ) : (
                    <ul className="flex flex-col divide-y divide-border/60 text-sm">
                        {calendar.upcoming.map((date) => (
                            <li
                                key={`${date.key}-${date.date}`}
                                className="flex flex-wrap items-center justify-between gap-2 py-2 first:pt-0 last:pb-0"
                            >
                                <div className="flex flex-col">
                                    <span className="font-medium">
                                        {date.name}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {longDate(date.date)} ·{' '}
                                        {daysText(date.days_until)}
                                    </span>
                                    <span
                                        className={
                                            date.prepare_expired
                                                ? 'text-xs text-destructive'
                                                : 'text-xs text-muted-foreground'
                                        }
                                    >
                                        {prepareText(date)}
                                    </span>
                                </div>
                                <Button size="sm" variant="outline" asChild>
                                    <Link
                                        href={create({
                                            query: {
                                                type: 'promo',
                                                subject: date.subject,
                                            },
                                        })}
                                    >
                                        Criar campanha
                                    </Link>
                                </Button>
                            </li>
                        ))}
                    </ul>
                )}
            </Panel>
            <ManageDialog
                calendar={calendar}
                open={managing}
                onOpenChange={setManaging}
            />
        </>
    );
}

function ManageDialog({
    calendar,
    open,
    onOpenChange,
}: Props & { open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({
        name: '',
        month: '1',
        day: '1',
        lead_days: '14',
        subject: '',
    });
    const [busy, setBusy] = useState<string | null>(null);
    const [pending, setPending] = useState<CalendarOwnDate | null>(null);

    const add = () =>
        form.post(store().url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });

    const toggle = (key: string, hidden: boolean) => {
        setBusy(key);
        router.post(
            visibility().url,
            { key, hidden },
            {
                preserveScroll: true,
                onFinish: () => setBusy(null),
            },
        );
    };

    const remove = (id: number) => {
        setBusy(`own:${id}`);
        router.delete(destroy(id).url, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(null);
                setPending(null);
            },
        });
    };

    return (
        <>
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-xl">
                    <DialogHeader>
                        <DialogTitle>Gerir datas</DialogTitle>
                        <DialogDescription>
                            As tuas datas repetem-se todos os anos. As do
                            catálogo podem esconder-se sem se perderem.
                        </DialogDescription>
                    </DialogHeader>

                    <section className="flex flex-col gap-2">
                        <h3 className="text-sm font-medium">Catálogo</h3>
                        <ul className="grid gap-2 sm:grid-cols-2">
                            {calendar.catalogue.map((date) => (
                                <li
                                    key={date.key}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <Checkbox
                                        id={`cal-${date.key}`}
                                        checked={!date.hidden}
                                        disabled={busy === date.key}
                                        onCheckedChange={(checked) =>
                                            toggle(date.key, checked !== true)
                                        }
                                    />
                                    <Label htmlFor={`cal-${date.key}`}>
                                        {date.name}
                                    </Label>
                                </li>
                            ))}
                        </ul>
                    </section>

                    <section className="flex flex-col gap-2">
                        <h3 className="text-sm font-medium">As minhas datas</h3>
                        {calendar.own.length === 0 ? (
                            <p className="text-sm text-muted-foreground">
                                Ainda não acrescentaste nenhuma.
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-2 text-sm">
                                {calendar.own.map((date) => (
                                    <li
                                        key={date.id}
                                        className="flex items-center justify-between gap-2"
                                    >
                                        <span>
                                            <span className="font-medium">
                                                {date.name}
                                            </span>{' '}
                                            <span className="text-muted-foreground">
                                                · {date.day} de{' '}
                                                {monthName(date.month)} ·{' '}
                                                {date.lead_days} dias de
                                                antecedência
                                            </span>
                                        </span>
                                        <Button
                                            size="sm"
                                            variant="ghost"
                                            disabled={busy === `own:${date.id}`}
                                            onClick={() => setPending(date)}
                                        >
                                            Apagar
                                        </Button>
                                    </li>
                                ))}
                            </ul>
                        )}
                    </section>

                    <section className="flex flex-col gap-3">
                        <h3 className="text-sm font-medium">
                            Acrescentar uma data
                        </h3>
                        <div className="grid gap-2">
                            <Label htmlFor="cal-name">Nome</Label>
                            <Input
                                id="cal-name"
                                maxLength={80}
                                value={form.data.name}
                                onChange={(e) =>
                                    form.setData('name', e.target.value)
                                }
                            />
                            <InputError message={form.errors.name} />
                        </div>
                        <div className="flex flex-wrap items-start gap-4">
                            <div className="grid gap-2">
                                <Label htmlFor="cal-day">Dia</Label>
                                <Input
                                    id="cal-day"
                                    type="number"
                                    min={1}
                                    max={31}
                                    className="w-20"
                                    value={form.data.day}
                                    onChange={(e) =>
                                        form.setData('day', e.target.value)
                                    }
                                />
                                <InputError message={form.errors.day} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="cal-month">Mês</Label>
                                <Select
                                    value={form.data.month}
                                    onValueChange={(v) =>
                                        form.setData('month', v)
                                    }
                                >
                                    <SelectTrigger
                                        id="cal-month"
                                        className="w-36"
                                    >
                                        <SelectValue />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {Array.from({ length: 12 }, (_, i) => (
                                            <SelectItem
                                                key={i}
                                                value={String(i + 1)}
                                            >
                                                {monthName(i + 1)}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={form.errors.month} />
                            </div>
                            <div className="grid gap-2">
                                <Label htmlFor="cal-lead">
                                    Dias de antecedência
                                </Label>
                                <Input
                                    id="cal-lead"
                                    type="number"
                                    min={0}
                                    max={calendar.limits.lead_days}
                                    className="w-24"
                                    value={form.data.lead_days}
                                    onChange={(e) =>
                                        form.setData(
                                            'lead_days',
                                            e.target.value,
                                        )
                                    }
                                />
                                <InputError message={form.errors.lead_days} />
                            </div>
                        </div>
                        <div className="grid gap-2">
                            <Label htmlFor="cal-subject">
                                Assunto sugerido (opcional)
                            </Label>
                            <Input
                                id="cal-subject"
                                maxLength={150}
                                value={form.data.subject}
                                onChange={(e) =>
                                    form.setData('subject', e.target.value)
                                }
                            />
                            <InputError message={form.errors.subject} />
                        </div>
                    </section>

                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Fechar
                        </Button>
                        <Button
                            disabled={form.processing || form.data.name === ''}
                            onClick={add}
                        >
                            {form.processing && <Spinner />}
                            Acrescentar
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <ConfirmDialog
                open={pending !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setPending(null);
                    }
                }}
                title="Apagar data"
                description={
                    pending === null
                        ? null
                        : `"${pending.name}" deixa de aparecer no calendário, todos os anos.`
                }
                confirmLabel="Apagar"
                destructive
                processing={pending !== null && busy === `own:${pending.id}`}
                onConfirm={() => pending !== null && remove(pending.id)}
            />
        </>
    );
}
