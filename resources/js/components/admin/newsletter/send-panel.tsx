import { router, usePoll } from '@inertiajs/react';
import { RotateCcw, Send } from 'lucide-react';
import { useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { retry, send } from '@/routes/admin/newsletter';
import type { DeliveryCounts, NewsletterDetail } from '@/types/newsletter';

type Props = {
    newsletter: NewsletterDetail;
    confirmedCount: number;
    delivery: DeliveryCounts | null;
    /** Grava o rascunho e depois corre `then`: sai o que está gravado. */
    saveThen: (then: () => void) => void;
    disabled: boolean;
};

function people(count: number): string {
    return count === 1 ? '1 pessoa' : `${count} pessoas`;
}

/**
 * "Enviar" e o que vem depois. Enviar só congela o email e a lista; os emails
 * saem a cada minuto, ao ritmo do servidor de email, e os números vão-se
 * atualizando enquanto isso.
 */
export function SendPanel({
    newsletter,
    confirmedCount,
    delivery,
    saveThen,
    disabled,
}: Props) {
    const [confirming, setConfirming] = useState(false);
    const [recentWarning, setRecentWarning] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    const sending = newsletter.status === 'sending';

    // Enquanto sai, os números refrescam-se sozinhos. O editor monta isto
    // com `key` no estado, por isso o arranque basta.
    usePoll(
        10_000,
        { only: ['newsletter', 'delivery'] },
        { autoStart: sending },
    );

    const post = (confirmRecent: boolean) => {
        setProcessing(true);
        router.post(
            send(newsletter.id).url,
            { confirm_recent: confirmRecent },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setConfirming(false);
                    setRecentWarning(null);
                },
                onError: (errors) => {
                    setConfirming(false);

                    if (errors.confirm_recent) {
                        setRecentWarning(errors.confirm_recent);
                    } else {
                        setRecentWarning(null);
                        setError(
                            errors.newsletter ??
                                Object.values(errors)[0] ??
                                null,
                        );
                    }
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    const confirmSend = () => {
        setError(null);
        setConfirming(false);
        saveThen(() => post(false));
    };

    const retryFailed = () => {
        setError(null);
        router.post(
            retry(newsletter.id).url,
            {},
            {
                preserveScroll: true,
                onError: (errors) =>
                    setError(
                        errors.newsletter ?? Object.values(errors)[0] ?? null,
                    ),
            },
        );
    };

    if (newsletter.editable) {
        return (
            <Panel
                title="Enviar"
                description={`Há ${people(confirmedCount)} com a inscrição confirmada.`}
            >
                <Button
                    type="button"
                    className="rounded-full"
                    disabled={disabled || processing || confirmedCount === 0}
                    onClick={() => setConfirming(true)}
                >
                    {processing ? <Spinner /> : <Send />}
                    Enviar
                </Button>
                <InputError message={error ?? undefined} className="mt-2" />

                <ConfirmDialog
                    open={confirming}
                    onOpenChange={setConfirming}
                    title="Enviar a newsletter?"
                    description={
                        <>
                            <p>
                                Vai sair para {people(confirmedCount)}, aos
                                poucos, ao ritmo do servidor de email.
                            </p>
                            <p className="mt-2">
                                Depois de carregar em "Enviar" já não se pode
                                alterar.
                            </p>
                        </>
                    }
                    confirmLabel={`Enviar para ${people(confirmedCount)}`}
                    processing={processing}
                    onConfirm={confirmSend}
                />

                <ConfirmDialog
                    open={recentWarning !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setRecentWarning(null);
                        }
                    }}
                    title="Enviar outra vez tão cedo?"
                    description={
                        <>
                            <p>{recentWarning}</p>
                            <p className="mt-2">
                                Podes enviar na mesma: vai sair para{' '}
                                {people(confirmedCount)}.
                            </p>
                        </>
                    }
                    confirmLabel="Enviar mesmo assim"
                    processing={processing}
                    onConfirm={() => post(true)}
                />
            </Panel>
        );
    }

    if (delivery === null) {
        return null;
    }

    const rows: { label: string; value: number; hint?: string }[] = [
        { label: 'Destinatários', value: delivery.recipients },
        { label: 'Enviados', value: delivery.sent },
        { label: 'Por enviar', value: delivery.pending },
        { label: 'Falhados', value: delivery.failed },
        {
            label: 'Incertos',
            value: delivery.unknown,
            hint: 'Ficaram a meio de uma falha: podem ter chegado, e por isso não se reenviam.',
        },
        {
            label: 'Saltados',
            value: delivery.skipped,
            hint: 'Saíram da newsletter, ou o endereço foi suprimido, antes de chegar a vez deles.',
        },
    ];

    return (
        <Panel
            title={sending ? 'A enviar' : 'Enviada'}
            description={
                sending
                    ? `Começou em ${newsletter.startedAt ?? '—'}. Os números atualizam-se sozinhos.`
                    : `Acabou em ${newsletter.finishedAt ?? '—'}.`
            }
        >
            <dl className="grid gap-2 text-sm">
                {rows
                    .filter(
                        (row) =>
                            row.value > 0 ||
                            ['Destinatários', 'Enviados'].includes(row.label),
                    )
                    .map((row) => (
                        <div key={row.label}>
                            <div className="flex items-baseline justify-between gap-4">
                                <dt className="text-muted-foreground">
                                    {row.label}
                                </dt>
                                <dd className="font-medium tabular-nums">
                                    {row.value}
                                </dd>
                            </div>
                            {row.hint && (
                                <p className="text-xs text-muted-foreground">
                                    {row.hint}
                                </p>
                            )}
                        </div>
                    ))}
            </dl>
            {sending && delivery.waiting > 0 && (
                <p className="mt-3 text-sm text-muted-foreground">
                    {delivery.waiting} à espera das 09:00 (horas de silêncio ou
                    limite diário).
                </p>
            )}
            {delivery.failed > 0 && (
                <Button
                    type="button"
                    variant="outline"
                    className="mt-4"
                    onClick={retryFailed}
                >
                    <RotateCcw />
                    Tentar outra vez os falhados
                </Button>
            )}
            <InputError message={error ?? undefined} className="mt-2" />
        </Panel>
    );
}
