import { Head, Link } from '@inertiajs/react';
import { NewsletterEditor } from '@/components/admin/newsletter/newsletter-editor';
import { PageHeader } from '@/components/admin/page-header';
import { Panel } from '@/components/admin/panel';
import { Button } from '@/components/ui/button';
import { create } from '@/routes/admin/newsletter';
import type {
    CampaignLocaleOption,
    CampaignTypeOption,
    CategoryOption,
    KnownMedia,
    KnownProducts,
    NewsletterTemplateDetail,
    NewsletterTemplateOption,
} from '@/types/newsletter';

type Props = {
    templates: NewsletterTemplateOption[];
    /** O modelo pedido em `?modelo=`, ou null para começar em branco. */
    fromTemplate: NewsletterTemplateDetail | null;
    /** O tipo e o assunto pedidos no URL (o calendário de datas): só pré-preenchem. */
    prefill: { type: string | null; subject: string | null };
    types: CampaignTypeOption[];
    /** Os tipos de marketing (o "à medida" tem neles mais condições). */
    marketingTypes: string[];
    categories: CategoryOption[];
    /** As línguas que se podem escolher. */
    locales: CampaignLocaleOption[];
    knownProducts: KnownProducts;
    knownMedia: KnownMedia;
    /** A medição de cliques (o teste A/B de dois assuntos precisa dela). */
    clickTracking: boolean;
};

export default function NewsletterCreate({
    templates,
    fromTemplate,
    prefill,
    types,
    marketingTypes,
    categories,
    locales,
    knownProducts,
    knownMedia,
    clickTracking,
}: Props) {
    return (
        <>
            <Head title="Nova campanha" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Nova campanha"
                    description="Escreve o rascunho; só sai quando a enviares ou agendares."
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
                    key={`${fromTemplate?.id ?? 'blank'}-${prefill.type}-${prefill.subject}`}
                    newsletter={null}
                    initial={
                        fromTemplate === null &&
                        prefill.type === null &&
                        prefill.subject === null
                            ? undefined
                            : {
                                  subject:
                                      prefill.subject ??
                                      fromTemplate?.subject ??
                                      '',
                                  preheader: fromTemplate?.preheader ?? '',
                                  sections: fromTemplate?.sections ?? [],
                                  type: prefill.type ?? undefined,
                              }
                    }
                    types={types}
                    marketingTypes={marketingTypes}
                    categories={categories}
                    locales={locales}
                    knownProducts={knownProducts}
                    knownMedia={knownMedia}
                    clickTracking={clickTracking}
                />
            </div>
        </>
    );
}
