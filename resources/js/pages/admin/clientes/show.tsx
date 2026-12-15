import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Pencil } from 'lucide-react';
import { useState } from 'react';
import { CustomerDialog } from '@/components/admin/customer-dialog';
import { Panel } from '@/components/admin/panel';
import { PersonActions } from '@/components/admin/person/person-actions';
import { PersonEmails } from '@/components/admin/person/person-emails';
import {
    PersonNewsletter,
    Row,
} from '@/components/admin/person/person-newsletter';
import { PersonNotes } from '@/components/admin/person/person-notes';
import { PersonOrders } from '@/components/admin/person/person-orders';
import { StatCard } from '@/components/admin/stat-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { formatCents } from '@/lib/money';
import { label } from '@/lib/options';
import { index, show } from '@/routes/admin/clientes';
import type {
    CustomerEditing,
    PersonAccount,
    PersonDetail,
    PersonOrder,
    PersonOrdersAccount,
} from '@/types/customer';
import { CUSTOMER_TYPES, PERSON_ORIGINS } from '@/types/customer';
import type {
    ContactEmail,
    ContactNote,
    ContactSubscription,
} from '@/types/marketing';
import { SALES_CHANNELS } from '@/types/order';

type Props = {
    person: PersonDetail;
    /** A ficha; null para quem comprou sem conta ou só se inscreveu. */
    account: PersonAccount | null;
    /** Sem ficha: a conta de outro email onde estas encomendas foram feitas. */
    ordersAccount: PersonOrdersAccount | null;
    subscription: ContactSubscription | null;
    /** Todas, em qualquer estado: as da conta e as do email, sem repetir. */
    orders: PersonOrder[];
    /** As mais recentes, até `emailsLimit`. */
    emails: ContactEmail[];
    emailsLimit: number;
    /** Os Emails enviados filtrados por esta pessoa; null sem email. */
    emailsHref: string | null;
    notes: ContactNote[];
    /** O modal de editar, só com ficha. */
    editing: CustomerEditing | null;
    tagSuggestions: string[];
    /** Só o dono apaga (as rotas também pedem a password outra vez). */
    canErase: boolean;
};

/**
 * A ficha única de uma pessoa, com conta ou sem ela: o cabeçalho (quem é, de
 * onde vem, Editar e o menu ⋯ do RGPD) e os separadores Resumo, Encomendas,
 * Emails e Notas. Sem email não há Notas: estão presas ao email.
 */
