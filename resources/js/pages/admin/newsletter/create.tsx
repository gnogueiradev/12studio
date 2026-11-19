import { Head } from '@inertiajs/react';
import { NewsletterEditor } from '@/components/admin/newsletter/newsletter-editor';
import { PageHeader } from '@/components/admin/page-header';

export default function NewsletterCreate() {
    return (
        <>
            <Head title="Nova newsletter" />
            <div className="flex h-full w-full max-w-[1400px] flex-1 flex-col gap-4 p-6 pb-10">
                <PageHeader
                    title="Nova newsletter"
                    description="Escreve o rascunho; só sai quando a enviares."
                />
                <NewsletterEditor newsletter={null} />
            </div>
        </>
    );
}
