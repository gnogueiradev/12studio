import { Head, Link } from '@inertiajs/react';
import { NewsletterEditor } from '@/components/admin/newsletter/newsletter-editor';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { Button } from '@/components/ui/button';
import { create } from '@/routes/admin/newsletter';
import type {
    KnownMedia,
    KnownProducts,
    NewsletterTemplateDetail,
    NewsletterTemplateOption,
} from '@/types/newsletter';

type Props = {
    templates: NewsletterTemplateOption[];
    /** O modelo pedido em `?modelo=`, ou null para começar em branco. */
    fromTemplate: NewsletterTemplateDetail | null;
    knownProducts: KnownProducts;
    knownMedia: KnownMedia;
};

export default function NewsletterCreate({
    templates,
    fromTemplate,
    knownProducts,
    knownMedia,
}: Props) {
    return (
        <>
            <Head title="Nova newsletter" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Nova newsletter"
                    description="Escreve o rascunho; só sai quando a enviares."
                />
                {templates.length > 0 && (
                    <Panel
                        title="Começar de um modelo"
                        description={
                            fromTemplate === null
                                ? 'Preenche o assunto, o pré-cabeçalho e as secções com os de um modelo guardado.'
                                : `A partir do modelo "${fromTemplate.name}". Escolher outro troca o que está escrito.`
                        }
                    >
                        <div className="flex flex-wrap gap-2">
                            {templates.map((template) => (
                                <Button
                                    key={template.id}
                                    variant={
                                        template.id === fromTemplate?.id
                                            ? 'secondary'
                                            : 'outline'
                                    }
                                    size="sm"
                                    asChild
                                >
                                    <Link
                                        href={create({
                                            query: { modelo: template.id },
                                        })}
                                    >
                                        {template.name}
                                    </Link>
                                </Button>
                            ))}
                            {fromTemplate !== null && (
                                <Button variant="ghost" size="sm" asChild>
                                    <Link href={create()}>Em branco</Link>
                                </Button>
                            )}
                        </div>
                    </Panel>
                )}
                <NewsletterEditor
                    key={fromTemplate?.id ?? 'blank'}
                    newsletter={null}
                    initial={
                        fromTemplate === null
                            ? undefined
                            : {
                                  subject: fromTemplate.subject ?? '',
                                  preheader: fromTemplate.preheader ?? '',
                                  sections: fromTemplate.sections,
                              }
                    }
                    knownProducts={knownProducts}
                    knownMedia={knownMedia}
                />
            </div>
        </>
    );
}
