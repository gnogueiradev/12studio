import { Head, Link } from '@inertiajs/react';
import { AdminTable } from '@/components/admin/admin-table';
import type { Column } from '@/components/admin/admin-table';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { Button } from '@/components/ui/button';
import { label } from '@/lib/options';
import { edit } from '@/routes/admin/marketing/templates';
import { create } from '@/routes/admin/newsletter';
import { EMAIL_FAMILIES } from '@/types/marketing';
import type { NewsletterModelRow, TemplateRow } from '@/types/templates';

type Props = {
    templates: TemplateRow[];
    models: NewsletterModelRow[];
};

function changedText(template: TemplateRow): string {
    if (!template.changed) {
        return 'Original';
    }

    return `Alterado em ${template.changedAt ?? '—'}${template.changedBy ? ` por ${template.changedBy}` : ''}`;
}

export default function TemplatesIndex({ templates, models }: Props) {
    const columns: Column<TemplateRow>[] = [
        {
            key: 'label',
            header: 'Email',
            cell: (template) => (
                <span className="font-medium">{template.label}</span>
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
                    description="O assunto, a introdução e o fecho dos emails que a loja manda. O resto do email fica fixo."
                />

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
