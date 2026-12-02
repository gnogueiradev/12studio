import { Head, Link, router, useForm } from '@inertiajs/react';
import { ArrowLeft, Download, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { ConfirmDialog } from '@/components/admin/confirm-dialog';
import { Panel } from '@/components/admin/panel';
import { StatCard } from '@/components/admin/stat-card';
import { StatusBadge } from '@/components/admin/status-badge';
import type { Tone } from '@/components/admin/status-badge';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { formatCents } from '@/lib/money';
import { label } from '@/lib/options';
import { index as customersIndex } from '@/routes/admin/clientes';
import { show as showOrder } from '@/routes/admin/encomendas';
import {
    destroy as destroyContact,
    exportMethod,
    index,
} from '@/routes/admin/marketing/contacts';
import { destroy, store } from '@/routes/admin/marketing/contacts/notes';
import type {
    ContactDetail,
    ContactEmail,
    ContactNote,
    ContactOrder,
    ContactSubscription,
} from '@/types/marketing';
import {
    EMAIL_FAMILIES,
    EMAIL_KINDS,
    EMAIL_STATUSES,
    EMAIL_LOCALES,
    MAX_NOTE_LENGTH,
    NEWSLETTER_TOPICS,
    SKIP_REASONS,
    SUBSCRIPTION_SOURCES,
    SUBSCRIPTION_STATUSES,
    SUPPRESSION_REASONS,
} from '@/types/marketing';
import { ORDER_STATUSES, PAYMENT_STATUSES } from '@/types/order';

type Props = {
    contact: ContactDetail;
    subscription: ContactSubscription | null;
    /** Todas as do email, de qualquer estado. */
    orders: ContactOrder[];
    /** As mais recentes, até `emailsLimit`. */
    emails: ContactEmail[];
    emailsLimit: number;
    notes: ContactNote[];
    /** Só o dono apaga (a rota também pede a password outra vez). */
    canErase: boolean;
};

const EMAIL_STATUS_TONES: Record<string, Tone> = {
    queued: 'neutral',
    sending: 'info',
    sent: 'success',
    failed: 'danger',
    unknown: 'warning',
    skipped: 'neutral',
};

const SUBSCRIPTION_TONES: Record<string, Tone> = {
    pending: 'warning',
    confirmed: 'success',
    unsubscribed: 'neutral',
};

/**
 * A ficha de um contacto: as flags e a prova do consentimento, as encomendas
 * (todas, com o estado), os emails da caixa de saída e as notas da equipa.
 * Abre por uma chave cifrada; o email só aparece no corpo da página.
 */
export default function ContactShow({
    contact,
    subscription,
    orders,
    emails,
    emailsLimit,
    notes,
    canErase,
}: Props) {
    return (
        <>
            {/* Sem nome nem email: o título fica no histórico do browser. */}
            <Head title="Contacto" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <div className="flex flex-wrap items-start gap-3">
                    <Button variant="ghost" size="icon" asChild>
                        <Link href={index()} aria-label="Voltar aos contactos">
                            <ArrowLeft />
                        </Link>
                    </Button>
                    <div className="min-w-0 flex-1">
                        <h1 className="text-2xl font-semibold tracking-tight break-all">
                            {contact.email}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {contact.name ?? 'Sem nome'}
                        </p>
                    </div>
                    <div className="flex flex-wrap items-center gap-2">
                        <StatusBadge
                            value="subscribed"
                            label={
                                contact.subscribed
                                    ? 'Inscrito na newsletter'
                                    : 'Sem newsletter'
                            }
                            tone={contact.subscribed ? 'success' : 'neutral'}
                        />
                        <StatusBadge
                            value="in_customer_base"
                            label={
                                contact.inCustomerBase
                                    ? 'Na base de clientes'
                                    : 'Fora da base de clientes'
                            }
                            tone={contact.inCustomerBase ? 'info' : 'neutral'}
                        />
                        {contact.suppression !== null && (
                            <StatusBadge
                                value={contact.suppression}
                                label={`Suprimido: ${label(SUPPRESSION_REASONS, contact.suppression)}`}
                                tone="danger"
                            />
                        )}
                    </div>
                </div>

                <div className="grid gap-3 sm:grid-cols-3">
                    <StatCard
                        label="Encomendas pagas"
                        value={String(contact.ordersCount)}
                        hint="Sem canceladas nem reembolsadas"
                    />
                    <StatCard
                        label="Total pago"
                        value={formatCents(contact.totalCents)}
                        hint="Das encomendas pagas"
                    />
                    <StatCard
                        label="Última encomenda paga"
                        value={contact.lastOrderAtShort ?? '—'}
                        hint={contact.lastOrderAt ?? undefined}
                    />
                </div>

                <div className="grid gap-4 lg:grid-cols-2">
                    <Consent
                        subscription={subscription}
                        suppression={contact.suppression}
                    />

                    <Panel title="Conta">
                        <p className="mb-3 text-sm">
                            <span className="text-muted-foreground">
                                Língua dos emails:{' '}
                            </span>
                            {contact.locale === null
                                ? '—'
                                : label(EMAIL_LOCALES, contact.locale)}
                        </p>
                        {contact.account === null ? (
                            <p className="text-sm text-muted-foreground">
                                Sem conta de cliente com este email.
                            </p>
                        ) : (
                            <dl className="grid gap-3 text-sm sm:grid-cols-2">
                                <Row label="Nome">
                                    <Link
                                        href={customersIndex({
                                            query: {
                                                editar: contact.account.id,
                                            },
                                        })}
                                        className="font-medium hover:underline"
                                    >
                                        {contact.account.name}
                                    </Link>
                                </Row>
                                <Row label="Criada em">
                                    {contact.account.createdAt ?? '—'}
                                </Row>
                            </dl>
                        )}
                    </Panel>
                </div>

                <Panel
                    title="Encomendas"
                    description="Todas as deste email, de qualquer estado. Os totais de cima contam só as pagas."
                    aside={
                        <span className="text-muted-foreground">
                            {orders.length}
                        </span>
                    }
                >
                    <Orders orders={orders} />
                </Panel>

                <Panel
                    title="Emails"
                    description={`Os mais recentes da caixa de saída, até ${emailsLimit}.`}
                    aside={
                        <span className="text-muted-foreground">
                            {emails.length}
                        </span>
                    }
                >
                    <Emails emails={emails} />
                </Panel>

                <Notes contactKey={contact.key} notes={notes} />

                <Privacy contactKey={contact.key} canErase={canErase} />
            </div>
        </>
    );
}

function Consent({
    subscription,
    suppression,
}: {
    subscription: ContactSubscription | null;
    suppression: string | null;
}) {
    return (
        <Panel
            title="Newsletter e consentimento"
            description="A prova do consentimento: de onde veio, quando se confirmou e com que versão do texto."
        >
            {subscription === null ? (
                <p className="text-sm text-muted-foreground">
                    Nunca se inscreveu na newsletter.
                </p>
            ) : (
                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                    <Row label="Estado">
                        <StatusBadge
                            value={subscription.status}
                            label={label(
                                SUBSCRIPTION_STATUSES,
                                subscription.status,
                            )}
                            tone={
                                SUBSCRIPTION_TONES[subscription.status] ??
                                'neutral'
                            }
                        />
                    </Row>
                    <Row label="Origem">
                        {label(SUBSCRIPTION_SOURCES, subscription.source)}
                    </Row>
                    <Row label="Confirmada em">
                        {subscription.confirmedAt ?? '—'}
                    </Row>
                    <Row label="Versão do consentimento">
                        {subscription.consentVersion}
                    </Row>
                    <Row label="Temas">
                        {subscription.topics.length === 0
                            ? '—'
                            : subscription.topics
                                  .map((topic) =>
                                      label(NEWSLETTER_TOPICS, topic),
                                  )
                                  .join(', ')}
                    </Row>
                    <Row label="Pedida em">{subscription.createdAt ?? '—'}</Row>
                    {subscription.unsubscribedAt !== null && (
                        <Row label="Saiu em">{subscription.unsubscribedAt}</Row>
                    )}
                </dl>
            )}

            {suppression !== null && (
                <p className="mt-4 rounded-lg bg-destructive-soft px-3 py-2 text-sm text-destructive-soft-foreground">
                    Endereço suprimido (
                    {label(SUPPRESSION_REASONS, suppression)}):{' '}
                    {suppression === 'hard_bounce'
                        ? 'não recebe email nenhum, nem os das encomendas.'
                        : 'só recebe os emails das encomendas.'}
                </p>
            )}
        </Panel>
    );
}

function Orders({ orders }: { orders: ContactOrder[] }) {
    if (orders.length === 0) {
        return (
            <p className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                Nenhuma encomenda com este email.
            </p>
        );
    }

    return (
        <ul className="flex flex-col divide-y divide-border/60">
            {orders.map((order) => (
                <li key={order.id}>
                    <Link
                        href={showOrder(order.id)}
                        className="flex flex-wrap items-center justify-between gap-3 py-3 hover:underline"
                    >
                        <span className="min-w-0">
                            <span className="block font-medium">
                                {order.orderNumber}
                            </span>
                            <span className="block text-xs text-muted-foreground">
                                {order.createdAt ?? '—'}
                            </span>
                            {order.attribution !== null && (
                                <span className="block text-xs text-muted-foreground">
                                    veio de: {order.attribution}
                                </span>
                            )}
                        </span>

                        <span className="flex flex-none flex-wrap items-center gap-2">
                            <StatusBadge
                                value={order.status}
                                label={label(ORDER_STATUSES, order.status)}
                            />
                            <StatusBadge
                                value={order.paymentStatus}
                                label={label(
                                    PAYMENT_STATUSES,
                                    order.paymentStatus,
                                )}
                            />
                            <span className="w-20 text-right tabular-nums">
                                {formatCents(order.totalCents)}
                            </span>
                        </span>
                    </Link>
                </li>
            ))}
        </ul>
    );
}

function Emails({ emails }: { emails: ContactEmail[] }) {
    if (emails.length === 0) {
        return (
            <p className="rounded-xl border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                Nenhum email para este endereço.
            </p>
        );
    }

    return (
        <div className="overflow-x-auto">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b border-border/60 text-left text-xs tracking-wider text-muted-foreground uppercase">
                        <th className="py-2 pr-3 font-medium">Data</th>
                        <th className="px-3 py-2 font-medium">Tipo</th>
                        <th className="px-3 py-2 font-medium">Estado</th>
                        <th className="py-2 pl-3 font-medium">Motivo</th>
                    </tr>
                </thead>
                <tbody>
                    {emails.map((email) => (
                        <tr
                            key={email.id}
                            className="border-b border-border/40 align-top last:border-0"
                        >
                            <td className="py-2 pr-3 text-muted-foreground tabular-nums">
                                {email.sentAt ?? email.createdAt ?? '—'}
                            </td>
                            <td className="px-3 py-2">
                                <span className="block">
                                    {label(EMAIL_KINDS, email.kind)}
                                </span>
                                <span className="block text-xs text-muted-foreground">
                                    {label(EMAIL_FAMILIES, email.family)}
                                </span>
                                {email.clickedAt !== null && (
                                    <span className="block text-xs text-muted-foreground">
                                        clicou {email.clickedAt}
                                        {email.clicks > 1
                                            ? ` (${email.clicks} cliques)`
                                            : ''}
                                    </span>
                                )}
                            </td>
                            <td className="px-3 py-2">
                                <StatusBadge
                                    value={email.status}
                                    label={label(EMAIL_STATUSES, email.status)}
                                    tone={
                                        EMAIL_STATUS_TONES[email.status] ??
                                        'neutral'
                                    }
                                />
                            </td>
                            <td className="py-2 pl-3 break-words text-muted-foreground">
                                {email.skipReason !== null
                                    ? label(SKIP_REASONS, email.skipReason)
                                    : email.problem !== null
                                      ? label(
                                            SUPPRESSION_REASONS,
                                            email.problem,
                                        )
                                      : '—'}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}

function Notes({
    contactKey,
    notes,
}: {
    contactKey: string;
    notes: ContactNote[];
}) {
    const form = useForm<{ body: string }>({ body: '' });
    const [deleting, setDeleting] = useState<ContactNote | null>(null);
    const [processing, setProcessing] = useState(false);

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(store(contactKey).url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    const remove = () => {
        if (deleting === null) {
            return;
        }

        router.delete(destroy({ key: contactKey, note: deleting.id }).url, {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => {
                setProcessing(false);
                setDeleting(null);
            },
        });
    };

    return (
        <Panel
            title="Notas"
            description="Só a equipa as vê."
            aside={
                <span className="text-muted-foreground">{notes.length}</span>
            }
        >
            <form onSubmit={submit} className="flex flex-col gap-2">
                <Label htmlFor="contact-note">Nova nota</Label>
                <Textarea
                    id="contact-note"
                    value={form.data.body}
                    onChange={(event) =>
                        form.setData('body', event.target.value)
                    }
                    maxLength={MAX_NOTE_LENGTH}
                    rows={3}
                />
                <InputError message={form.errors.body} />
                <div className="flex justify-end">
                    <Button
                        type="submit"
                        disabled={
                            form.processing || form.data.body.trim() === ''
                        }
                    >
                        {form.processing && <Spinner />}
                        Adicionar nota
                    </Button>
                </div>
            </form>

            {notes.length > 0 && (
                <ul className="mt-4 flex flex-col divide-y divide-border/60">
                    {notes.map((note) => (
                        <li
                            key={note.id}
                            className="flex items-start justify-between gap-3 py-3"
                        >
                            <div className="min-w-0">
                                <p className="text-sm whitespace-pre-line">
                                    {note.body}
                                </p>
                                <p className="mt-1 text-xs text-muted-foreground">
                                    {note.author ?? 'Conta removida'} ·{' '}
                                    {note.createdAt ?? '—'}
                                </p>
                            </div>
                            <Button
                                variant="ghost"
                                size="icon"
                                aria-label="Apagar nota"
                                onClick={() => setDeleting(note)}
                            >
                                <Trash2 />
                            </Button>
                        </li>
                    ))}
                </ul>
            )}

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
                title="Apagar nota"
                description="A nota desaparece para toda a equipa. Não se pode desfazer."
                confirmLabel="Apagar"
                destructive
                processing={processing}
                onConfirm={remove}
            />
        </Panel>
    );
}

/**
 * Os direitos do RGPD: exportar tudo o que se guarda (um ficheiro JSON, por
 * isso um link normal e não do Inertia) e apagar os dados de marketing.
 */
function Privacy({
    contactKey,
    canErase,
}: {
    contactKey: string;
    canErase: boolean;
}) {
    const [confirming, setConfirming] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [error, setError] = useState<string | undefined>();

    const erase = () => {
        router.delete(destroyContact(contactKey).url, {
            onStart: () => {
                setProcessing(true);
                setError(undefined);
            },
            // Uma conta da equipa é recusada (erro em `email`).
            onError: (errors) => setError(errors.email),
            onFinish: () => {
                setProcessing(false);
                setConfirming(false);
            },
        });
    };

    return (
        <Panel
            title="Dados pessoais"
            description="O pedido de acesso ou de apagamento de uma pessoa (RGPD)."
        >
            <div className="flex flex-wrap gap-2">
                <Button variant="outline" asChild>
                    <a href={exportMethod(contactKey).url} download>
                        <Download />
                        Exportar dados
                    </a>
                </Button>
                {canErase && (
                    <Button
                        variant="destructive"
                        onClick={() => setConfirming(true)}
                    >
                        <Trash2 />
                        Apagar dados de marketing
                    </Button>
                )}
            </div>
            <InputError message={error} className="mt-2" />

            <ConfirmDialog
                open={confirming}
                onOpenChange={setConfirming}
                title="Apagar dados de marketing"
                description={
                    <>
                        <p>
                            Saem a inscrição na newsletter, a lista de espera,
                            as notas e o histórico de emails. Os códigos
                            pessoais por usar ficam desativados e o endereço não
                            volta a receber emails de marketing.
                        </p>
                        <p className="mt-2">
                            As encomendas ficam (registo fiscal); a conta e as
                            moradas também ficam. Não se pode desfazer.
                        </p>
                    </>
                }
                confirmLabel="Apagar"
                destructive
                processing={processing}
                onConfirm={erase}
            />
        </Panel>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div>
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </div>
    );
}

ContactShow.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Contactos', href: index() },
    ],
};