export default function PersonShow({
    person,
    account,
    ordersAccount,
    subscription,
    orders,
    emails,
    emailsLimit,
    emailsHref,
    notes,
    editing,
    tagSuggestions,
    canErase,
}: Props) {
    const [editingOpen, setEditingOpen] = useState(false);
    /** Quantas vezes se abriu o modal: a `key` dele, para remontar a cada abertura. */
    const [opens, setOpens] = useState(0);
    const canHaveNotes = person.contactKey !== null;

    const facts = [
        person.customerType === null
            ? null
            : label(CUSTOMER_TYPES, person.customerType),
        account?.nif ? `NIF ${account.nif}` : null,
        person.usualChannel === null
            ? null
            : `Canal habitual: ${label(SALES_CHANNELS, person.usualChannel)}`,
    ].filter((fact): fact is string => fact !== null);

    return (
        <>
            {/* Sem nome nem email: o título fica no histórico do browser. */}
            <Head title="Cliente" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <div className="flex flex-wrap items-start gap-3">
                    <Button variant="ghost" size="icon" asChild>
                        <Link href={index()} aria-label="Voltar aos clientes">
                            <ArrowLeft />
                        </Link>
                    </Button>
                    <div className="min-w-0 flex-1">
                        <h1 className="text-2xl font-semibold tracking-tight break-all">
                            {person.name ?? person.email ?? 'Sem nome'}
                        </h1>
                        <p className="text-sm break-all text-muted-foreground">
                            {[
                                person.name !== null ? person.email : null,
                                person.email === null ? 'Sem email' : null,
                                label(PERSON_ORIGINS, person.origin),
                                person.createdAt === null
                                    ? null
                                    : `Com conta desde ${person.createdAt}`,
                            ]
                                .filter((part) => part !== null)
                                .join(' · ')}
                        </p>
                        {ordersAccount !== null && (
                            <p className="mt-1 text-sm text-muted-foreground">
                                Encomendas feitas na conta de{' '}
                                <Link
                                    href={show(ordersAccount.id)}
                                    className="font-medium text-foreground hover:underline"
                                >
                                    {ordersAccount.name}
                                </Link>
                            </p>
                        )}
                        {(facts.length > 0 || person.tags.length > 0) && (
                            <div className="mt-1 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                {facts.length > 0 && (
                                    <span>{facts.join(' · ')}</span>
                                )}
                                {person.tags.map((tag) => (
                                    <Badge key={tag} variant="secondary">
                                        {tag}
                                    </Badge>
                                ))}
                            </div>
                        )}
                    </div>
                    <div className="flex flex-wrap items-start gap-2">
                        {editing !== null && (
                            <Button
                                variant="outline"
                                className="rounded-full"
                                onClick={() => {
                                    setOpens((count) => count + 1);
                                    setEditingOpen(true);
                                }}
                            >
                                <Pencil />
                                Editar
                            </Button>
                        )}
                        <PersonActions
                            contactKey={person.contactKey}
                            account={account}
                            canErase={canErase}
                        />
                    </div>
                </div>

                <Tabs defaultValue="resumo" className="gap-4">
                    <TabsList>
                        <TabsTrigger value="resumo">Resumo</TabsTrigger>
                        <TabsTrigger value="encomendas">
                            Encomendas
                            <Count value={orders.length} />
                        </TabsTrigger>
                        <TabsTrigger value="emails">
                            Emails
                            <Count value={emails.length} />
                        </TabsTrigger>
                        {canHaveNotes && (
                            <TabsTrigger value="notas">
                                Notas
                                <Count value={notes.length} />
                            </TabsTrigger>
                        )}
                    </TabsList>

                    <TabsContent value="resumo" className="flex flex-col gap-4">
                        <div className="grid gap-3 sm:grid-cols-3">
                            <StatCard
                                label="Encomendas pagas"
                                value={String(person.ordersCount)}
                                hint="Sem canceladas nem reembolsadas"
                            />
                            <StatCard
                                label="Total pago"
                                value={formatCents(person.totalCents)}
                                hint="Das encomendas pagas"
                            />
                            <StatCard
                                label="Última encomenda paga"
                                value={person.lastOrderAtShort ?? '—'}
                                hint={person.lastOrderAt ?? undefined}
                            />
                        </div>

                        <div className="grid gap-4 lg:grid-cols-2">
                            <PersonNewsletter
                                subscription={subscription}
                                suppression={person.suppression}
                                locale={person.locale}
                                hasEmail={person.email !== null}
                            />
                            {account !== null && <Account account={account} />}
                        </div>
                    </TabsContent>

                    <TabsContent value="encomendas">
                        <Panel
                            title="Encomendas"
                            description="Todas, de qualquer estado e canal. Os números do Resumo contam só as pagas."
                        >
                            <PersonOrders orders={orders} />
                        </Panel>
                    </TabsContent>

                    <TabsContent value="emails">
                        <PersonEmails
                            emails={emails}
                            emailsLimit={emailsLimit}
                            emailsHref={emailsHref}
                        />
                    </TabsContent>

                    {person.contactKey !== null && (
                        <TabsContent value="notas">
                            <Panel title="Notas">
                                <PersonNotes
                                    contactKey={person.contactKey}
                                    notes={notes}
                                />
                            </Panel>
                        </TabsContent>
                    )}
                </Tabs>
            </div>

            {/*
             * A `key` muda a cada abertura para o modal remontar e o `useForm`
             * voltar a ler a semente: depois de gravar, a ficha volta com o
             * `editing` novo, e reabrir com a semente antiga mostrava os dados
             * de antes. `from=ficha` faz o servidor voltar aqui.
             */}
            {editing !== null && (
                <CustomerDialog
                    key={`${editing.customer.id}-${opens}`}
                    open={editingOpen}
                    onOpenChange={setEditingOpen}
                    editing={editing}
                    tagSuggestions={tagSuggestions}
                    from="ficha"
                />
            )}
        </>
    );
}

function Count({ value }: { value: number }) {
    return <span className="text-muted-foreground tabular-nums">{value}</span>;
}

/** A morada, o telefone e a nota interna da ficha. */
function Account({ account }: { account: PersonAccount }) {
    const address = account.address;

    return (
        <Panel title="Ficha">
            <dl className="grid gap-3 text-sm sm:grid-cols-2">
                <Row label="Telefone">{account.phone ?? '—'}</Row>
                <Row label="NIF">{account.nif ?? '—'}</Row>
                <div className="sm:col-span-2">
                    <Row label="Morada">
                        {address === null ? (
                            '—'
                        ) : (
                            <>
                                {address.line1}
                                {address.line2 ? `, ${address.line2}` : ''}
                                <br />
                                {address.postalCode} {address.city},{' '}
                                {address.country}
                            </>
                        )}
                    </Row>
                </div>
                <div className="sm:col-span-2">
                    <Row label="Nota interna">
                        <span className="whitespace-pre-line">
                            {account.adminNote ?? '—'}
                        </span>
                    </Row>
                </div>
            </dl>
        </Panel>
    );
}

PersonShow.layout = {
    breadcrumbs: [
        { title: 'Backoffice', href: '/admin' },
        { title: 'Clientes', href: index() },
    ],
};
