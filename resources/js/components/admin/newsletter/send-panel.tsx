import { router, usePoll } from '@inertiajs/react';
import { CalendarClock, RotateCcw, Send, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { Panel } from '@/components/admin/panel';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { HttpError, requestJson } from '@/lib/http';
import {
    audience as audienceRoute,
    cancel,
    retry,
    schedule,
    send,
} from '@/routes/admin/newsletter';
import type {
    AudienceEstimate,
    CampaignSegment,
    DeliveryCounts,
    NewsletterDetail,
} from '@/types/newsletter';

type Props = {
    newsletter: NewsletterDetail;
    /** O tipo, o segmento e a língua do editor, ainda por gravar. */
    type: string;
    segment: CampaignSegment;
    locale: string | null;
    /** Quantos recebem com o que está gravado. */
    audience: AudienceEstimate | null;
    audienceError: string | null;
    delivery: DeliveryCounts | null;
    /** Grava o rascunho e depois corre `then`: sai o que está gravado. */
    saveThen: (then: () => void) => void;
    disabled: boolean;
};

type Action = 'send' | 'schedule';

/** Quanto esperar depois de mudar o tipo ou o segmento antes de contar. */
const AUDIENCE_DEBOUNCE_MS = 300;

function people(count: number): string {
    return count === 1 ? '1 pessoa' : `${count} pessoas`;
}

/**
 * O tipo, o segmento e a língua como o servidor os lê, para comparar e pedir.
 * Sem língua vai vazia: em falta, o servidor ficava com a gravada.
 */
function audienceQuery(
    type: string,
    segment: CampaignSegment | null,
    locale: string | null,
): string {
    const key = segment?.key ?? null;

    return JSON.stringify({
        type,
        locale: locale ?? '',
        segment:
            key === null
                ? null
                : key === 'category'
                  ? { key, category_id: segment?.category_id ?? null }
                  : key === 'custom'
                    ? {
                          key,
                          match: segment?.match ?? 'all',
                          // Um objeto por posição: o URL não leva uma lista de objetos.
                          rules: Object.fromEntries(
                              (segment?.rules ?? []).map((rule, at) => [
                                  at,
                                  rule,
                              ]),
                          ),
                      }
                    : { key },
    });
}

/**
 * "Enviar agora", "Agendar" e o que vem depois. Enquanto se pode mexer, mostra
 * a quem vai (a frase do servidor), atualizada quando o tipo ou o segmento
 * mudam. Enviar só congela o email e a lista; os emails saem a cada minuto, ao
 * ritmo do servidor de email, e os números vão-se atualizando enquanto isso.
 */
export function SendPanel({
    newsletter,
    type,
    segment,
    locale,
    audience,
    audienceError,
    delivery,
    saveThen,
    disabled,
}: Props) {
    const [confirming, setConfirming] = useState(false);
    const [cancelling, setCancelling] = useState(false);
    const [recentWarning, setRecentWarning] = useState<{
        message: string;
        action: Action;
    } | null>(null);
    const [error, setError] = useState<string | null>(null);
    const [scheduleError, setScheduleError] = useState<string | null>(null);
    const [processing, setProcessing] = useState(false);
    const [scheduledAt, setScheduledAt] = useState(
        newsletter.scheduledAt?.replace(' ', 'T') ?? '',
    );
    const [fetched, setFetched] = useState<{
        query: string;
        audience: AudienceEstimate | null;
        error: string | null;
    } | null>(null);
    const sending = newsletter.status === 'sending';
    const scheduled = newsletter.status === 'scheduled';

    // Enquanto sai, os números refrescam-se sozinhos. O editor monta isto
    // com `key` no estado, por isso o arranque basta.
    usePoll(10_000, { only: ['campaign', 'delivery'] }, { autoStart: sending });

    const savedQuery = audienceQuery(
        newsletter.type,
        newsletter.segment,
        newsletter.locale,
    );
    const currentQuery = audienceQuery(type, segment, locale);

    // Com o tipo ou o segmento por gravar, a contagem pede-se ao servidor
    // (só números); com os gravados, vale a que veio com a página.
    useEffect(() => {
        if (!newsletter.editable || currentQuery === savedQuery) {
            return;
        }

        const controller = new AbortController();
        const timer = window.setTimeout(() => {
            requestJson<AudienceEstimate>(
                audienceRoute(newsletter.id, {
                    query: JSON.parse(currentQuery),
                }).url,
                'GET',
                undefined,
                controller.signal,
            )
                .then((result) =>
                    setFetched({
                        query: currentQuery,
                        audience: result,
                        error: null,
                    }),
                )
                .catch((failed: unknown) => {
                    if (controller.signal.aborted) {
                        return;
                    }

                    setFetched({
                        query: currentQuery,
                        audience: null,
                        error:
                            failed instanceof HttpError && failed.body.errors
                                ? (Object.values(failed.body.errors)[0]?.[0] ??
                                  failed.message)
                                : 'Não foi possível contar os destinatários.',
                    });
                });
        }, AUDIENCE_DEBOUNCE_MS);

        return () => {
            window.clearTimeout(timer);
            controller.abort();
        };
    }, [currentQuery, savedQuery, newsletter.editable, newsletter.id]);

    const shown =
        currentQuery === savedQuery
            ? { audience, error: audienceError }
            : fetched?.query === currentQuery
              ? fetched
              : null;
    const recipients = shown?.audience?.recipients ?? 0;

    const failedWith = (errors: Record<string, string>) => {
        setError(errors.newsletter ?? errors.send ?? null);
        setScheduleError(errors.scheduled_at ?? null);

        if (
            !errors.newsletter &&
            !errors.send &&
            !errors.scheduled_at &&
            !errors.confirm_recent
        ) {
            setError(Object.values(errors)[0] ?? null);
        }
    };

    const post = (action: Action, confirmRecent: boolean) => {
        setProcessing(true);
        router.post(
            action === 'send'
                ? send(newsletter.id).url
                : schedule(newsletter.id).url,
            action === 'send'
                ? { confirm_recent: confirmRecent }
                : { confirm_recent: confirmRecent, scheduled_at: scheduledAt },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setConfirming(false);
                    setRecentWarning(null);
                },
                onError: (errors) => {
                    setConfirming(false);
                    setRecentWarning(
                        errors.confirm_recent
                            ? { message: errors.confirm_recent, action }
                            : null,
                    );
                    failedWith(errors);
                },
                onFinish: () => setProcessing(false),
            },
        );
    };

    const run = (action: Action) => {
        setError(null);
        setScheduleError(null);
        setConfirming(false);
        saveThen(() => post(action, false));
    };

    const cancelSchedule = () => {
        setError(null);
        setProcessing(true);
        // Sem gravar antes: gravar uma agendada devolvia-a a rascunho.
        router.post(
            cancel(newsletter.id).url,
            {},
            {
                preserveScroll: true,
                onSuccess: () => setCancelling(false),
                onError: (errors) => {
                    setCancelling(false);
                    failedWith(errors);
                },
                onFinish: () => setProcessing(false),
            },
        );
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
                description={
                    scheduled
                        ? `Agendada para ${newsletter.scheduledAt ?? '—'} (hora de Lisboa). Mexer no conteúdo, no tipo ou no segmento tira-a da agenda.`
                        : 'Sai agora ou à hora marcada.'
                }
            >
                <div className="grid gap-4">
                    <div aria-live="polite" className="text-sm">
                        {shown === null ? (
                            <span className="inline-flex items-center gap-2 text-muted-foreground">
                                <Spinner />A contar os destinatários…
                            </span>
                        ) : shown.audience !== null ? (
                            <p className="font-medium">
                                {shown.audience.sentence}
                            </p>
                        ) : (
                            <InputError message={shown.error ?? undefined} />
                        )}
                    </div>

                    {newsletter.subjectB !== null && (
                        <p className="text-sm text-muted-foreground">
                            Teste A/B do assunto: {newsletter.abShare} % da
                            audiência recebe o teste (metade com cada assunto);
                            passadas {newsletter.abWaitHours} h, o resto recebe
                            o que teve mais pessoas a clicar. O vencedor
                            escolhe-se com os emails que já saíram até ao fim da
                            espera: perto da hora de fecho saem poucos antes da
                            decisão. Enquanto o teste corre, as outras campanhas
                            esperam pela vez delas.
                        </p>
                    )}

                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            className="rounded-full"
                            disabled={
                                disabled ||
                                processing ||
                                !shown?.audience ||
                                recipients === 0
                            }
                            onClick={() => setConfirming(true)}
                        >
                            {processing ? <Spinner /> : <Send />}
                            Enviar agora
                        </Button>
                        {scheduled && (
                            <Button
                                type="button"
                                variant="outline"
                                disabled={processing}
                                onClick={() => setCancelling(true)}
                            >
                                <X />
                                Cancelar agendamento
                            </Button>
                        )}
                    </div>

                    <div className="grid gap-1.5">
                        <Label htmlFor="scheduled-at">
                            Agendar (hora de Lisboa, entre as{' '}
                            {newsletter.sendingHours.opens}h00 e as{' '}
                            {newsletter.sendingHours.closes - 1}h59)
                        </Label>
                        <div className="flex flex-wrap gap-2">
                            <Input
                                id="scheduled-at"
                                type="datetime-local"
                                value={scheduledAt}
                                className="min-w-0 flex-1"
                                onChange={(event) =>
                                    setScheduledAt(event.target.value)
                                }
                            />
                            <Button
                                type="button"
                                variant="outline"
                                disabled={
                                    disabled ||
                                    processing ||
                                    scheduledAt === '' ||
                                    !shown?.audience ||
                                    recipients === 0
                                }
                                onClick={() => run('schedule')}
                            >
                                <CalendarClock />
                                {scheduled ? 'Mudar a hora' : 'Agendar'}
                            </Button>
                        </div>
                        <InputError message={scheduleError ?? undefined} />
                    </div>

                    <InputError message={error ?? undefined} />
                </div>

                <ConfirmDialog
                    open={confirming}
                    onOpenChange={setConfirming}
                    title="Enviar a campanha agora?"
                    description={
                        <>
                            <p>
                                Vai sair agora para {people(recipients)}, aos
                                poucos, ao ritmo do servidor de email.
                            </p>
                            <p className="mt-2">
                                Depois de carregar em "Enviar" já não se pode
                                alterar.
                            </p>
                        </>
                    }
                    confirmLabel={`Enviar para ${people(recipients)}`}
                    processing={processing}
                    onConfirm={() => run('send')}
                />

                <ConfirmDialog
                    open={cancelling}
                    onOpenChange={setCancelling}
                    title="Cancelar o agendamento?"
                    description={
                        <p>
                            A campanha deixa de sair e fica cancelada: já não se
                            pode alterar nem voltar a agendar. O que estiver por
                            gravar perde-se.
                        </p>
                    }
                    confirmLabel="Cancelar agendamento"
                    destructive
                    processing={processing}
                    onConfirm={cancelSchedule}
                />

                <ConfirmDialog
                    open={recentWarning !== null}
                    onOpenChange={(open) => {
                        if (!open) {
                            setRecentWarning(null);
                        }
                    }}
                    title="Outra newsletter tão cedo?"
                    description={
                        <>
                            <p>{recentWarning?.message}</p>
                            <p className="mt-2">
                                Podes{' '}
                                {recentWarning?.action === 'schedule'
                                    ? 'agendar'
                                    : 'enviar'}{' '}
                                na mesma.
                            </p>
                        </>
                    }
                    confirmLabel={
                        recentWarning?.action === 'schedule'
                            ? 'Agendar mesmo assim'
                            : 'Enviar mesmo assim'
                    }
                    processing={processing}
                    onConfirm={() =>
                        recentWarning && post(recentWarning.action, true)
                    }
                />
            </Panel>
        );
    }

    if (newsletter.status === 'cancelled') {
        return (
            <Panel
                title={newsletter.startedAt === null ? 'Cancelada' : 'Parada'}
                description={
                    newsletter.startedAt !== null
                        ? `Envio parado em ${newsletter.cancelledAt ?? '—'} (hora de Lisboa). Os emails que já tinham saído ficam; o resto não sai.`
                        : `O agendamento foi cancelado em ${newsletter.cancelledAt ?? '—'} (hora de Lisboa). Não saiu nenhum email.`
                }
            >
                <p className="text-sm text-muted-foreground">
                    Para a enviar, guarda-a como modelo e começa uma nova a
                    partir dele.
                </p>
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
                    {delivery.waiting} à espera das{' '}
                    {newsletter.sendingHours.opens}h00 (horas de silêncio ou
                    limite diário).
                </p>
            )}
            {sending && newsletter.subjectB !== null && (
                <>
                    <Button
                        type="button"
                        variant="outline"
                        className="mt-4"
                        disabled={processing}
                        onClick={() => setCancelling(true)}
                    >
                        <X />
                        Parar o envio do resto
                    </Button>
                    <ConfirmDialog
                        open={cancelling}
                        onOpenChange={setCancelling}
                        title="Parar o envio do resto?"
                        description={
                            <p>
                                O que já saiu fica. O resto da audiência deixa
                                de receber a campanha, que fica cancelada e não
                                volta a sair.
                            </p>
                        }
                        confirmLabel="Parar o envio do resto"
                        destructive
                        processing={processing}
                        onConfirm={cancelSchedule}
                    />
                </>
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
