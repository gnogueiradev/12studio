import { Head, Link, router } from '@inertiajs/react';
import { Palette } from 'lucide-react';
import { useState } from 'react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { label } from '@/lib/options';
import { edit, languages } from '@/routes/admin/marketing/templates';
import appearance from '@/routes/admin/marketing/templates/appearance';
import { create } from '@/routes/admin/newsletter';
import { EMAIL_FAMILIES, EMAIL_LOCALES } from '@/types/marketing';
import type { NewsletterModelRow, TemplateRow } from '@/types/templates';

type Props = {
    templates: TemplateRow[];
    models: NewsletterModelRow[];
    /** Os emails saem na língua do cliente (o interruptor). */
    localized: boolean;
    /** Só o dono liga ou desliga o interruptor. */
    canToggle: boolean;
};

function changedText(template: TemplateRow): string {
    if (!template.changed) {
        return 'Original';
    }

    return `Alterado em ${template.changedAt ?? '—'}${template.changedBy ? ` por ${template.changedBy}` : ''}`;
}

export default function TemplatesIndex({
    templates,
    models,
    localized,
    canToggle,
}: Props) {
    const columns: Column<TemplateRow>[] = [
        {
            key: 'label',
            header: 'Email',
            cell: (template) => (
                <span className="inline-flex items-center gap-2">
                    <span className="font-medium">{template.label}</span>
                    {template.hasLayout && (
                        <Badge
                            variant="secondary"
                            title="Tem um layout próprio numa das línguas"
                        >
                            layout
                        </Badge>
                    )}
                </span>
            ),
        },
        {
            key: 'family',
            header: 'Família',
            className: 'text-muted-foreground',
            cell: (template) => label(EMAIL_FAMILIES, template.family),
        },
        {
            key: 'changed',
            header: 'Texto',
            className: 'text-muted-foreground',
            cell: (template) => changedText(template),
        },
        {
            key: 'languages',
            header: 'Línguas',
            className: 'text-muted-foreground',
            cell: (template) =>
                template.languages.length === 0
                    ? '—'
                    : template.languages
                          .map((locale) => label(EMAIL_LOCALES, locale))
                          .join(', '),
        },
        {
            key: 'actions',
            header: '',
            className: 'text-right',
            cell: (template) => (
                <Button variant="outline" size="sm" asChild>
                    <Link href={edit(template.key)}>Editar</Link>
                </Button>
            ),
        },
    ];

    const modelColumns: Column<NewsletterModelRow>[] = [
        {
            key: 'name',
            header: 'Modelo',
            cell: (model) => <span className="font-medium">{model.name}</span>,
        },
        {
            key: 'subject',
            header: 'Assunto',
            className: 'text-muted-foreground',
            cell: (model) => model.subject ?? '—',
        },
        {
            key: 'updated',
            header: 'Gravado',
            className: 'tabular-nums text-muted-foreground',
            cell: (model) =>
                `${model.updatedAt ?? '—'}${model.updatedBy ? ` por ${model.updatedBy}` : ''}`,
        },
        {
            key: 'actions',
            header: '',
            className: 'text-right',
            cell: (model) => (
                <Button variant="outline" size="sm" asChild>
                    <Link href={create({ query: { modelo: model.id } })}>
                        Nova newsletter
                    </Link>
                </Button>
            ),
        },
    ];

    return (
        <>
            <Head title="Templates" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Templates"
                    description="O assunto, a introdução e o fecho dos emails que a loja manda. As cores e a letra, iguais em todos, ficam no aspeto dos emails."
                >
                    <Button variant="outline" asChild>
                        <Link href={appearance.edit()}>
                            <Palette />
                            Aspeto dos emails
                        </Link>
                    </Button>
                </PageHeader>

                <LocalizedSwitch enabled={localized} canToggle={canToggle} />

                <AdminTable
                    columns={columns}
                    rows={templates}
                    rowKey={(template) => template.key}
                    empty="Não há templates."
                />

                <Panel
                    title="Modelos de newsletter"
                    description='Guardam-se no editor da newsletter, em "Guardar como modelo".'
                >
                    <AdminTable
                        columns={modelColumns}
                        rows={models}
                        rowKey={(model) => model.id}
                        empty="Ainda não há modelos."
                    />
                </Panel>
            </div>
        </>
    );
}

/**
 * O interruptor "Emails na língua do cliente". Só o dono o muda (o servidor
 * pede-lhe a password); os outros veem o estado.
 */
function LocalizedSwitch({
    enabled,
    canToggle,
}: {
    enabled: boolean;
    canToggle: boolean;
}) {
    const [busy, setBusy] = useState(false);

    const toggle = () => {
        setBusy(true);
        router.post(
            languages().url,
            { enabled: !enabled },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    };

    return (
        <Panel
            title="Emails na língua do cliente"
            description="Liga depois de rever os textos em espanhol, inglês e francês."
            aside={enabled ? 'Ligado' : 'Desligado'}
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    {enabled
                        ? 'Cada email sai na língua do site onde a pessoa deu o email, quando a loja a tem ligada. Sem língua guardada, sai em português.'
                        : 'Desligado: os emails automáticos e de encomenda saem em português. As campanhas saem na língua escolhida em cada uma.'}
                </p>
                {canToggle ? (
                    <Button
                        size="sm"
                        variant={enabled ? 'outline' : 'default'}
                        disabled={busy}
                        onClick={toggle}
                    >
                        {busy && <Spinner />}
                        {enabled ? 'Desligar' : 'Ligar'}
                    </Button>
                ) : (
                    <p className="text-xs text-muted-foreground">
                        Só o dono o pode mudar.
                    </p>
                )}
            </div>
        </Panel>
    );
}
